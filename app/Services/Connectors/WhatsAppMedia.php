<?php

namespace App\Services\Connectors;

use App\Enums\PlatformIntegrationProvider as Provider;
use App\Models\InboxMessage;
use App\Models\PlatformIntegration;
use App\Services\Messaging\MessageFileService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Photos, documents and voice notes of WhatsApp: read into private storage, and uploaded before a reply uses them. */
class WhatsAppMedia
{
    /** What a message can carry, in the words shown to people. */
    public const TYPES = ['image' => 'Photo', 'document' => 'Document', 'audio' => 'Voice note', 'video' => 'Video', 'sticker' => 'Sticker'];

    private const MAX_BYTES = 20 * 1024 * 1024;

    private const OFFICE = ['application/zip', 'application/octet-stream', 'application/msword', 'application/cdfv2', 'application/x-ole-storage', 'application/vnd.ms-office', 'application/vnd.ms-excel', 'application/vnd.ms-powerpoint'];

    /** Type given by WhatsApp => ending, and what the content may turn out to be besides that type itself. */
    private const INCOMING = [
        'image/jpeg' => ['jpg', []], 'image/png' => ['png', []], 'image/webp' => ['webp', []],
        'audio/ogg' => ['ogg', ['application/ogg', 'video/ogg']], 'audio/mpeg' => ['mp3', []], 'audio/mp4' => ['m4a', ['video/mp4', 'audio/x-m4a']], 'audio/aac' => ['aac', ['audio/x-hx-aac-adts', 'application/octet-stream']], 'audio/amr' => ['amr', ['application/octet-stream']],
        'video/mp4' => ['mp4', []], 'video/3gpp' => ['3gp', ['video/mp4']],
        'application/pdf' => ['pdf', []], 'text/plain' => ['txt', []], 'text/csv' => ['csv', ['text/plain']],
        'application/msword' => ['doc', self::OFFICE], 'application/vnd.ms-excel' => ['xls', self::OFFICE], 'application/vnd.ms-powerpoint' => ['ppt', self::OFFICE],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx', self::OFFICE], 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['xlsx', self::OFFICE], 'application/vnd.openxmlformats-officedocument.presentationml.presentation' => ['pptx', self::OFFICE],
    ];

    /** Ending => kind of message, type for WhatsApp and its size limit in MB. */
    private const OUTGOING = [
        'jpg' => ['image', 'image/jpeg', 5], 'jpeg' => ['image', 'image/jpeg', 5], 'png' => ['image', 'image/png', 5],
        'mp3' => ['audio', 'audio/mpeg', 16], 'm4a' => ['audio', 'audio/mp4', 16], 'ogg' => ['audio', 'audio/ogg', 16], 'aac' => ['audio', 'audio/aac', 16], 'amr' => ['audio', 'audio/amr', 16],
        'pdf' => ['document', 'application/pdf', 20], 'txt' => ['document', 'text/plain', 20], 'doc' => ['document', 'application/msword', 20], 'xls' => ['document', 'application/vnd.ms-excel', 20], 'ppt' => ['document', 'application/vnd.ms-powerpoint', 20],
        'docx' => ['document', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 20], 'xlsx' => ['document', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 20], 'pptx' => ['document', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 20],
    ];

    public const AUDIO = ['mp3', 'm4a', 'ogg', 'aac', 'amr'];

    public function __construct(private ServiceConnections $connections, private MessageFileService $files) {}

    /** What the webhook says about a file, or null when the message has none. */
    public static function of(array $message): ?array
    {
        $type = (string) ($message['type'] ?? '');
        $id = (string) ($message[$type]['id'] ?? '');

        return isset(self::TYPES[$type]) && preg_match('/^[A-Za-z0-9_.-]{1,190}$/', $id)
            ? ['id' => $id, 'type' => $type, 'name' => filled($message[$type]['filename'] ?? null) ? mb_substr((string) $message[$type]['filename'], 0, 200) : null, 'status' => 'waiting', 'error' => null] : null;
    }

