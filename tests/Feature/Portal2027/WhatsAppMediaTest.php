<?php

namespace Tests\Feature\Portal2027;

use App\Enums\PlatformIntegrationProvider as Provider;
use App\Jobs\Connectors\FetchMessageMedia;
use App\Jobs\Messaging\TriageMessage;
use App\Models\InboxMessage;
use App\Models\MessageFile;
use App\Models\OutboxMessage;
use App\Models\PlatformIntegration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Photos, documents and voice notes by WhatsApp, with prepared answers only: nothing reaches Meta. */
class WhatsAppMediaTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    private const FILE = 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=1';

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    /** @var array<string, mixed> */
    private array $about = [];

    private mixed $content = null;

    private ?string $refuse = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        Storage::fake('local');
        Queue::fake([TriageMessage::class]);
        PlatformIntegration::query()->updateOrCreate(['provider' => Provider::WhatsApp], ['status' => 'connected', 'connected_at' => now(), 'credentials' => ['access_token' => 'wa-token', 'app_secret' => 'meta-secret', 'verify_token' => 'v'], 'settings' => ['workspace_id' => $this->space->id, 'phone_number_id' => '555']]);
        $this->account->contacts()->first()->update(['phone' => '+61 400 111 222']);
        $png = base64_decode(self::PNG);
        $this->content = $png;
        $this->about = ['url' => self::FILE, 'mime_type' => 'image/png', 'sha256' => hash('sha256', $png), 'file_size' => strlen($png)];
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => match (true) {
            $request->url() === self::FILE => is_string($this->content) ? Http::response($this->content) : $this->content,
            str_ends_with($request->url(), '/555/media') => $this->refuse === 'media' ? Http::response(['error' => ['code' => 131053]], 400) : Http::response(['id' => 'up-1']),
            str_ends_with($request->url(), '/555/messages') => $this->refuse === 'file' && $request['type'] !== 'text' ? Http::response(['error' => ['code' => 131052]], 400) : Http::response(['messages' => [['id' => 'wamid.out']]]),
            str_ends_with($request->url(), '/media-1') => Http::response($this->about),
            default => Http::response([], 404),
        });
    }

    private function receive(string $type = 'image', array $more = [], string $id = 'wamid.1'): InboxMessage
    {
        $body = json_encode(['entry' => [['changes' => [['value' => ['metadata' => ['phone_number_id' => '555'], 'messages' => [['from' => '61400111222', 'id' => $id, 'type' => $type, $type => ['id' => 'media-1', ...$more]]]]]]]]]);
        $this->call('POST', '/webhooks/whatsapp', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-secret')], content: $body)->assertOk();

        return InboxMessage::query()->where('external_id', $id)->sole();
    }

    public function test_a_photo_is_stored_privately_once_and_only_its_readers_may_open_it(): void
    {
        $message = $this->receive(more: ['caption' => 'Use this one']);
        $this->receive(more: ['caption' => 'Use this one']);
        $this->assertSame(["Use this one\n(Photo)", 'stored'], [$message->body, $message->media['status']]);
        $file = MessageFile::query()->sole();
        $this->assertSame(['Photo.png', 'image/png', $message->id], [$file->original_name, $file->mime_type, $file->inbox_message_id]);
        $this->assertStringStartsWith("workspaces/{$this->space->id}/messages/", $file->storage_path);
        Http::assertSent(fn (Request $request) => $request->url() === self::FILE && $request->hasHeader('Authorization', 'Bearer wa-token'));

        $message->update(['assigned_to' => $this->people['team_leader']->id]);
        $shown = $this->as('team_leader')->getJson($this->url("inbox/$message->id"))->assertOk()->assertJsonPath('data.media.status', 'stored')->assertJsonMissing(['id' => 'media-1']);
        $this->get($shown->json('data.files.0.url'))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        foreach (['sales', 'writer', 'client'] as $role) {
            $this->assertContains($this->as($role)->get($shown->json('data.files.0.url'))->status(), [403, 404], $role);
        }
        // The job may run twice.
        $this->app->call([new FetchMessageMedia($this->space->id, $message->id), 'handle']);
        $this->assertSame(1, MessageFile::query()->count());
    }

    public function test_a_voice_note_and_a_document_keep_their_kind(): void
    {
        $this->content = "OggS\0\2".str_repeat("\0", 20)."\1\x13OpusHead\1\1".str_repeat("\0", 40);
        $this->about = ['url' => self::FILE, 'mime_type' => 'audio/ogg; codecs=opus', 'file_size' => strlen($this->content)];
        $this->assertSame(['(Voice note)', 'stored'], [($voice = $this->receive('audio'))->body, $voice->media['status']]);
        $this->content = "%PDF-1.4\n%%EOF";
        $this->about = ['url' => self::FILE, 'mime_type' => 'application/pdf', 'file_size' => 14];
        $this->receive('document', ['filename' => '../../Brand guide.exe'], 'wamid.2');
        $this->assertSame(['Voice note.ogg', 'Brand guide.pdf'], MessageFile::query()->orderBy('id')->pluck('original_name')->all());
    }

    public function test_a_file_that_is_too_large_unknown_changed_or_from_elsewhere_is_not_kept(): void
    {
        $about = $this->about;
        $cases = [
            'larger than 20 MB' => fn () => $this->about['file_size'] = 30 * 1024 * 1024, 'not accepted' => fn () => $this->about['mime_type'] = 'application/x-msdownload',
            'not its own' => fn () => $this->about['url'] = 'https://lookaside.fbsbx.com.evil.example/x', 'damaged' => fn () => $this->about['sha256'] = str_repeat('a', 64),
            'does not match' => fn () => $this->about['mime_type'] = 'application/pdf',
        ];
        foreach (array_keys($cases) as $index => $text) {
            $this->about = $about;
            $cases[$text]();
            $message = $this->receive(id: "wamid.$index");
            $this->assertSame('failed', $message->media['status']);
            $this->assertStringContainsString($text, $message->media['error']);
        }
        $this->assertSame(0, MessageFile::query()->count());
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'evil.example'));

        // A person can try again, but only one who may answer the message.
        $this->about = $about;
        $this->as('sales')->postJson($this->url("inbox/$message->id/media"))->assertNotFound();
        $this->as('writer')->postJson($this->url("inbox/$message->id/media"))->assertForbidden();
        $this->as('admin')->postJson($this->url("inbox/$message->id/media"))->assertOk()->assertJsonPath('data.media.status', 'stored');
        $this->postJson($this->url("inbox/$message->id/media"))->assertUnprocessable();
    }

    public function test_a_passing_problem_is_tried_again_and_then_explained(): void
    {
        Queue::fake([TriageMessage::class, FetchMessageMedia::class]);
        $message = $this->receive();
        Queue::assertPushedOn('connectors', FetchMessageMedia::class);
        $this->content = Http::response('', 503);
        $job = new FetchMessageMedia($this->space->id, $message->id);
        try {
            $this->app->call([$job, 'handle']);
            $this->fail('A busy service must be tried again.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('waiting', $message->refresh()->media['status']);
        }
        $job->failed($exception);
        $this->assertSame(['failed', 'WhatsApp is busy. Try again in a few minutes.'], [$message->refresh()->media['status'], $message->media['error']]);
    }

    /** @return array{InboxMessage, OutboxMessage} */
    private function answer(array $files): array
    {
        $message = $this->receive();
        $message->update(['assigned_to' => $this->people['team_leader']->id]);
        $this->as('team_leader')->post($this->url("inbox/$message->id/reply"), ['body' => 'Here it is.', 'files' => $files], ['Accept' => 'application/json'])->assertOk();

        return [$message, OutboxMessage::query()->sole()];
    }

    public function test_a_reply_carries_its_approved_files_in_order(): void
    {
        [, $reply] = $this->answer([UploadedFile::fake()->createWithContent('Plan.pdf', "%PDF-1.4\n%%EOF"), UploadedFile::fake()->createWithContent('Logo.png', base64_decode(self::PNG))]);
        $this->assertSame('whatsapp', $reply->channel);
        $this->assertCount(2, $reply->document_ids);
        $hash = $this->getJson($this->url('outbox'))->json('data.0.content_hash');
        $this->postJson($this->url("outbox/$reply->id/approve"), ['send' => true, 'content_hash' => $hash])->assertOk()->assertJsonPath('data.delivery', 'simulated');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/555/'));

        config(['portal.outbound_mail' => 'mail']);
        $reply->approvals()->delete();
        $second = $reply->replicate()->fill(['status' => 'waiting', 'source_key' => null, 'sent_at' => null, 'delivery' => null]);
        $second->save();
        $this->postJson($this->url("outbox/$second->id/approve"), ['send' => true, 'content_hash' => $hash])->assertOk()->assertJsonPath('data.delivery', 'whatsapp');
        $sent = Http::recorded(fn (Request $request) => str_contains($request->url(), '/555/'))->map(fn ($pair) => str_ends_with($pair[0]->url(), '/media') ? 'upload' : $pair[0]['type'])->values()->all();
        $this->assertSame(['upload', 'upload', 'text', 'document', 'image'], $sent);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/messages') && $request['type'] === 'document' && $request['document'] === ['id' => 'up-1', 'filename' => 'Plan.pdf']);
    }

    public function test_a_refused_upload_sends_nothing_and_a_late_problem_is_recorded(): void
    {
        [, $reply] = $this->answer([UploadedFile::fake()->createWithContent('Plan.pdf', "%PDF-1.4\n%%EOF")]);
        config(['portal.outbound_mail' => 'mail']);
        $this->postJson($this->url("outbox/$reply->id/approve"))->assertOk();
        $this->refuse = 'media';
        $this->postJson($this->url("outbox/$reply->id/send"))->assertUnprocessable();
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/messages'));
        $this->assertSame('approved', $reply->refresh()->status->value);
        $this->refuse = 'file';
        $this->postJson($this->url("outbox/$reply->id/send"))->assertOk()->assertJsonPath('data.delivery', 'whatsapp_partly')->assertJsonPath('data.status', 'sent');
    }

    public function test_types_whatsapp_refuses_are_named_before_anything_is_approved(): void
    {
        $message = $this->receive();
        $message->update(['assigned_to' => $this->people['team_leader']->id]);
        $reply = fn (UploadedFile $file) => $this->as('team_leader')->post($this->url("inbox/$message->id/reply"), ['body' => 'Here.', 'files' => [$file]], ['Accept' => 'application/json']);
        $reply(UploadedFile::fake()->createWithContent('list.csv', "a,b\n1,2\n"))->assertUnprocessable()->assertJsonPath('errors.document_ids.0', fn ($text) => str_contains($text, 'list.csv'));
        $this->assertSame([0, 0], [OutboxMessage::query()->count(), $this->account->documents()->count()]);
        $reply(UploadedFile::fake()->create('tool.exe', 5))->assertUnprocessable();
        $reply(UploadedFile::fake()->createWithContent('Note.ogg', "OggS\0\2".str_repeat("\0", 20)."\1\x13OpusHead\1\1".str_repeat("\0", 40)))->assertOk();
        $this->assertCount(1, OutboxMessage::query()->sole()->document_ids);
    }
}
