<?php

namespace App\Services\Connectors;

use App\Enums\MessageChannel;
use App\Enums\PlatformIntegrationProvider as Provider;
use App\Models\InboxMessage;
use App\Models\OutreachSend;
use App\Models\Workspace;
use App\Services\Messaging\InboxService;
use App\Services\Messaging\MessageFileService;
use App\Services\Platform\PortalSender;
use App\Services\Sales\CommercialEmail;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/** The shared mailbox: sends what the portal already approved, and brings new mail into the inbox. */
class GmailService
{
    private const API = 'https://gmail.googleapis.com/gmail/v1/users/me/messages';

    private const THREADS = 'https://gmail.googleapis.com/gmail/v1/users/me/threads';

    /** Fetched per run; the rest follows in the next one. */
    private const PER_RUN = 50;

    public function __construct(private GoogleApi $google, private ServiceConnections $connections, private InboxService $inbox) {}

    /**
     * @param  list<array{name: string, content: string, mime: ?string}>  $attachments
     * @return string the Gmail thread the email is in
     */
    public function send(int $workspaceId, string $to, string $subject, string $body, array $attachments = [], ?string $unsubscribeUrl = null, ?string $threadId = null, ?string $mailId = null): string
    {
        $account = $this->connections->require(Provider::Google, $workspaceId)->setting('account_name');
        if ($threadId && ! $mailId) {
            [$mailId, $subject] = $this->continues($workspaceId, $threadId, $subject);
        }
        $email = (new Email)->from(new Address($account, PortalSender::name()))->to($to)->subject($subject)->text($body);
        foreach ($attachments as $file) {
            $email->attach($file['content'], $file['name'], $file['mime']);
        }
        if ($unsubscribeUrl) {
            $email->getHeaders()->addTextHeader('List-Unsubscribe', "<$unsubscribeUrl>")->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        }
        if ($mailId) {
            $email->getHeaders()->addTextHeader('In-Reply-To', $mailId)->addTextHeader('References', $mailId);
        }
        $message = ['raw' => rtrim(strtr(base64_encode($email->toString()), '+/', '-_'), '='), ...$threadId && $mailId ? ['threadId' => $threadId] : []];

        return (string) ($this->google->call($workspaceId, 'gmail.send', 'POST', self::API.'/send', ['json' => $message], writes: true)['threadId'] ?? '');
    }

    /**
     * Mail programs only show an email in an earlier conversation when it names that email and carries its subject.
     *
     * @return array{0: ?string, 1: string}
     */
    private function continues(int $workspaceId, string $threadId, string $subject): array
    {
        try {
            $messages = $this->google->call($workspaceId, 'gmail.readonly', 'GET', self::THREADS.'/'.rawurlencode($threadId).'?format=metadata&metadataHeaders=Message-ID&metadataHeaders=Subject')['messages'] ?? [];
        } catch (ConnectorException) {
            // A new conversation is better than no email.
            return [null, $subject];
        }
        $header = fn (?array $message, string $name) => collect($message['payload']['headers'] ?? [])->first(fn (array $row) => strcasecmp($row['name'], $name) === 0)['value'] ?? null;
        $first = $header($messages[0] ?? null, 'Subject');
        $id = $header(end($messages) ?: null, 'Message-ID');

        return $first && $id ? [$id, 'Re: '.preg_replace('/^(re:\s*)+/i', '', $first)] : [null, $subject];
    }

    /** New mail since the last run. Every message is saved once, however often it is seen. */
    public function poll(Workspace $workspace): int
    {
        $connection = $this->connections->require(Provider::Google, $workspace->id);
        $started = now()->getTimestamp();
        // Mail from before the connection stays in Gmail.
        $since = (int) $connection->setting('mail_since', $connection->connected_at->getTimestamp());
        $ids = [];
        $page = null;
        do {
            $answer = $this->google->call($workspace->id, 'gmail.readonly', 'GET', self::API, ['query' => array_filter(['q' => 'in:inbox after:'.($since - 600), 'maxResults' => 500, 'pageToken' => $page])]);
            array_push($ids, ...array_column($answer['messages'] ?? [], 'id'));
            $page = $answer['nextPageToken'] ?? null;
        } while ($page && count($ids) < 5000);

        $known = InboxMessage::query()->whereBelongsTo($workspace)->where('channel', MessageChannel::Email)->whereIn('external_id', $ids)->pluck('external_id')->flip();
        // Oldest first, so a conversation arrives in order.
        $new = array_values(array_filter(array_reverse($ids), fn (string $id) => ! isset($known[$id]) && ! Cache::has("gmail:skipped:$id")));
        $saved = 0;
        foreach (array_slice($new, 0, self::PER_RUN) as $id) {
            $saved += $this->take($workspace, $id, (string) $connection->setting('account_name')) ? 1 : 0;
        }
        if (count($new) <= self::PER_RUN) {
            $this->connections->remember(Provider::Google, ['mail_since' => $started]);
        }

        return $saved;
    }