    /** Stores the file of one message once. A lasting problem is written on the message; a passing one is thrown, so the job tries again. */
    public function fetch(InboxMessage $message): void
    {
        $media = $message->media;
        if (! $media || $media['status'] === 'stored') {
            return;
        }
        $connection = $this->connections->require(Provider::WhatsApp, $message->workspace_id);
        $about = $this->ask(fn () => $this->client($connection)->acceptJson()->get($this->url($media['id'])));
        $problem = $about->failed() ? 'WhatsApp no longer has this file. Ask the client to send it again.' : null;
        [$ending, $also] = self::INCOMING[$type = Str::lower(trim(Str::before((string) $about->json('mime_type'), ';')))] ?? [null, []];
        $problem ??= $ending ? null : 'This type of file is not accepted. Ask the client to send it another way.';
        $problem ??= (int) $about->json('file_size') > self::MAX_BYTES ? 'This file is larger than 20 MB.' : null;
        $problem ??= $this->isMeta((string) $about->json('url')) ? null : 'WhatsApp gave an address for this file that is not its own.';
        if ($problem) {
            $this->fail($message, $problem);

            return;
        }

        $content = $this->ask(fn () => $this->client($connection)->withoutRedirecting()->timeout(120)->get((string) $about->json('url')));
        $body = $content->body();
        $path = tempnam(sys_get_temp_dir(), 'wa');
        try {
            File::put($path, $body);
            $found = Str::lower((string) File::mimeType($path));
            $hash = (string) $about->json('sha256');
            $problem = match (true) {
                ! $content->successful() || $body === '' => 'WhatsApp did not hand over this file.',
                strlen($body) > self::MAX_BYTES => 'This file is larger than 20 MB.',
                $hash !== '' && ! hash_equals(Str::lower($hash), hash('sha256', $body)) => 'The file arrived damaged.',
                $found !== $type && ! in_array($found, $also, true) => 'The content of this file does not match its type, so it was not kept.',
                default => null,
            };
            if ($problem) {
                $this->fail($message, $problem);

                return;
            }
            $name = Str::beforeLast($media['name'] ?: self::TYPES[$media['type']], '.').".$ending";
            DB::transaction(function () use ($message, $path, $name, $type) {
                $fresh = InboxMessage::query()->lockForUpdate()->findOrFail($message->id);
                if (($fresh->media['status'] ?? '') !== 'stored') {
                    $this->files->attach($fresh, new UploadedFile($path, $name, $type, null, true), $type);
                    $fresh->update(['media' => [...$fresh->media, 'status' => 'stored', 'error' => null]]);
                }
            });
        } finally {
            File::delete($path);
        }
    }

    public function fail(InboxMessage $message, string $problem): void
    {
        $message->update(['media' => [...$message->media ?? [], 'status' => 'failed', 'error' => $problem]]);
    }

    /** Why WhatsApp would refuse this file, or null. */
    public static function problem(string $name, int $bytes): ?string
    {
        $rule = self::OUTGOING[Str::lower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;

        return match (true) {
            ! $rule => "WhatsApp does not accept \"$name\". Send a photo (JPG or PNG), a PDF, an Office file, a text file or a voice note, or use email.",
            $bytes > $rule[2] * 1024 * 1024 => "\"$name\" is too large for WhatsApp. The limit for this type is $rule[2] MB.",
            default => null,
        };
    }

    /**
     * Uploads the files, so that nothing is sent when one of them is refused.
     *
     * @param  list<array{name: string, content: string, mime: ?string}>  $files
     * @return list<array<string, mixed>> the part of each message that names its file
     */
    public function upload(PlatformIntegration $connection, array $files): array
    {
        return array_map(function (array $file) use ($connection) {
            if ($problem = self::problem($file['name'], strlen($file['content']))) {
                throw new ConnectorException($problem);
            }
            [$kind, $mime] = self::OUTGOING[Str::lower(pathinfo($file['name'], PATHINFO_EXTENSION))];
            $answer = $this->ask(fn () => $this->client($connection)->acceptJson()->timeout(120)->attach('file', $file['content'], $file['name'], ['Content-Type' => $mime])
                ->post($this->url(rawurlencode($connection->setting('phone_number_id')).'/media'), ['messaging_product' => 'whatsapp', 'type' => $mime]));
            if ($answer->failed() || blank($answer->json('id'))) {
                throw new ConnectorException("WhatsApp refused the file \"{$file['name']}\" (error ".(int) ($answer->json('error.code') ?? $answer->status()).'). Nothing was sent.');
            }

            return ['type' => $kind, $kind => ['id' => (string) $answer->json('id'), ...$kind === 'document' ? ['filename' => $file['name']] : []]];
        }, $files);
    }

    private function client(PlatformIntegration $connection): PendingRequest
    {
        return Http::withToken($connection->credentials['access_token'])->timeout(20)->connectTimeout(8);
    }

    private function url(string $path): string
    {
        return 'https://graph.facebook.com/'.config('portal.connectors.whatsapp.version')."/$path";
    }

    /** Too busy or not reachable is worth another try. */
    private function ask(callable $call): Response
    {
        try {
            $response = $call();
        } catch (ConnectionException) {
            throw new ConnectorException('WhatsApp could not be reached. Try again in a few minutes.');
        }
        if ($response->serverError() || $response->status() === 429) {
            throw new ConnectorException('WhatsApp is busy. Try again in a few minutes.');
        }

        return $response;
    }

    /** The access token travels with the download, so it only goes to Meta. */
    private function isMeta(string $url): bool
    {
        $host = Str::lower((string) parse_url($url, PHP_URL_HOST));

        return parse_url($url, PHP_URL_SCHEME) === 'https' && ($host === 'fbsbx.com' || str_ends_with($host, '.fbsbx.com'));
    }
}
