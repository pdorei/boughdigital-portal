<?php

namespace Tests\Feature\Portal2027;

use App\Enums\IntegrationProvider;
use App\Enums\PlatformIntegrationProvider as Provider;
use App\Jobs\Connectors\FindLeads;
use App\Jobs\Connectors\ReadMailbox;
use App\Jobs\Connectors\ReadXeroPayments;
use App\Jobs\Connectors\RefreshIntegration;
use App\Jobs\Messaging\TriageMessage;
use App\Models\ClientIntegration;
use App\Models\ContentCalendarEntry;
use App\Models\InboxMessage;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\OutboxMessage;
use App\Models\PlatformIntegration;
use App\Models\SalesType;
use App\Models\WriterInvoice;
use App\Services\Connectors\GmailService;
use App\Services\Connectors\ServiceConnections;
use App\Services\Messaging\OutboundMail;
use App\Services\Web\PublicPage;
use App\Support\PieceHtml;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** The outside services, with prepared answers only: no test reaches a real one. */
class ConnectorsTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    private const SHEET = 'https://docs.google.com/spreadsheets/d/1abcdefghijklmnopqrstuvwxyz012345/edit';

    /** @var array<string, mixed> start of an address, or method and start => answer */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            foreach ($this->answers as $start => $answer) {
                [$method, $url] = str_contains($start, ' ') ? explode(' ', $start, 2) : [$request->method(), $start];
                if ($request->method() === $method && str_starts_with($request->url(), $url)) {
                    $answer = $answer instanceof \Closure ? $answer($request) : $answer;

                    return is_array($answer) ? Http::response($answer) : $answer;
                }
            }

            return Http::response(['error' => ['status' => 'NOT_PREPARED']], 404);
        });
        $this->app->instance(PublicPage::class, new PublicPage(fn (string $host): array => $host === 'inside.example' ? ['10.0.0.8'] : ['93.184.216.34']));
    }

    private function connect(Provider $provider, array $credentials = [], array $settings = [], ?int $workspace = null): PlatformIntegration
    {
        $scopes = implode(' ', array_map(fn ($scope) => "https://www.googleapis.com/auth/$scope", array_keys(ServiceConnections::GOOGLE_FEATURES)));

        return PlatformIntegration::query()->updateOrCreate(['provider' => $provider], ['status' => 'connected', 'connected_at' => now()->subDay(),
            'credentials' => ['client_secret' => 'app-secret', 'access_token' => 'token-1', 'refresh_token' => 'refresh-1', 'expires_at' => now()->addHour()->getTimestamp(), ...$credentials],
            'settings' => ['client_id' => 'app-id', 'workspace_id' => $workspace ?? $this->space->id, 'account_name' => 'marketing@agency.example', 'scope' => $scopes, ...$settings],
        ]);
    }

    private function clientConnection(IntegrationProvider $provider, string $reference, array $more = []): ClientIntegration
    {
        return $this->account->integrations()->create(['provider' => $provider, 'auth_type' => 'reference', 'status' => 'connected', 'connected_at' => now(), 'credentials' => ['reference' => $reference, ...$more]]);
    }

    private function mail(string $id, string $from, string $text, array $headers = [], array $parts = []): array
    {
        $encode = fn (string $value) => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');

        return ['id' => $id, 'threadId' => "thread-$id", 'payload' => ['mimeType' => 'multipart/mixed', 'headers' => array_map(fn ($name, $value) => compact('name', 'value'), array_keys($all = ['From' => $from, 'Subject' => 'About our article', 'Message-ID' => "<$id@mail.example>", ...$headers]), $all),
            'parts' => [['mimeType' => 'text/plain', 'headers' => [['name' => 'Content-Type', 'value' => 'text/plain; charset="UTF-8"']], 'body' => ['data' => $encode($text)]], ...$parts]]];
    }

    // Connections.

    public function test_only_a_super_admin_sets_up_connections_and_secrets_never_come_back(): void
    {
        foreach (['admin', 'team_leader', 'sales', 'writer', 'va', 'client'] as $role) {
            $this->as($role)->patchJson('/admin/api/connections/google', ['workspace_id' => $this->space->id])->assertForbidden();
            $this->as($role)->get('/admin/connections/google/connect')->assertForbidden();
            $this->as($role)->get('/admin/connections/google/callback?code=x&state=y')->assertForbidden();
        }
        $this->as('owner')->patchJson('/admin/api/connections/google', ['client_id' => 'app-id'])->assertJsonValidationErrors('workspace_id');
        $this->as('owner')->patchJson('/admin/api/connections/google', ['workspace_id' => $this->space->id, 'client_id' => 'app-id'])->assertJsonValidationErrors('client_secret');
        $answer = $this->as('owner')->patchJson('/admin/api/connections/google', ['workspace_id' => $this->space->id, 'client_id' => 'app-id', 'client_secret' => 'very-secret-value'])->assertOk()
            ->assertJsonPath('data.google.can_connect', true)->assertJsonPath('data.google.connected', false);
        $this->assertStringNotContainsString('very-secret-value', $answer->getContent());
        $this->assertStringNotContainsString('very-secret-value', (string) DB::table('platform_integrations')->where('provider', 'google')->value('credentials'));
        $this->assertStringNotContainsString('very-secret-value', DB::table('activity_log')->get()->toJson());
        // A blank secret keeps the saved one.
        $this->as('owner')->patchJson('/admin/api/connections/google', ['workspace_id' => $this->space->id, 'client_id' => 'app-id', 'client_secret' => null])->assertOk()->assertJsonPath('data.google.can_connect', true);
    }

    public function test_signing_in_needs_the_state_of_this_session_and_works_once(): void
    {
        $this->connect(Provider::Google, ['access_token' => null, 'refresh_token' => null])->update(['status' => 'disconnected']);
        $this->answers = ['https://oauth2.googleapis.com/token' => ['access_token' => 'new-token', 'refresh_token' => 'new-refresh', 'expires_in' => 3600, 'scope' => 'openid https://www.googleapis.com/auth/gmail.send'], 'https://openidconnect.googleapis.com' => ['email' => 'marketing@agency.example']];

        $this->as('owner')->get('/admin/connections/google/callback?code=stolen&state=guess')->assertRedirect('/admin/connections');
        Http::assertNothingSent();
        $target = $this->as('owner')->get('/admin/connections/google/connect')->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/', $target);
        $this->assertStringNotContainsString('app-secret', $target);
        parse_str(parse_url($target, PHP_URL_QUERY), $query);
        $this->get('/admin/connections/google/callback?code=good&state='.$query['state'])->assertSessionHas('status', 'Google Workspace connected as marketing@agency.example.');

        $connections = app(ServiceConnections::class);
        $this->assertTrue($connections->allows('gmail.send', $this->space->id));
        $this->assertFalse($connections->allows('gmail.readonly', $this->space->id), 'A part that was not accepted stays off.');
        $this->assertFalse($connections->allows('gmail.send', $this->other->id), 'The account belongs to one workspace.');
        Http::assertSentCount(2);
        $this->get('/admin/connections/google/callback?code=good&state='.$query['state']);
        Http::assertSentCount(2);
    }

    public function test_a_token_is_refreshed_once_and_a_refusal_asks_to_connect_again(): void
    {
        $this->connect(Provider::Google, ['expires_at' => now()->subMinute()->getTimestamp()]);
        $this->answers = ['https://oauth2.googleapis.com/token' => ['access_token' => 'token-2', 'expires_in' => 3600]];
        $connections = app(ServiceConnections::class);
        $this->assertSame('token-2', $connections->token(Provider::Google));
        $this->assertSame('token-2', $connections->token(Provider::Google));
        Http::assertSentCount(1);
        $this->assertSame('refresh-1', PlatformIntegration::for(Provider::Google)->credentials['refresh_token'], 'Google keeps the refresh token.');

        $this->travel(2)->hours();
        $this->answers = ['https://oauth2.googleapis.com/token' => Http::response('busy', 503)];
        rescue(fn () => $connections->token(Provider::Google), report: false);
        $this->assertTrue(PlatformIntegration::for(Provider::Google)->isConnected(), 'A busy service is not a refusal.');
        $this->answers = ['https://oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'secret detail'], 400)];
        rescue(fn () => $connections->token(Provider::Google), report: false);
        $this->assertSame('error', PlatformIntegration::for(Provider::Google)->status->value);
        $this->assertStringNotContainsString('secret detail', PlatformIntegration::for(Provider::Google)->last_error);
        $this->as('owner')->getJson('/admin/api/connections')->assertJsonPath('data.google.needs_reconnect', true);
    }

    public function test_a_copy_that_may_not_write_changes_nothing_outside(): void
    {
        config(['portal.live_services' => false, 'portal.outbound_mail' => 'gmail']);
        $this->connect(Provider::Google);
        $piece = $this->piece(['brief' => ['summary' => 'Say it plainly']]);
        $this->as('team_leader')->postJson($this->url("delivery/articles/$piece->id/google-doc/brief"))->assertUnprocessable();
        try {
            app(GmailService::class)->send($this->space->id, 'kim@acorn.example', 'Hello', 'Text');
            $this->fail('Nothing may be sent.');
        } catch (\RuntimeException) {
        }
        Http::assertNothingSent();
    }

    // Gmail.

    public function test_new_mail_arrives_once_in_the_inbox_of_its_client(): void
    {
        Queue::fake([TriageMessage::class]);
        Storage::fake('local');
        $this->connect(Provider::Google);
        $pdf = rtrim(strtr(base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF"), '+/', '-_'), '=');
        $mails = [
            'm1' => $this->mail('m1', '"Kim O." <Kim@Acorn.example>', "I approve it.\n\nOn Mon, 1 Dec 2026 at 10:00, Agency <marketing@agency.example> wrote:\n> Please approve the second article", ['Subject' => '=?UTF-8?Q?Our_caf=C3=A9_article?='], [
                ['mimeType' => 'application/pdf', 'filename' => 'notes.pdf', 'body' => ['attachmentId' => 'a1', 'size' => 60]], ['mimeType' => 'application/x-sh', 'filename' => 'run.sh', 'body' => ['attachmentId' => 'a2', 'size' => 10]],
            ]),
            'm2' => $this->mail('m2', 'News <news@shop.example>', 'Sale', ['List-Unsubscribe' => '<https://shop.example/u>']),
            'm3' => $this->mail('m3', 'Agency <marketing@agency.example>', 'Our own'),
            'm4' => $this->mail('m4', 'stranger@else.example', 'Do you write articles?'),
        ];
        $this->answers = [
            'https://gmail.googleapis.com/gmail/v1/users/me/messages?' => ['messages' => array_map(fn ($id) => ['id' => $id], array_reverse(array_keys($mails)))],
            'https://gmail.googleapis.com/gmail/v1/users/me/messages/m1/attachments/a1' => ['data' => $pdf], 'https://gmail.googleapis.com/gmail/v1/users/me/messages/m1/attachments/a2' => ['data' => 'ZWNobyAx'],
            ...array_combine(array_map(fn ($id) => "https://gmail.googleapis.com/gmail/v1/users/me/messages/$id", array_keys($mails)), $mails),
        ];
        ReadMailbox::dispatchSync($this->space->id);
        ReadMailbox::dispatchSync($this->space->id);

        $this->assertSame(2, InboxMessage::query()->count());
        $first = InboxMessage::query()->where('external_id', 'm1')->sole();
        $this->assertSame([$this->account->id, 'Kim O.', 'kim@acorn.example', 'Our café article', 'thread-m1', '<m1@mail.example>'], [$first->client_id, $first->from_name, $first->from_address, $first->subject, $first->thread_id, $first->mail_id]);
        $this->assertStringContainsString('I approve it.', $first->body);
        $this->assertStringNotContainsString('second article', $first->body, 'The quoted text is not a new message.');
        $this->assertStringContainsString('run.sh', $first->body);
        $this->assertSame(['notes.pdf'], $first->files->pluck('original_name')->all());
        $this->assertNull(InboxMessage::query()->where('external_id', 'm4')->sole()->client_id);
        Queue::assertPushed(TriageMessage::class, 2);
        $this->assertSame(0, InboxMessage::query()->where('workspace_id', $this->other->id)->count());
    }

    public function test_a_colleague_in_a_known_conversation_belongs_to_the_same_client(): void
    {
        Queue::fake([TriageMessage::class]);
        $this->connect(Provider::Google);
        InboxMessage::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'channel' => 'email', 'from_name' => 'Kim', 'body' => 'Hi', 'received_at' => now(), 'thread_id' => 'thread-m9']);
        $this->answers = ['https://gmail.googleapis.com/gmail/v1/users/me/messages?' => ['messages' => [['id' => 'm9']]], 'https://gmail.googleapis.com/gmail/v1/users/me/messages/m9' => $this->mail('m9', 'Sam <sam@elsewhere.example>', 'Same here')];
        ReadMailbox::dispatchSync($this->space->id);
        $this->assertSame($this->account->id, InboxMessage::query()->where('external_id', 'm9')->sole()->client_id);
    }

    public function test_a_reply_waits_for_approval_and_then_stays_in_the_conversation(): void
    {
        config(['portal.outbound_mail' => 'gmail']);
        $this->connect(Provider::Google);
        $this->answers = ['https://gmail.googleapis.com/gmail/v1/users/me/messages/send' => ['id' => 's1', 'threadId' => 'thread-m1']];
        $message = InboxMessage::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'assigned_to' => $this->people['team_leader']->id, 'channel' => 'email', 'external_id' => 'm1', 'from_name' => 'Kim', 'from_address' => 'kim@acorn.example', 'subject' => 'Re: Our article', 'thread_id' => 'thread-m1', 'mail_id' => '<m1@mail.example>', 'body' => 'When?', 'received_at' => now()]);
        $this->as('team_leader')->postJson($this->url("inbox/$message->id/reply"), ['body' => 'On Friday.'])->assertOk();
        $email = OutboxMessage::query()->sole();
        $this->assertSame('Re: Our article', $email->subject);
        foreach (['owner', 'admin', 'team_leader'] as $role) {
            $this->as($role)->postJson($this->url("outbox/$email->id/send"))->assertUnprocessable();
        }
        Http::assertNothingSent();
        $this->as('team_leader')->postJson($this->url("outbox/$email->id/approve"))->assertOk();
        $this->as('team_leader')->postJson($this->url("outbox/$email->id/send"))->assertOk()->assertJsonPath('data.delivery', 'gmail');
        Http::assertSent(function (Request $request) {
            $mime = base64_decode(strtr($request['raw'], '-_', '+/'));

            return $request['threadId'] === 'thread-m1' && str_contains($mime, 'In-Reply-To: <m1@mail.example>') && str_contains($mime, 'To: kim@acorn.example') && str_contains($mime, 'On Friday.') && str_contains($mime, 'marketing@agency.example');
        });
    }

    public function test_a_follow_up_joins_the_earlier_conversation(): void
    {
        config(['portal.outbound_mail' => 'gmail']);
        $this->connect(Provider::Google);
        $first = ['payload' => ['headers' => [['name' => 'Subject', 'value' => 'An idea for Harbour'], ['name' => 'Message-Id', 'value' => '<a@mail.example>']]]];
        $this->answers = ['https://gmail.googleapis.com/gmail/v1/users/me/threads/t1' => ['messages' => [$first]], 'https://gmail.googleapis.com/gmail/v1/users/me/messages/send' => ['id' => 's2', 'threadId' => 't1']];
        $mail = app(OutboundMail::class);
        $this->assertSame('gmail', $mail->send('hi@harbour.example', 'Did you see this?', 'Hello', workspaceId: $this->space->id, threadId: 't1'));
        $sent = fn (string $subject, bool $joined) => fn (Request $request) => str_ends_with($request->url(), '/messages/send') && isset($request['threadId']) === $joined
            && str_contains($mime = base64_decode(strtr($request['raw'], '-_', '+/')), "Subject: $subject") && str_contains($mime, 'In-Reply-To: <a@mail.example>') === $joined;
        Http::assertSent($sent('Re: An idea for Harbour', true));

        // The conversation is gone: the email leaves as a new one.
        $this->answers = ['https://gmail.googleapis.com/gmail/v1/users/me/messages/send' => ['id' => 's3', 'threadId' => 't3']];
        $mail->send('hi@harbour.example', 'Did you see this?', 'Hello', workspaceId: $this->space->id, threadId: 't1');
        Http::assertSent($sent('Did you see this?', false));
        $this->assertSame('t3', $mail->threadId);
    }

    public function test_mail_of_another_workspace_never_leaves_through_this_mailbox(): void
    {
        config(['portal.outbound_mail' => 'gmail']);
        $this->connect(Provider::Google, workspace: $this->other->id);
        $this->expectExceptionMessage('not connected for this workspace');
        app(GmailService::class)->send($this->space->id, 'kim@acorn.example', 'Hello', 'Text');
    }

    // Documents and WordPress.

    public function test_text_becomes_safe_html(): void
    {
        $this->assertSame('<h2>Why</h2><p>Read <a href="https://a.example/?x=1&amp;y=2">this <strong>now</strong></a> &amp; &lt;script&gt;alert(1)&lt;/script&gt;</p><ul><li>one<ol start="3"><li>three</li><li><em>four</em></li></ol></li><li>two</li></ul><p>[bad](javascript:alert(1))</p>',
            PieceHtml::from("## Why\nRead [this **now**](https://a.example/?x=1&y=2) & <script>alert(1)</script>\n- one\n  3. three\n  4. *four*\n- two\n\n[bad](javascript:alert(1))"));
    }

    public function test_a_document_is_made_once_and_only_by_who_manages_the_work(): void
    {
        $this->connect(Provider::Google);
        $piece = $this->piece(['brief' => ['summary' => 'Say it plainly'], 'primary_keyword' => 'lawyer']);
        $this->answers = ['https://www.googleapis.com/drive/v3/files' => ['id' => 'folder-1'], 'https://www.googleapis.com/upload/drive/v3/files' => ['id' => 'doc-1', 'webViewLink' => 'https://docs.google.com/document/d/doc-1/edit']];
        $this->as('writer')->postJson($this->url("delivery/articles/$piece->id/google-doc/brief"))->assertForbidden();
        $this->as('client')->postJson($this->url("delivery/articles/$piece->id/google-doc/brief"))->assertStatus(403);
        $this->as('team_leader')->postJson($this->url("delivery/articles/$piece->id/google-doc/brief"))->assertOk()->assertJsonPath('data.brief_doc_url', 'https://docs.google.com/document/d/doc-1/edit');
        $this->as('team_leader')->postJson($this->url("delivery/articles/$piece->id/google-doc/brief"))->assertUnprocessable();
        $this->as('team_leader')->postJson($this->url("delivery/articles/$piece->id/google-doc/draft"))->assertOk();
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'upload') && str_contains($request->body(), 'Say it plainly') && str_contains($request->body(), '"parents":["folder-1"]'));
        $this->assertSame('writing', $piece->refresh()->stage->value);
    }

    public function test_an_approved_piece_goes_to_wordpress_as_a_draft_and_never_live(): void
    {
        $piece = $this->piece(['stage' => 'approved', 'client_approved_at' => now(), 'content_body' => '## Hello', 'slug' => 'hello']);
        $path = $this->url("delivery/articles/$piece->id/wordpress");
        $this->as('va')->postJson($path)->assertUnprocessable();
        $connection = $this->clientConnection(IntegrationProvider::WordPress, 'https://acorn.example/wp-admin/', ['username' => 'bough', 'app_password' => 'abcd efgh']);
        $this->answers = ['https://acorn.example/wp-json/wp/v2/posts' => ['id' => 77, 'status' => 'draft', 'link' => 'https://acorn.example/?p=77']];
        $this->as('writer')->postJson($path)->assertForbidden();
        $this->as('va')->getJson($this->url('delivery/uploads'))->assertOk()->assertJsonPath('data.waiting.0.can_wordpress', true)->assertDontSee('abcd');
        $this->as('va')->postJson($path)->assertOk()->assertJsonPath('data.wordpress_url', 'https://acorn.example/wp-admin/post.php?post=77&action=edit');
        $this->as('va')->postJson($path)->assertUnprocessable();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['status'] === 'draft' && $request['content'] === '<h2>Hello</h2>' && $request->hasHeader('Authorization', 'Basic '.base64_encode('bough:abcdefgh')));
        $this->assertSame('approved', $piece->refresh()->stage->value);

        // Landing pages belong under Pages. An empty excerpt is filled from the meta description.
        $page = $this->piece(['title' => 'Our services', 'stage' => 'approved', 'client_approved_at' => now(), 'content_body' => 'Hello', 'slug' => 'services', 'content_type' => 'landing_page', 'meta_description' => 'What we do']);
        $this->answers = ['https://acorn.example/wp-json/wp/v2/pages' => ['id' => 78, 'status' => 'draft']];
        $this->as('va')->postJson($this->url("delivery/articles/$page->id/wordpress"))->assertOk();
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/wp/v2/pages') && $request['excerpt'] === 'What we do');

        // The address is typed by a person: it may not point inside, nor pass the password on.
        $piece->forceFill(['wordpress_id' => null])->save();
        foreach (['https://inside.example', 'https://acorn.example:8443'] as $address) {
            $connection->update(['credentials' => ['reference' => $address, 'username' => 'bough', 'app_password' => 'x']]);
            $this->as('va')->postJson($path)->assertUnprocessable();
        }
        Http::assertSentCount(2);
        $connection->update(['credentials' => ['reference' => 'https://moved.example', 'username' => 'bough', 'app_password' => 'x']]);
        $this->answers = ['https://moved.example' => Http::response('', 302, ['Location' => 'https://evil.example/'])];
        $this->as('va')->postJson($path)->assertUnprocessable();
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'evil.example'));
    }

    // Tracker sheet.

    public function test_a_tracker_sheet_and_the_calendar_follow_each_other(): void
    {
        $this->connect(Provider::Google);
        $entry = fn (string $title) => ContentCalendarEntry::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'title' => $title, 'status' => 'planned', 'content_type' => 'article', 'due_date' => '2027-01-10'])->refresh();
        [$one, $two] = [$entry('One'), $entry('Two')];
        $link = $this->clientConnection(IntegrationProvider::GoogleSheet, self::SHEET, ['tab' => 'Plan', 'column_title' => 'Topic']);
        $grid = [['Topic', 'Due date', 'Notes'], ['From the client', '15/01/2027', 'keep me']];
        // A small sheet that remembers what is written to it.
        $this->answers = [
            'POST https://sheets.googleapis.com/v4/spreadsheets/1abcdefghijklmnopqrstuvwxyz012345/values:batchUpdate' => function (Request $request) use (&$grid) {
                $this->assertSame('RAW', $request['valueInputOption']);
                foreach ($request['data'] as $cell) {
                    preg_match("/^'Plan'!([A-Z])(\d+)$/", $cell['range'], $at);
                    $row = (int) $at[2] - 1;
                    $grid[$row] = array_replace(array_fill(0, 8, ''), $grid[$row] ?? [], [ord($at[1]) - 65 => $cell['values'][0][0]]);
                }

                return [];
            },
            'POST https://sheets.googleapis.com' => function (Request $request) use (&$grid) {
                array_push($grid, ...$request['values']);

                return [];
            },
            'GET https://sheets.googleapis.com' => function () use (&$grid) {
                return ['values' => $grid];
            },
        ];
        $sync = function () use ($link) {
            RefreshIntegration::dispatchSync($this->space->id, $link->id);
            $this->assertSame('connected', $link->refresh()->status->value, (string) $link->last_error);
        };
        $sync();
        $added = ContentCalendarEntry::query()->where('title', 'From the client')->sole();
        $this->assertSame([$this->account->id, '2027-01-15'], [$added->client_id, $added->due_date->toDateString()]);
        $this->assertSame(['From the client', '15/01/2027', 'keep me', (string) $added->id], array_slice($grid[1], 0, 4));
        $this->assertSame([['One', '2027-01-10', '', (string) $one->id], ['Two', '2027-01-10', '', (string) $two->id]], array_slice($grid, 2));
        $sync();
        $this->assertSame(3, ContentCalendarEntry::query()->count(), 'A second sync adds nothing.');
        $this->assertCount(4, $grid);

        // One side each, then both.
        $grid[2][0] = 'One, renamed in the sheet';
        $two->update(['title' => 'Two, renamed in the portal']);
        $sync();
        $this->assertSame('One, renamed in the sheet', $one->refresh()->title);
        $this->assertSame('Two, renamed in the portal', $grid[3][0]);
        $grid[2][0] = 'Sheet version';
        $one->update(['title' => 'Portal version']);
        $grid[3][1] = 'next week';
        $sync();
        $this->assertSame('Portal version', $grid[2][0]);
        $this->assertSame(['next week', '2027-01-10'], [$grid[3][1], $two->refresh()->due_date->toDateString()], 'What cannot be read is left alone and reported.');
        $this->assertStringContainsString('Row 4 has a date', $link->last_error);

        // Nothing is deleted on either side, and a row that was removed does not come back.
        $grid[3][1] = '';
        array_splice($grid, 2, 1);
        $sync();
        $this->assertCount(3, $grid);
        $this->assertNotNull($one->fresh());
        $this->assertNull($two->refresh()->due_date);
    }

    public function test_an_empty_sheet_gets_type_and_words_and_no_writer(): void
    {
        $this->connect(Provider::Google);
        ContentCalendarEntry::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'title' => 'One', 'status' => 'planned', 'content_type' => 'landing_page', 'assigned_writer_id' => $this->people['writer']->id]);
        $link = $this->clientConnection(IntegrationProvider::GoogleSheet, self::SHEET);
        $sent = [];
        $this->answers = ['GET https://sheets.googleapis.com' => ['values' => []], 'POST https://sheets.googleapis.com' => function (Request $request) use (&$sent) {
            $sent[] = $request->body();

            return [];
        }];
        RefreshIntegration::dispatchSync($this->space->id, $link->id);
        $all = implode($sent);
        $this->assertStringContainsString('"Type"', $all);
        $this->assertStringContainsString('"Words"', $all);
        $this->assertStringContainsString('"Landing page"', $all);
        $this->assertStringNotContainsString($this->people['writer']->name, $all, 'The client may read this sheet.');

        // Somebody who wants the writer there adds the column.
        $sent = [];
        $this->answers['GET https://sheets.googleapis.com'] = ['values' => [['Portal ID', 'Title', 'Writer']]];
        $link->refresh()->forceFill(['settings' => []])->save();
        RefreshIntegration::dispatchSync($this->space->id, $link->id);
        $this->assertStringContainsString($this->people['writer']->name, implode($sent));
    }

    public function test_the_portal_warns_when_google_is_not_the_shared_account(): void
    {
        config(['portal.connectors.google.account' => 'shared@agency.example']);
        $connection = $this->connect(Provider::Google);
        $this->as('owner')->getJson('/admin/api/connections')->assertOk()->assertJsonPath('data.google.expected_account', 'shared@agency.example');
        $connection->update(['settings' => [...$connection->settings, 'account_name' => 'Shared@agency.example']]);
        $this->getJson('/admin/api/connections')->assertOk()->assertJsonPath('data.google.expected_account', null);
    }

    public function test_a_sheet_cannot_reach_the_entry_of_another_client(): void
    {
        $this->connect(Provider::Google);
        $foreign = ContentCalendarEntry::query()->create(['workspace_id' => $this->other->id, 'client_id' => $this->foreign->id, 'title' => 'Theirs', 'status' => 'planned', 'content_type' => 'article']);
        $link = $this->clientConnection(IntegrationProvider::GoogleSheet, self::SHEET);
        $this->answers = ['https://sheets.googleapis.com' => ['values' => [['Portal ID', 'Title'], [(string) $foreign->id, 'Taken over']]]];
        RefreshIntegration::dispatchSync($this->space->id, $link->id);
        $this->assertSame('Theirs', DB::table('content_calendar_entries')->where('id', $foreign->id)->value('title'));
        $this->assertStringContainsString('belongs to no entry', $link->refresh()->last_error);
    }

    // Figures and reviews.

    public function test_google_figures_are_saved_per_day_and_page_and_corrected_later(): void
    {
        $this->travelTo('2026-12-20 03:00:00');
        $this->connect(Provider::Google);
        $analytics = $this->clientConnection(IntegrationProvider::GoogleAnalytics, 'properties/123');
        $search = $this->clientConnection(IntegrationProvider::GoogleSearchConsole, 'sc-domain:acorn.example');
        $visits = 40;
        $this->answers = [
            'https://analyticsdata.googleapis.com/v1beta/properties/123:runReport' => function (Request $request) use (&$visits) {
                $row = fn (array $keys, int $sessions) => ['dimensionValues' => array_map(fn ($value) => compact('value'), $keys), 'metricValues' => [['value' => (string) $sessions], ['value' => '2']]];

                return ['rows' => count($request['dimensions']) === 1 ? [$row(['20261219'], $visits)] : [$row(['20261219', '/guide?a=1'], 30), $row(['20261219', '/guide'], 5), $row(['20261219', '(not set)'], 5)]];
            },
            'https://www.googleapis.com/webmasters/v3/sites/sc-domain%3Aacorn.example/searchAnalytics/query' => fn (Request $request) => ['rows' => match (count($request['dimensions'])) {
                1 => [['keys' => ['2026-12-18'], 'clicks' => 9, 'impressions' => 100, 'position' => 4.2]],
                2 => [['keys' => ['2026-12-18', 'https://acorn.example/guide'], 'clicks' => 9, 'impressions' => 100, 'position' => 4.2]],
                3 => [['keys' => ['2026-12-18', 'https://acorn.example/guide', 'lawyer'], 'clicks' => 5, 'impressions' => 60], ['keys' => ['2026-12-18', 'https://acorn.example/guide', 'law'], 'clicks' => 4, 'impressions' => 40]],
            }],
        ];
        $this->account->metrics()->create(['workspace_id' => $this->space->id, 'date' => '2026-12-19', 'source' => 'import', 'metric' => 'visits', 'value' => 7]);
        foreach ([$analytics, $search] as $connection) {
            RefreshIntegration::dispatchSync($this->space->id, $connection->id);
            $this->assertNull($connection->refresh()->last_error);
        }
        $visits = 44;
        RefreshIntegration::dispatchSync($this->space->id, $analytics->id);

        $data = $this->as('team_leader')->getJson($this->url("reporting/clients/{$this->account->id}/performance"))->assertOk()->json('data');
        $this->assertEquals(['date' => '2026-12-19', 'value' => 44], collect($data['metrics']['visits'])->last(), 'A day counts once, with the figure of Google.');
        $this->assertCount(90, $data['metrics']['visits']);
        $this->assertEquals([['date' => '2026-12-18', 'value' => 9]], $data['metrics']['clicks']);
        $this->assertEquals(['page' => '/guide', 'clicks' => 9, 'impressions' => 100, 'position' => 4.2, 'keywords' => 2, 'sessions' => 35, 'conversions' => 4], $data['pages'][0]);
        $this->assertCount(1, $data['pages']);
    }

    public function test_reviews_are_read_once(): void
    {
        $this->connect(Provider::Google);
        $link = $this->clientConnection(IntegrationProvider::GoogleBusiness, 'accounts/1/locations/2');
        $this->answers = ['https://mybusiness.googleapis.com/v4/accounts/1/locations/2/reviews' => ['reviews' => [['reviewId' => 'r1', 'starRating' => 'FOUR', 'comment' => 'Good work', 'createTime' => '2026-11-02T10:00:00Z'], ['reviewId' => 'r2', 'starRating' => 'STAR_RATING_UNSPECIFIED', 'createTime' => '2026-11-02T10:00:00Z']]]];
        RefreshIntegration::dispatchSync($this->space->id, $link->id);
        RefreshIntegration::dispatchSync($this->space->id, $link->id);
        $this->assertSame([[4, 'Good work']], $this->account->reviews()->get()->map(fn ($review) => [(int) $review->stars, $review->text])->all());
    }

    public function test_a_refused_connection_says_why_and_who_may_start_a_read(): void
    {
        $link = $this->clientConnection(IntegrationProvider::GoogleAnalytics, '123');
        $path = $this->url("clients/{$this->account->id}/integrations/$link->id/sync");
        $this->as('admin')->postJson($path)->assertUnprocessable();
        $this->connect(Provider::Google);
        $this->answers = ['https://analyticsdata.googleapis.com' => Http::response(['error' => ['status' => 'PERMISSION_DENIED', 'message' => 'internal detail']], 403)];
        foreach (['writer', 'va', 'client', 'sales'] as $role) {
            $this->assertContains($this->as($role)->postJson($path)->status(), [403, 404]);
        }
        $this->as('admin')->postJson($path)->assertAccepted();
        $this->as('admin')->getJson($this->url("clients/{$this->account->id}/integrations"))->assertOk()->assertJsonPath('data.0.status', 'error')->assertDontSee('internal detail');
        $this->assertStringContainsString('Google Analytics refused access', $link->refresh()->last_error);
    }

    // Xero.

    private function invoice(array $attributes = []): Invoice
    {
        $invoice = Invoice::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'number' => '12', 'issue_date' => '2026-12-01', 'due_date' => '2026-12-08', 'currency' => 'AUD', 'gst' => true, 'subtotal' => 100, 'gst_amount' => 10, 'total' => 110, 'rate_to_aud' => 1, 'status' => 'issued', ...$attributes]);
        $invoice->lines()->create(['workspace_id' => $this->space->id, 'description' => 'Article', 'quantity' => 1, 'unit_price' => 100, 'amount' => 100]);

        return $invoice->refresh();
    }

    public function test_an_issued_invoice_goes_to_xero_once_as_a_draft(): void
    {
        $this->connect(Provider::Xero, settings: ['tenant_id' => 'tenant-1', 'sales_account' => '200']);
        $invoice = $this->invoice();
        $this->answers = ['GET https://api.xero.com' => ['Invoices' => []], 'PUT https://api.xero.com' => ['Invoices' => [['InvoiceID' => 'x-1', 'Status' => 'DRAFT', 'Total' => 110]]]];
        foreach (['team_leader', 'writer', 'va', 'sales', 'client'] as $role) {
            $this->assertContains($this->as($role)->postJson($this->url("money/invoices/$invoice->id/xero"))->status(), [403, 404]);
        }
        Http::assertNothingSent();
        $this->as('owner')->postJson($this->url("money/invoices/$invoice->id/xero"))->assertOk()->assertJsonPath('data.xero', 'DRAFT')->assertJsonPath('data.status', 'overdue');
        $this->as('owner')->postJson($this->url("money/invoices/$invoice->id/xero"))->assertUnprocessable();
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request->hasHeader('xero-tenant-id', 'tenant-1') && $request->hasHeader('Idempotency-Key') && $request['Invoices'][0]['Status'] === 'DRAFT' && $request['Invoices'][0]['Type'] === 'ACCREC' && $request['Invoices'][0]['LineItems'][0]['AccountCode'] === '200');
        $draft = $this->invoice(['number' => '13', 'status' => 'draft']);
        $this->as('owner')->postJson($this->url("money/invoices/$draft->id/xero"))->assertUnprocessable();
    }

    public function test_an_existing_xero_invoice_is_never_overwritten_and_a_lost_answer_is_found_again(): void
    {
        $this->connect(Provider::Xero, settings: ['tenant_id' => 'tenant-1']);
        $invoice = $this->invoice();
        $this->answers = ['GET https://api.xero.com' => ['Invoices' => [['InvoiceID' => 'theirs', 'Type' => 'ACCREC', 'Status' => 'AUTHORISED', 'Reference' => 'Something else']]]];
        $this->as('owner')->postJson($this->url("money/invoices/$invoice->id/xero"))->assertUnprocessable();
        $this->assertNull($invoice->refresh()->xero_id);
        $this->answers = ['GET https://api.xero.com' => ['Invoices' => [['InvoiceID' => 'ours', 'Type' => 'ACCREC', 'Status' => 'DRAFT', 'Reference' => "Portal invoice $invoice->id"]]]];
        $this->as('owner')->postJson($this->url("money/invoices/$invoice->id/xero"))->assertOk();
        $this->assertSame('ours', $invoice->refresh()->xero_id);
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    public function test_a_payment_in_xero_marks_the_invoice_paid(): void
    {
        $this->connect(Provider::Xero, settings: ['tenant_id' => 'tenant-1']);
        $paid = $this->invoice(['xero_id' => 'x-1', 'xero_status' => 'AUTHORISED']);
        $voided = $this->invoice(['number' => '14', 'xero_id' => 'x-2', 'xero_status' => 'AUTHORISED']);
        $this->answers = ['GET https://api.xero.com' => ['Invoices' => [['InvoiceID' => 'x-1', 'Status' => 'PAID', 'FullyPaidOnDate' => '/Date(1796860800000+0000)/'], ['InvoiceID' => 'x-2', 'Status' => 'VOIDED']]]];
        ReadXeroPayments::dispatchSync($this->space->id);
        ReadXeroPayments::dispatchSync($this->space->id);
        $this->assertSame(['paid', '2026-12-10'], [$paid->refresh()->status->value, $paid->paid_at->toDateString()]);
        $this->assertSame('issued', $voided->refresh()->status->value, 'Voiding stays a decision of a person.');
        $this->assertSame(1, DB::table('user_notifications')->where('event', 'invoice.xero')->where('user_id', $this->people['admin']->id)->count());
        Http::assertSentCount(1);
    }

    public function test_only_an_approved_writer_invoice_becomes_a_bill(): void
    {
        $this->connect(Provider::Xero, settings: ['tenant_id' => 'tenant-1']);
        $bill = WriterInvoice::query()->create(['workspace_id' => $this->space->id, 'user_id' => $this->people['writer']->id, 'month' => '2026-11-01', 'calculated_amount' => 80, 'breakdown' => [], 'uploaded_amount' => 80, 'storage_disk' => 'local', 'storage_path' => 'x', 'original_name' => 'x.pdf', 'status' => 'matched']);
        $path = $this->url("money/writer-invoices/$bill->id/xero");
        $this->answers = ['GET https://api.xero.com' => ['Invoices' => []], 'PUT https://api.xero.com' => ['Invoices' => [['InvoiceID' => 'b-1', 'Status' => 'DRAFT', 'Total' => 80]]]];
        $this->as('owner')->postJson($path)->assertUnprocessable();
        $bill->update(['status' => 'approved']);
        $this->as('writer')->postJson($path)->assertForbidden();
        $this->as('owner')->postJson($path)->assertOk();
        $this->assertSame('b-1', $bill->refresh()->xero_id);
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request['Invoices'][0]['Type'] === 'ACCPAY' && $request['Invoices'][0]['Status'] === 'DRAFT');
    }

    // WhatsApp.

    private function hook(array $messages, string $number = '555', ?string $secret = 'meta-secret')
    {
        $body = json_encode(['entry' => [['changes' => [['value' => ['metadata' => ['phone_number_id' => $number], 'contacts' => [['wa_id' => '61400111222', 'profile' => ['name' => 'Kim']]], 'messages' => $messages]]]]]]);

        return $this->call('POST', '/webhooks/whatsapp', server: ['CONTENT_TYPE' => 'application/json', ...$secret ? ['HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret)] : []], content: $body);
    }

    private function connectWhatsApp(): void
    {
        $this->connect(Provider::WhatsApp, ['access_token' => 'wa-token', 'app_secret' => 'meta-secret', 'verify_token' => 'check-me'], ['phone_number_id' => '555']);
    }

    public function test_only_signed_messages_to_our_number_arrive_and_only_once(): void
    {
        Queue::fake([TriageMessage::class]);
        $text = ['from' => '61400111222', 'id' => 'wamid.1', 'type' => 'text', 'text' => ['body' => 'Can you change the title?']];
        $this->hook([$text])->assertForbidden();
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=&hub.challenge=1')->assertForbidden();
        $this->connectWhatsApp();
        $this->account->contacts()->first()->update(['phone' => '0400 111 222']);
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1')->assertForbidden();
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=check-me&hub.challenge=4711')->assertOk()->assertContent('4711');
        $this->hook([$text], secret: null)->assertForbidden();
        $this->hook([$text], secret: 'other')->assertForbidden();
        $this->hook([$text], number: '999')->assertOk();
        $this->assertSame(0, InboxMessage::query()->count());
        $this->hook([$text, ['from' => '61999888777', 'id' => 'wamid.2', 'type' => 'image', 'image' => ['id' => 'x']]])->assertOk();
        $this->hook([$text])->assertOk();
        $this->assertSame(2, InboxMessage::query()->count());
        $known = InboxMessage::query()->where('external_id', 'wamid.1')->sole();
        $this->assertSame([$this->account->id, 'Kim', '+61400111222', 'Can you change the title?'], [$known->client_id, $known->from_name, $known->from_address, $known->body]);
        $this->assertNull(InboxMessage::query()->where('external_id', 'wamid.2')->sole()->client_id);
    }

    public function test_a_whatsapp_reply_needs_the_team_leader_and_an_open_window(): void
    {
        $this->connectWhatsApp();
        $this->account->contacts()->first()->update(['phone' => '+61 400 111 222']);
        $this->hook([['from' => '61400111222', 'id' => 'wamid.1', 'type' => 'text', 'text' => ['body' => 'When is it ready?']]])->assertOk();
        $message = InboxMessage::query()->sole();
        $this->as('team_leader')->postJson($this->url("inbox/$message->id/reply"), ['body' => 'On Friday.'])->assertOk();
        $reply = OutboxMessage::query()->sole();
        $this->assertSame(['whatsapp', '+61400111222'], [$reply->channel, $reply->to]);
        // The number cannot be swapped for another one.
        $this->as('team_leader')->patchJson($this->url("outbox/$reply->id"), ['to' => 'other@else.example', 'body' => 'On Thursday.'])->assertOk()->assertJsonPath('data.to', '+61400111222');
        config(['portal.outbound_mail' => 'mail']);
        $this->answers = ['https://graph.facebook.com/' => ['messages' => [['id' => 'wamid.9']]]];
        $this->as('owner')->postJson($this->url("outbox/$reply->id/send"))->assertUnprocessable();
        $this->as('owner')->postJson($this->url("outbox/$reply->id/approve"))->assertForbidden();
        $this->as('team_leader')->postJson($this->url("outbox/$reply->id/approve"))->assertOk();
        $this->travel(25)->hours();
        $this->as('team_leader')->postJson($this->url("outbox/$reply->id/send"))->assertUnprocessable();
        Http::assertNothingSent();
        $this->travelBack();
        $this->as('team_leader')->postJson($this->url("outbox/$reply->id/send"))->assertOk()->assertJsonPath('data.delivery', 'whatsapp');
        Http::assertSent(fn (Request $request) => $request['to'] === '61400111222' && $request['text']['body'] === 'On Thursday.' && str_ends_with($request->url(), '/555/messages'));
    }

    public function test_a_number_of_two_clients_is_not_guessed(): void
    {
        Queue::fake([TriageMessage::class]);
        $this->connectWhatsApp();
        $second = $this->client($this->space, 'second-client');
        $this->account->contacts()->first()->update(['phone' => '+61400111222']);
        $second->contacts()->create(['name' => 'Kim again', 'phone' => '0061 400 111 222']);
        $this->hook([['from' => '61400111222', 'id' => 'wamid.1', 'type' => 'text', 'text' => ['body' => 'Hi']]])->assertOk();
        $this->assertNull(InboxMessage::query()->sole()->client_id);
    }

    // Lead finder.

    public function test_the_lead_finder_saves_what_websites_say_and_only_the_place_id_from_google(): void
    {
        $type = SalesType::query()->firstOrCreate(['workspace_id' => $this->space->id, 'name' => 'Local business'], ['is_active' => true]);
        $body = ['query' => 'plumbers in Parramatta', 'count' => 2, 'dry_run' => false, 'sales_type_id' => $type->id];
        $this->as('sales')->postJson($this->url('sales/finder'), $body)->assertUnprocessable();
        $this->connect(Provider::GooglePlaces, ['api_key' => 'places-key']);
        $this->lead(['company' => 'Known', 'website' => 'https://known.example', 'email' => 'a@known.example']);
        $place = fn (string $id, ?string $site, int $reviews) => ['id' => $id, 'websiteUri' => $site, 'rating' => 4.5, 'userRatingCount' => $reviews, 'displayName' => ['text' => "Name from Google $id"]];
        $this->answers = [
            'https://places.googleapis.com/v1/places:searchText' => ['places' => [$place('p1', 'https://small.example/', 3), $place('p2', 'https://www.harbour.example/?utm=g', 90), $place('p3', null, 500), $place('p4', 'https://known.example', 80), $place('p5', 'https://inside.example', 70), $place('p6', 'https://bay.example', 60), $place('p7', 'https://www.facebook.com/some', 95)]],
            'https://www.harbour.example' => Http::response('<title>Pipes fixed today | Harbour Plumbing</title><a href="mailto:hello@harbour.example">Mail</a>'),
            'https://harbour.example' => Http::response('<title>Pipes fixed today | Harbour Plumbing</title><a href="mailto:hello@harbour.example">Mail</a>'),
            'https://bay.example/contact' => Http::response('No address'),
            'https://bay.example' => Http::response('<title>Welcome</title><a href="/contact">Contact</a>'),
        ];
        $this->as('writer')->postJson($this->url('sales/finder'), $body)->assertForbidden();
        $this->as('sales')->postJson($this->url('sales/finder'), $body)->assertOk()->assertJsonPath('data.queued', true);

        $found = Lead::query()->whereNotNull('place_id')->orderBy('id')->get();
        $this->assertSame([['Harbour Plumbing', 'hello@harbour.example', 'p2'], ['bay.example', null, 'p6']], $found->map(fn ($lead) => [$lead->company, $lead->email, $lead->place_id])->all());
        $this->assertStringNotContainsString('Name from Google', $found->toJson());
        $this->assertSame(1, DB::table('user_notifications')->where('event', 'leads.found')->where('user_id', $this->people['sales']->id)->count());
        Http::assertSent(fn (Request $request) => ! str_contains($request->url(), 'places.googleapis') || ($request->hasHeader('X-Goog-Api-Key', 'places-key') && ! str_contains($request->url(), 'places-key')));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'small.example') || str_contains($request->url(), 'inside.example'));
        $this->assertSame(1, (new FindLeads(1, 1, 'x', 1, 1))->tries, 'A paid search is never repeated by itself.');
    }

    public function test_the_finder_weighs_traffic_and_prepares_proposal_pages_without_sending(): void
    {
        config(['portal.semrush.key' => 'k']);
        $type = SalesType::query()->firstOrCreate(['workspace_id' => $this->space->id, 'name' => 'Local business'], ['is_active' => true]);
        $this->connect(Provider::GooglePlaces, ['api_key' => 'places-key']);
        $site = fn (string $name) => Http::response("<title>$name</title><a href=\"mailto:hi@$name.example\">Mail</a>");
        $traffic = ['liked' => 10, 'steady' => 9000, 'visited' => 5000];
        $this->answers = [
            'https://places.googleapis.com' => ['places' => array_map(fn ($name, $reviews) => ['id' => "p-$name", 'websiteUri' => "https://$name.example", 'rating' => 4, 'userRatingCount' => $reviews], array_keys($traffic), [100, 90, 10])],
            'https://api.semrush.com' => fn (Request $request) => $request['type'] === 'domain_ranks' ? Http::response("Domain;Organic Keywords;Organic Traffic\nx;5;".$traffic[explode('.', $request['domain'])[0]]) : Http::response('ERROR 50 :: NOTHING FOUND'),
            ...collect($traffic)->mapWithKeys(fn ($visits, $name) => ["https://$name.example" => $site($name)])->all(),
        ];
        $this->as('sales')->postJson($this->url('sales/finder'), ['query' => 'plumbers', 'count' => 1, 'dry_run' => false, 'sales_type_id' => $type->id, 'proposals' => true])->assertOk();

        $lead = Lead::query()->whereNotNull('place_id')->sole();
        $this->assertSame(['p-steady', 9000], [$lead->place_id, (int) $lead->organic_traffic], 'Nearly as many reviews and far more traffic.');
        $this->assertNotNull($lead->proposal, 'The page is being prepared.');
        $this->assertFalse((bool) $lead->proposal->is_public);
        $this->assertSame(0, DB::table('outreach_sends')->count(), 'A person decides what is sent.');
    }

    // Client connections.

    #[DataProvider('references')]
    public function test_client_connections_keep_secrets_and_show_only_what_may_be_seen(string $provider, array $credentials, ?string $hidden): void
    {
        $path = $this->url("clients/{$this->account->id}/integrations");
        $id = $this->as('admin')->postJson($path, compact('provider', 'credentials'))->assertCreated()->assertJsonPath('data.reference', $credentials['reference'])->json('data.id');
        $answer = $this->as('admin')->patchJson("$path/$id", ['name' => 'Main', 'credentials' => array_diff_key($credentials, ['app_password' => 1])])->assertOk();
        if ($hidden) {
            $this->assertStringNotContainsString($hidden, $answer->getContent());
            $this->assertSame($hidden, ClientIntegration::query()->find($id)->credentials['app_password'], 'Saving without it keeps it.');
            $answer->assertJsonPath('data.saved_secrets', ['app_password']);
        }
    }

    public static function references(): array
    {
        return [
            'Analytics' => ['google_analytics', ['reference' => '123456'], null], 'Search Console' => ['google_search_console', ['reference' => 'sc-domain:acorn.example'], null],
            'Sheet' => ['google_sheet', ['reference' => self::SHEET, 'tab' => 'Plan', 'column_title' => 'Topic'], null], 'WordPress' => ['wordpress', ['reference' => 'https://acorn.example', 'username' => 'bough', 'app_password' => 'hidden-value-1'], 'hidden-value-1'],
        ];
    }

    public function test_the_overview_of_services_says_what_is_connected(): void
    {
        $status = fn () => collect($this->as('owner')->getJson('/admin/api/operations/services')->assertOk()->json('data'))->pluck('status', 'name');
        $this->assertSame(['not_connected', 'not_connected'], [$status()['Xero'], $status()['Gmail']]);
        $this->connect(Provider::Xero);
        $this->connect(Provider::Google, settings: ['scope' => 'https://www.googleapis.com/auth/gmail.readonly']);
        $this->assertSame(['connected', 'connected', 'not_connected'], [$status()['Xero'], $status()['Gmail'], $status()['Google Sheets']]);
    }
}