    private function take(Workspace $workspace, string $id, string $account): bool
    {
        $mail = $this->google->call($workspace->id, 'gmail.readonly', 'GET', self::API."/$id", ['query' => ['format' => 'full']]);
        $headers = [];
        foreach ($mail['payload']['headers'] ?? [] as $header) {
            $headers[mb_strtolower($header['name'])] ??= (string) $header['value'];
        }
        [$name, $address] = $this->sender($headers['from'] ?? '');
        if ($this->bounce($workspace->id, $headers, $address, $mail['payload'] ?? [])) {
            Cache::put("gmail:skipped:$id", true, now()->addDays(3));

            return false;
        }
        // Newsletters, automatic answers and our own mail are not messages to answer.
        $automatic = isset($headers['list-unsubscribe']) || isset($headers['list-id']) || in_array(mb_strtolower($headers['precedence'] ?? ''), ['bulk', 'list', 'junk'], true) || ! in_array(mb_strtolower($headers['auto-submitted'] ?? 'no'), ['no', ''], true);
        if (! $address || $automatic || $address === mb_strtolower($account)) {
            Cache::put("gmail:skipped:$id", true, now()->addDays(3));

            return false;
        }
        $parts = $this->parts($mail['payload'] ?? []);
        [$files, $left] = $this->files($workspace->id, $id, $parts['files']);
        $subject = mb_substr(Str::squish($this->decode($headers['subject'] ?? '')), 0, 300);
        $body = self::withoutQuote($parts['text'] !== '' ? $parts['text'] : self::plain($parts['html']));
        $body = trim(($subject !== '' && ! preg_match('/^re:/i', $subject) ? "$subject\n\n" : '').$body) ?: '(empty email)';
        if ($left) {
            $body .= "\n\n(Not kept, open it in Gmail: ".implode(', ', $left).')';
        }
        try {
            return $this->inbox->receive($workspace, [
                'channel' => MessageChannel::Email->value, 'from_name' => mb_substr($name ?: $address, 0, 200), 'from_address' => $address, 'body' => mb_substr($body, 0, 20000), 'external_id' => $id,
                'thread_id' => $mail['threadId'] ?? null, 'mail_id' => isset($headers['message-id']) ? mb_substr($headers['message-id'], 0, 500) : null, 'subject' => $subject ?: null,
            ], null, $files)->wasRecentlyCreated;
        } finally {
            array_map(fn (UploadedFile $file) => @unlink($file->getPathname()), $files);
        }
    }

    /**
     * A mail server saying that an address does not exist. Only a final refusal
     * counts, and only for an address we really wrote to: anyone can send a
     * message that looks like this.
     */
    private function bounce(int $workspaceId, array $headers, ?string $from, array $payload): bool
    {
        if (! preg_match('/^(mailer-daemon|postmaster)@/i', (string) $from) && ! str_contains(mb_strtolower($headers['content-type'] ?? ''), 'report-type=delivery-status')) {
            return false;
        }
        $text = $this->everyText($payload);
        $final = preg_match('/^Status:\s*5\.\d+\.\d+/mi', $text) || preg_match('/^Action:\s*failed/mi', $text) || preg_match('/\b550[ -]5\.1\.\d\b/', $text);
        $address = $headers['x-failed-recipients'] ?? (preg_match('/^(?:Final|Original)-Recipient:\s*[^;]*;\s*<?([^\s<>]+@[^\s<>]+)/mi', $text, $match) ? $match[1] : null);
        $address = mb_strtolower(trim((string) $address));
        $later = (bool) preg_match('/^Status:\s*4\./mi', $text);
        if (($final || $later || isset($headers['x-failed-recipients'])) && filter_var($address, FILTER_VALIDATE_EMAIL)
            && OutreachSend::query()->where('workspace_id', $workspaceId)->where('status', 'sent')->whereHas('lead', fn ($q) => $q->whereRaw('lower(email) = ?', [$address]))->exists()) {
            CommercialEmail::bounced($workspaceId, $address, ! $later);
        }

        return true;
    }

