<?php

namespace App\Services\Sales;

use App\Models\EmailSuppression;
use App\Models\Lead;
use App\Models\OutreachSend;
use App\Services\Messaging\OutboundMail;
use App\Services\Platform\PortalSender;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Support\Facades\Crypt;

/**
 * The rules every commercial email follows, whether it is planned or written
 * by hand: never to someone who unsubscribed or whose address bounced, always
 * with who we are, where we are and a way to stop it.
 */
class CommercialEmail
{
    public const UNSUBSCRIBED = 'unsubscribed';

    public const BOUNCED = 'bounced';

    /** Why this address may not be written to, or null. */
    public static function problem(int $workspaceId, ?string $email): ?string
    {
        if (! filter_var((string) $email, FILTER_VALIDATE_EMAIL)) {
            return 'There is no email address.';
        }
        $reason = self::suppression($workspaceId, $email);

        return match (true) {
            $reason === self::BOUNCED => 'Email to this address came back. Find another address first.',
            $reason === self::UNSUBSCRIBED => 'This address has unsubscribed.',
            $reason !== null => 'This address is on the do-not-contact list.',
            OutboundMail::isLive() && blank(PortalSender::address()) => 'Commercial email needs the postal address of the sender. A Super Admin can add it under Admin > Settings.',
            default => null,
        };
    }

    public static function suppression(int $workspaceId, string $email): ?string
    {
        $email = mb_strtolower(trim($email));

        return DatabaseContext::forWorkspace($workspaceId, fn () => EmailSuppression::query()->where('workspace_id', $workspaceId)->whereIn('email', [$email, '@'.substr(strrchr($email, '@') ?: '', 1)])->value('reason'));
    }

    /** @return array{string, string} the text with its footer, and the address to unsubscribe */
    public static function sign(int $workspaceId, string $email, string $body): array
    {
        $url = route('unsubscribe', ['token' => Crypt::encryptString(json_encode([$workspaceId, mb_strtolower(trim($email))]))]);

        return [rtrim($body)."\n\n--\n".PortalSender::name()."\n".(PortalSender::address() ?: '(postal address not set)')."\nUnsubscribe: $url", $url];
    }

    /**
     * An email came back. A final answer blocks the address. "Try later" is noted once per email we sent, and the
     * second time in a row blocks it too. Either way the lead is marked, so someone can find a new address.
     */
    public static function bounced(int $workspaceId, string $email, bool $final): void
    {
        $email = mb_strtolower(trim($email));
        DatabaseContext::forWorkspace($workspaceId, function () use ($workspaceId, $email, $final): void {
            foreach (Lead::query()->where('workspace_id', $workspaceId)->whereRaw('lower(email) = ?', [$email])->get() as $lead) {
                $again = $lead->email_problem === 'soft' && $lead->sends()->where('status', 'sent')->where('sent_at', '>', $lead->email_problem_at)->exists();
                if ($final || $again || $lead->email_problem === null) {
                    $lead->update(['email_problem' => $final || $again ? 'hard' : 'soft', 'email_problem_at' => now()]);
                }
                $final = $final || $again;
            }
            if ($final) {
                self::suppress($workspaceId, $email, self::BOUNCED);
            }
        });
    }

    /** Stops every waiting email to an address. An existing entry keeps its reason, unless the person now unsubscribes. */
    public static function suppress(int $workspaceId, string $email, string $reason, ?string $note = null): void
    {
        $email = mb_strtolower(trim($email));
        DatabaseContext::forWorkspace($workspaceId, function () use ($workspaceId, $email, $reason, $note): void {
            $entry = EmailSuppression::query()->createOrFirst(['workspace_id' => $workspaceId, 'email' => $email], ['reason' => $reason, 'note' => $note]);
            if ($reason === self::UNSUBSCRIBED && $entry->reason !== $reason) {
                $entry->update(['reason' => $reason]);
            }
            $leads = Lead::query()->where('workspace_id', $workspaceId)->when(str_starts_with($email, '@'), fn ($q) => $q->whereRaw('lower(email) like ?', ['%'.addcslashes($email, '%_\\')]), fn ($q) => $q->whereRaw('lower(email) = ?', [$email]));
            OutreachSend::query()->where('workspace_id', $workspaceId)->whereIn('status', ['draft', 'queued', 'scheduled'])->whereIn('lead_id', $leads->select('id'))
                ->update(['status' => 'cancelled', 'failure' => match ($reason) {
                    self::BOUNCED => 'Email to this address came back.',
                    self::UNSUBSCRIBED => 'Unsubscribed.',
                    default => 'On the do-not-contact list.',
                }]);
        });
    }
}
