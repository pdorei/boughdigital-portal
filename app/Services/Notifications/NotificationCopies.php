<?php

namespace App\Services\Notifications;

use App\Enums\PlatformIntegrationProvider;
use App\Enums\UserRole;
use App\Models\PlatformIntegration;
use App\Models\User;
use App\Services\Connectors\OutsideCall;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Messaging\OutboundMail;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Optional copies of portal notifications by email or in one Slack channel,
 * for staff who switched them on. Client accounts never get copies: every
 * email to a client goes through the outbox.
 */
class NotificationCopies
{
    public const CHANNELS = ['email', 'slack'];

    public function __construct(private OutboundMail $mail, private PlatformIntegrationService $integrations) {}

    public static function slackAvailable(): bool
    {
        return self::webhook() !== null;
    }

    /** The address from Connections, or else the one in the server settings. A copy that may not write outside has none. */
    private static function webhook(): ?string
    {
        return config('portal.live_services', true) ? (PlatformIntegration::for(PlatformIntegrationProvider::Slack)->credentials['webhook'] ?? null) ?: (config('portal.slack.webhook') ?: null) : null;
    }

    /** @param iterable<User> $users @return list<int> those who want a copy and may have one */
    public static function wanted(iterable $users, int $workspaceId): array
    {
        return collect($users)->filter(fn (User $user) => array_filter($user->notification_copies ?? []) && ! in_array($user->roleInWorkspace($workspaceId), [null, UserRole::Client], true))->pluck('id')->values()->all();
    }

    /** @param list<int> $userIds */
    public function send(int $workspaceId, array $userIds, string $text, ?string $path, bool $slack = true): void
    {
        // Checked again: the choice or the membership can have changed while the job waited.
        $users = User::query()->whereIn('id', $userIds)->where('is_active', true)->get();
        $users = $users->whereIn('id', self::wanted($users, $workspaceId));
        $link = $path ? url($path) : url('/');
        foreach ($users->filter(fn (User $user) => $user->notification_copies['email'] ?? false) as $user) {
            try {
                $this->mail->send($user->email, 'Portal: '.mb_substr($text, 0, 120), "$text\n\n$link\n\nYou get this copy because you switched it on in your portal profile.");
            } catch (TransportExceptionInterface $exception) {
                // One address that is refused does not keep the copy from the others.
                report($exception);
            }
        }
        $names = $users->filter(fn (User $user) => $user->notification_copies['slack'] ?? false)->pluck('name');
        if ($slack && $names->isNotEmpty() && self::slackAvailable()) {
            $this->slack($names->implode(', ').": $text", $link);
        }
    }

    private function slack(string $text, string $link): void
    {
        // Slack reads <, > and & as its own marks, for example to notify a whole channel.
        $safe = str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
        try {
            $status = OutsideCall::send(fn () => Http::timeout(10)->connectTimeout(5)->post(self::webhook(), ['text' => "$safe\n<$link|Open in the portal>"]))->status();
        } catch (ConnectionException) {
            $status = 0;
        }
        $this->integrations->answered(PlatformIntegrationProvider::Slack, match (true) {
            $status >= 200 && $status < 300 => null,
            in_array($status, [403, 404, 410], true) => 'Slack no longer accepts this webhook address, or its channel is archived. Make a new webhook in Slack and save it here.',
            $status === 429 => 'Slack gets too many messages at the moment. The next copy is tried as usual.',
            default => $status ? "Slack did not accept a message (error $status)." : 'Slack did not answer. The next copy is tried as usual.',
        });
        if ($status < 200 || $status >= 300) {
            // Without the address: whoever has it can post to the channel.
            Log::warning('A Slack copy of a portal notification was not accepted.');
        }
    }
}