    private function everyText(array $part): string
    {
        $own = isset($part['body']['data']) ? self::bytes($part['body']['data']) : '';

        return mb_substr(mb_scrub($own."\n".implode("\n", array_map($this->everyText(...), $part['parts'] ?? [])), 'UTF-8'), 0, 50000);
    }

    /** @return array{text: string, html: string, files: list<array>} */
    private function parts(array $part): array
    {
        $found = ['text' => '', 'html' => '', 'files' => []];
        if (filled($part['filename'] ?? null)) {
            $found['files'][] = $part;
        } elseif (in_array($part['mimeType'] ?? '', ['text/plain', 'text/html'], true) && isset($part['body']['data'])) {
            $text = self::bytes($part['body']['data']);
            $type = collect($part['headers'] ?? [])->first(fn ($header) => mb_strtolower($header['name']) === 'content-type')['value'] ?? '';
            $charset = preg_match('/charset="?([\w.-]+)/i', $type, $match) ? $match[1] : 'UTF-8';
            $text = @iconv($charset, 'UTF-8//IGNORE', $text) ?: mb_scrub($text, 'UTF-8');
            $found[$part['mimeType'] === 'text/plain' ? 'text' : 'html'] = str_replace(["\r\n", "\0"], ["\n", ''], $text);
        }
        foreach ($part['parts'] ?? [] as $child) {
            $inner = $this->parts($child);
            $found = ['text' => trim($found['text']."\n".$inner['text']), 'html' => $found['html'].$inner['html'], 'files' => [...$found['files'], ...$inner['files']]];
        }

        return $found;
    }

    /** @return array{list<UploadedFile>, list<string>} files that may be kept, and the names of the others */
    private function files(int $workspaceId, string $id, array $parts): array
    {
        $files = $left = [];
        foreach ($parts as $part) {
            $name = basename(str_replace('\\', '/', $this->decode($part['filename'])));
            if (count($files) >= MessageFileService::MAX_FILES || ($part['body']['size'] ?? 0) > 25 * 1024 * 1024) {
                $left[] = $name;

                continue;
            }
            $data = $part['body']['data'] ?? $this->google->call($workspaceId, 'gmail.readonly', 'GET', self::API."/$id/attachments/{$part['body']['attachmentId']}")['data'] ?? '';
            $path = tempnam(sys_get_temp_dir(), 'mail');
            file_put_contents($path, self::bytes($data));
            $file = new UploadedFile($path, $name, null, null, true);
            if (Validator::make(['files' => [$file]], MessageFileService::rules())->fails()) {
                $left[] = $name;
                unlink($path);
            } else {
                $files[] = $file;
            }
        }

        return [$files, $left];
    }

    /** Only what the sender wrote now. An earlier "I approve" in the quoted part must not count again. */
    public static function withoutQuote(string $text): string
    {
        $new = preg_split('/^(?:On .{4,200}wrote:|-{2,} ?(?:Original|Forwarded) message ?-{2,}.*|_{10,}|From: .+\n(?:Sent|Date): .+)\s*$/imsuU', $text, 2)[0] ?? $text;
        $new = trim(preg_replace('/^>.*$\n?/mu', '', $new) ?? $new);

        return $new !== '' ? $new : trim($text);
    }

    private static function plain(string $html): string
    {
        $html = preg_replace(['~<(style|script|head)\b.*?</\1>~is', '~<br\s*/?>|</(?:p|div|li|tr|h[1-6])>~i', '~<blockquote\b.*~is'], ['', "\n", ''], $html) ?? '';

        return trim(preg_replace(['/[ \t\x{a0}]+/u', '/\n\s*\n\s*/u'], [' ', "\n\n"], html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }

    /** @return array{string, ?string} */
    private function sender(string $from): array
    {
        $address = preg_match('/<([^<>]+)>\s*$/', $from, $match) ? $match[1] : trim($from);
        $address = mb_strtolower(trim($address));

        return [trim($this->decode(trim(preg_replace('/<[^<>]*>\s*$/', '', $from))), " \"'"), filter_var($address, FILTER_VALIDATE_EMAIL) ? $address : null];
    }

    private function decode(string $header): string
    {
        return mb_scrub(iconv_mime_decode($header, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') ?: $header, 'UTF-8');
    }

    private static function bytes(string $data): string
    {
        return (string) base64_decode(strtr($data, '-_', '+/'));
    }
}
