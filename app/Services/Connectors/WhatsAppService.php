<?php

namespace App\Services\Connectors;

use App\Enums\IntegrationProvider;
use App\Enums\MessageChannel;
use App\Enums\PlatformIntegrationProvider as Provider;
use App\Jobs\Connectors\FetchMessageMedia;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\ClientIntegration;
use App\Models\InboxMessage;
use App\Models\PlatformIntegration;
use App\Models\Workspace;
use App\Services\Messaging\InboxService;
use App\Services\Messaging\OutboundMail;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/** WhatsApp Business: messages come in by webhook, replies leave through the outbox after the Team Leader's approval. */
class WhatsAppService
{
    /** WhatsApp only allows free text this long after the client's last message. */
    private const WINDOW_HOURS = 24;

    public function __construct(private ServiceConnections $connections, private InboxService $inbox, private WhatsAppMedia $media) {}

    public function verifies(string $mode, string $token): bool
    {
        $workspace = $this->connections->owner(Provider::WhatsApp);
        $expected = $workspace ? $this->connections->require(Provider::WhatsApp, $workspace)->credentials['verify_token'] ?? '' : '';

        return $mode === 'subscribe' && $expected !== '' && hash_equals($expected, $token);
    }

    public function signed(string $body, string $signature): bool
    {
        $workspace = $this->connections->owner(Provider::WhatsApp);
        $secret = $workspace ? $this->connections->require(Provider::WhatsApp, $workspace)->credentials['app_secret'] ?? '' : '';

        return $secret !== '' && hash_equals('sha256='.hash_hmac('sha256', $body, $secret), $signature);
    }

