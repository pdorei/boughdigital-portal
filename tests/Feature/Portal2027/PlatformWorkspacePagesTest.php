<?php

namespace Tests\Feature\Portal2027;

use App\Models\ActivityLog;
use App\Models\InboxMessage;
use App\Models\OutboxApproval;
use App\Models\OutboxMessage;
use App\Services\Messaging\OutboxService;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Inbox, Action plans and Accounting opened from the platform menu: pages of a workspace, never a second set of rules. */
class PlatformWorkspacePagesTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    private const PAGES = ['inbox', 'action-plans', 'accounting'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        Http::preventStrayRequests();
        Mail::fake();
    }

    private function message(array $attributes = []): InboxMessage
    {
        return InboxMessage::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'channel' => 'email', 'from_name' => 'Kim', 'from_address' => 'kim@acorn.example', 'body' => 'When is the next article due?', 'status' => 'open', 'received_at' => now(), ...$attributes])->refresh();
    }

    private function invoice(string $slug, int $client, array $data = []): int
    {
        return $this->postJson("/$slug/api/money/invoices", ['client_id' => $client, 'issue_date' => '2026-03-02', 'currency' => 'AUD', 'gst' => true, 'lines' => [['description' => 'Articles', 'quantity' => 3, 'unit_price' => 33.33]], ...$data])->assertSuccessful()->json('data.id');
    }

    public function test_only_super_admins_open_the_pages_and_only_active_workspaces_are_offered(): void
    {
        $this->workspace('closed')->update(['is_active' => false]);
        foreach (self::PAGES as $page) {
            $payload = $this->as('owner')->get("/admin/$page")->assertOk()->viewData('boughPayload');
            $this->assertSame([$page, 'admin'], [$payload['page'], $payload['section']]);
            $this->assertEqualsCanonicalizing(['bough', 'elsewhere'], array_column($payload['pageData']['workspaces'], 'slug'));
            foreach (['admin', 'sales', 'team_leader', 'writer', 'va', 'client'] as $role) {
                $this->as($role)->get("/admin/$page")->assertForbidden();
            }
        }
        foreach (['inbox', 'outbox', 'delivery/plan', 'money/invoices', 'money/writer-invoices', 'nav-badges'] as $list) {
            $this->as('owner')->getJson("/closed/api/$list")->assertNotFound();
        }
        // Admins keep their own pages.
        foreach (self::PAGES as $page) {
            $this->as('admin')->get("/bough/$page")->assertOk();
        }
        auth()->logout();
        $this->get('/admin/inbox')->assertRedirect('/login');
    }

    public function test_a_deactivated_super_admin_is_signed_out(): void
    {
        $this->people['owner']->update(['is_active' => false]);
        foreach (self::PAGES as $page) {
            $this->as('owner')->get("/admin/$page")->assertRedirect();
        }
    }

    public function test_messages_are_read_reassigned_and_answered_in_their_own_workspace_only(): void
    {
        $message = $this->message();
        $foreign = $this->message(['workspace_id' => $this->other->id, 'client_id' => $this->foreign->id, 'from_name' => 'Lee', 'from_address' => 'lee@foreign.example']);
        $this->as('owner')->getJson('/bough/api/inbox')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $message->id);
        $this->getJson('/elsewhere/api/inbox')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $foreign->id);
        $this->getJson("/bough/api/inbox/$message->id")->assertOk()->assertJsonPath('data.client.slug', 'acorn-legal');
        $owner = $this->people['owner']->id;
        foreach (['' => null, '/reassign' => ['assigned_to' => $owner], '/reply' => ['body' => 'Hello'], '/close' => []] as $path => $data) {
            $data === null ? $this->getJson("/elsewhere/api/inbox/$message->id")->assertNotFound() : $this->postJson("/elsewhere/api/inbox/$message->id$path", $data)->assertNotFound();
        }

        $this->assertNull($this->getJson('/bough/api/nav-badges')->assertOk()->json('data.inbox'));
        $this->postJson("/bough/api/inbox/$message->id/reassign", ['assigned_to' => $owner])->assertOk()->assertJsonPath('data.assignee.id', $owner);
        $this->assertSame([1, null], [$this->getJson('/bough/api/nav-badges')->json('data.inbox'), $this->getJson('/elsewhere/api/nav-badges')->json('data.inbox')]);

        $this->postJson("/bough/api/inbox/$message->id/reply", ['body' => 'It is due on Friday.'])->assertOk();
        $this->assertSame(['waiting', $this->account->id], DatabaseContext::forWorkspace($this->space, fn () => [OutboxMessage::query()->sole()->status->value, OutboxMessage::query()->sole()->client_id]));
        Mail::assertNothingSent();
    }

    public function test_a_super_admin_never_approves_a_client_email_and_reads_who_can(): void
    {
        $email = app(OutboxService::class)->draft($this->account, $this->people['admin'], ['to' => 'kim@acorn.example', 'subject' => 'Update', 'body' => 'Hello Kim', 'source' => 'manual'])->refresh();
        $row = $this->as('owner')->getJson('/bough/api/outbox')->assertOk()->json('data.0');
        $this->assertSame([false, false, false, 'QA Team Leader'], [$row['can']['approve'], $row['can']['approve_send'], $row['can']['send'], $row['team_leader']]);
        $this->postJson("/bough/api/outbox/$email->id/approve", ['content_hash' => $row['content_hash']])->assertForbidden();
        $this->postJson("/bough/api/outbox/$email->id/approve", ['content_hash' => $row['content_hash'], 'send' => true])->assertForbidden();
        $this->postJson("/bough/api/outbox/$email->id/send")->assertUnprocessable();
        $this->account->update(['team_leader_id' => null]);
        $row = $this->getJson('/bough/api/outbox')->assertOk()->json('data.0');
        $this->assertSame([false, null], [$row['can']['approve'], $row['team_leader']]);
        $this->assertNotEmpty($row['team_leader_problem']);
        $this->assertSame(0, OutboxApproval::query()->count());
        Mail::assertNothingSent();
    }

    public function test_accounting_figures_are_the_ones_of_the_workspace_and_stay_apart(): void
    {
        $this->travelTo('2026-03-20 03:00:00');
        $this->permit('admin', 'money.payments.approve');
        $this->as('owner')->postJson('/admin/api/operations/rates', ['currency' => 'USD', 'date' => '2026-03-04', 'rate' => 1.5])->assertOk();
        $aud = $this->invoice('bough', $this->account->id);
        $usd = $this->invoice('bough', $this->account->id, ['currency' => 'USD', 'gst' => false, 'lines' => [['description' => 'x', 'quantity' => 1, 'unit_price' => 100]]]);
        $foreign = $this->invoice('elsewhere', $this->foreign->id);
        $this->postJson("/bough/api/money/invoices/$usd/issue")->assertOk()->assertJsonPath('data.total_aud', 150);

        foreach (['invoices', 'revenue?year=2026', 'costs', 'writer-invoices?month=2026-03'] as $list) {
            $seen = $this->as('owner')->getJson("/bough/api/money/$list")->assertOk()->json();
            $this->assertSame($this->as('admin')->getJson("/bough/api/money/$list")->assertOk()->json(), $seen, $list);
        }
        $this->as('owner')->getJson('/elsewhere/api/money/invoices')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $foreign);
        foreach (['issue', 'void', 'remind', 'paid', 'xero'] as $action) {
            $this->postJson("/elsewhere/api/money/invoices/$aud/$action", ['paid_at' => '2026-03-05'])->assertNotFound();
        }
        $this->assertSame(1, ActivityLog::query()->where('workspace_id', $this->space->id)->where('user_id', $this->people['owner']->id)->where('action', 'invoice.issued')->count());
    }

    public function test_writer_payments_keep_their_rules(): void
    {
        Storage::fake('local');
        $this->travelTo('2026-03-20 03:00:00');
        $this->piece(['stage' => 'published', 'word_count' => 1000, 'word_target' => 1000, 'client_approved_at' => now()->subDay()]);
        $id = $this->as('writer')->post('/bough/api/money/own-pay?month=2026-03', ['amount' => 150, 'file' => UploadedFile::fake()->create('i.pdf', 5, 'application/pdf')], ['Accept' => 'application/json'])->assertSuccessful()->json('data.invoice.id');
        $this->as('owner')->postJson("/elsewhere/api/money/writer-invoices/$id/approve", ['note' => 'ok'])->assertNotFound();
        // A difference still needs a reason.
        $this->postJson("/bough/api/money/writer-invoices/$id/approve")->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson("/bough/api/money/writer-invoices/$id/approve", ['note' => 'Agreed by phone'])->assertOk();
        $this->assertTrue(ActivityLog::query()->where('workspace_id', $this->space->id)->where('user_id', $this->people['owner']->id)->where('action', 'writer_invoice.payment_approved')->exists());
    }

    public function test_action_plans_list_only_the_work_of_their_workspace(): void
    {
        $this->piece(['due_date' => now()->addDay()]);
        $rows = $this->as('owner')->getJson('/bough/api/delivery/plan?tab=all')->assertOk()->json('data.rows');
        $this->assertContains('How to choose a lawyer', array_column($rows, 'title'));
        $this->assertNotContains('How to choose a lawyer', array_column($this->getJson('/elsewhere/api/delivery/plan?tab=all')->assertOk()->json('data.rows'), 'title'));
    }
}