    /** Only messages to our own number. Meta repeats a webhook until it is answered, and the message ID makes that harmless. */
    public function receive(array $payload): int
    {
        $workspaceId = $this->connections->owner(Provider::WhatsApp);
        $number = $workspaceId ? $this->connections->require(Provider::WhatsApp, $workspaceId)->setting('phone_number_id') : null;
        $saved = 0;
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];
                if (! $number || ($value['metadata']['phone_number_id'] ?? null) !== $number) {
                    continue;
                }
                $names = collect($value['contacts'] ?? [])->mapWithKeys(fn ($contact) => [$contact['wa_id'] ?? '' => $contact['profile']['name'] ?? null]);
                foreach ($value['messages'] ?? [] as $message) {
                    $from = preg_replace('/\D/', '', (string) ($message['from'] ?? ''));
                    if ($from === '' || blank($message['id'] ?? null)) {
                        continue;
                    }
                    $type = preg_replace('/[^a-z_]/', '', (string) ($message['type'] ?? 'message'));
                    $text = trim((string) ($message['text']['body'] ?? $message[$type]['caption'] ?? $message['button']['text'] ?? ''));
                    $media = WhatsAppMedia::of($message);
                    $body = $type === 'text' ? $text : trim("$text\n".($media ? '('.WhatsAppMedia::TYPES[$type].')' : "(Sent as $type. Open WhatsApp to see it.)"));
                    $row = DatabaseContext::forWorkspace($workspaceId, fn () => $this->inbox->receive(Workspace::query()->findOrFail($workspaceId), [
                        'channel' => MessageChannel::Whatsapp->value, 'from_name' => mb_substr((string) ($names[$from] ?? '') ?: "+$from", 0, 200), 'from_address' => "+$from", 'body' => mb_substr($body, 0, 20000) ?: '(empty message)',
                        'external_id' => mb_substr($message['id'], 0, 191), 'client_id' => $this->client($workspaceId, $from)?->id, 'media' => $media,
                    ]));
                    $saved += $row->wasRecentlyCreated ? 1 : 0;
                    if ($media && $row->wasRecentlyCreated) {
                        FetchMessageMedia::dispatch($workspaceId, $row->id);
                    }
                }
            }
        }

        if ($saved) {
            $this->connections->note(Provider::WhatsApp, null);
        }

        return $saved;
    }

    /**
     * @param  list<array{name: string, content: string, mime: ?string}>  $files
     * @return string whatsapp, whatsapp_partly when a file did not follow the text, or simulated
     */
    public function send(int $workspaceId, string $to, string $body, ?InboxMessage $answers, array $files = []): string
    {
        if (! OutboundMail::isLive()) {
            return 'simulated';
        }
        ServiceConnections::ensureLive();
        if (! $answers || InboxMessage::query()->where('workspace_id', $workspaceId)->where('channel', MessageChannel::Whatsapp)->where('from_address', $answers->from_address)->where('received_at', '>', now()->subHours(self::WINDOW_HOURS))->doesntExist()) {
            throw ValidationException::withMessages(['approval' => 'WhatsApp only allows a reply within 24 hours of the client\'s last message. Send an email instead.']);
        }
        $connection = $this->connections->require(Provider::WhatsApp, $workspaceId);
        $parts = $this->media->upload($connection, $files);
        $this->message($connection, $to, ['type' => 'text', 'text' => ['body' => $body, 'preview_url' => false]]);
        // The text has left and cannot be taken back, so a later problem is recorded and never undoes the rest.
        $complete = true;
        foreach ($parts as $part) {
            try {
                $this->message($connection, $to, $part);
            } catch (ConnectorException) {
                $complete = false;
            }
        }

        return $complete ? 'whatsapp' : 'whatsapp_partly';
    }

    private function message(PlatformIntegration $connection, string $to, array $content): void
    {
        try {
            $response = Http::withToken($connection->credentials['access_token'])->acceptJson()->timeout(20)->connectTimeout(8)->post('https://graph.facebook.com/'.config('portal.connectors.whatsapp.version').'/'.rawurlencode($connection->setting('phone_number_id')).'/messages', [
                'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => preg_replace('/\D/', '', $to), ...$content,
            ]);
        } catch (ConnectionException) {
            throw new ConnectorException('WhatsApp did not confirm this message. Check whether it arrived before you send it again.');
        }
        if ($response->status() === 401) {
            $this->connections->note(Provider::WhatsApp, $problem = 'WhatsApp no longer accepts the access token. Enter a new one under Connections.');
            throw new ConnectorException($problem);
        }
        if ($response->status() === 429) {
            throw new ConnectorException('WhatsApp is busy. Try again in a few minutes.');
        }
        if ($response->failed() || blank($response->json('messages.0.id'))) {
            throw new ConnectorException('WhatsApp refused this message (error '.(int) ($response->json('error.code') ?? $response->status()).').');
        }
    }

    /** The number Meta has for the saved ID. */
    public function check(int $workspaceId): string
    {
        $connection = $this->connections->require(Provider::WhatsApp, $workspaceId);
        try {
            $response = OutsideCall::send(fn () => Http::withToken($connection->credentials['access_token'])->acceptJson()->timeout(20)->connectTimeout(8)->get('https://graph.facebook.com/'.config('portal.connectors.whatsapp.version').'/'.rawurlencode($connection->setting('phone_number_id')), ['fields' => 'display_phone_number,verified_name']), reads: true);
        } catch (ConnectionException) {
            throw new ConnectorException('WhatsApp did not answer. Try again later.');
        }
        if ($response->failed() || blank($response->json('display_phone_number'))) {
            throw new ConnectorException(match (true) {
                $response->status() === 401 => 'WhatsApp does not accept the access token. Enter a new one.',
                $response->status() === 429 || $response->serverError() => 'WhatsApp is busy. Try again in a few minutes.',
                default => 'WhatsApp could not show this number (error '.(int) ($response->json('error.code') ?? $response->status()).'). Check the phone number ID and what the token may do.',
            });
        }

        return "WhatsApp answers for {$response->json('display_phone_number')}.";
    }

    /** The one client with this number, as a contact or on the client's WhatsApp connection. Never a guess between two. */
    private function client(int $workspaceId, string $digits): ?Client
    {
        $same = fn (?string $number) => self::sameNumber($digits, (string) $number);
        $ids = ClientContact::query()->where('workspace_id', $workspaceId)->whereNotNull('phone')->get(['client_id', 'phone'])->filter(fn ($contact) => $same($contact->phone))->pluck('client_id')
            ->concat(ClientIntegration::query()->where('workspace_id', $workspaceId)->where('provider', IntegrationProvider::WhatsApp)->whereNotNull('credentials')->get()->filter(fn ($row) => $same($row->credentials['reference'] ?? null))->pluck('client_id'))->unique();

        return $ids->count() === 1 ? Client::query()->where('workspace_id', $workspaceId)->find($ids->first()) : null;
    }

    /** +61 400 111 222, 0061400111222 and 0400 111 222 are the same number to people; WhatsApp sends the first. */
    private static function sameNumber(string $digits, string $written): bool
    {
        $written = preg_replace('/\D/', '', preg_replace('/^\s*00/', '', $written));
        if (strlen($written) < 8) {
            return false;
        }

        return $written === $digits || (str_starts_with($written, '0') && strlen($written) >= 9 && str_ends_with($digits, substr($written, 1)));
    }
}
