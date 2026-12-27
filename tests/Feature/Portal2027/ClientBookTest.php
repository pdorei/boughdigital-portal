<?php

namespace Tests\Feature\Portal2027;

use App\Enums\ClientStatus;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\OutboxMessage;
use App\Models\SalesType;
use App\Models\TrainingModule;
use App\Models\UserNotification;
use App\Services\Sales\ProposalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/** The client list figures and the actions started from a client record. */
class ClientBookTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase, UpworkFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    private function terms(array $terms = []): void
    {
        $this->account->commercial()->create(['workspace_id' => $this->space->id, 'billing_model' => 'retainer', 'currency' => 'AUD', 'retainer_fee' => 2000, 'margin_percent' => 35, ...$terms]);
    }

    public function test_figures_hide_money_from_team_leaders_and_other_workspaces(): void
    {
        $this->terms();
        $this->piece(['stage' => 'approved', 'client_approved_at' => now(), 'word_count' => 700]);
        Invoice::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'number' => '1', 'issue_date' => now()->toDateString(), 'due_date' => now()->toDateString(), 'currency' => 'USD', 'gst' => false, 'subtotal' => 100, 'gst_amount' => 0, 'total' => 100, 'rate_to_aud' => 1.5, 'status' => 'issued']);

        $id = $this->account->id;
        $admin = $this->as('admin')->getJson($this->url('client-figures'))->assertOk()->assertJsonPath('data.summary.retainers', 2000)->assertJsonPath("data.clients.$id.billed", 150)->assertJsonPath("data.clients.$id.words", 700);
        $this->assertArrayNotHasKey($this->foreign->id, $admin->json('data.clients'));

        $leader = $this->as('team_leader')->getJson($this->url('client-figures'))->assertOk()->assertJsonPath("data.clients.$id.pieces", 1);
        // How a client pays is a column of the list; what they pay is not shown.
        $leader->assertJsonPath("data.clients.$id.billing", 'Retainer');
        $this->assertStringNotContainsString('2000', $leader->content());
        foreach (['billed', 'retainers', 'per_piece'] as $hidden) {
            $this->assertStringNotContainsString("\"$hidden\"", $leader->content());
        }
        $this->as('sales')->getJson($this->url('client-figures'))->assertForbidden();
        $this->as('client')->getJson($this->url('client-figures'))->assertForbidden();
    }

    public function test_the_list_filters_new_clients_and_billing(): void
    {
        $this->terms();
        $this->client($this->space, 'older-client', ['start_date' => now()->subYear()->toDateString()]);
        $this->account->update(['start_date' => now()->subDays(10)->toDateString()]);
        $this->as('admin')->getJson($this->url('clients?status=new'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->account->id);
        $this->getJson($this->url('clients?billing=retainer'))->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($this->url('clients?billing=pay_per_piece'))->assertOk()->assertJsonCount(0, 'data');
        $this->as('team_leader')->getJson($this->url('clients?billing=retainer'))->assertForbidden();
    }

    public function test_an_archived_client_keeps_its_name_as_a_source_in_a_workspace_with_its_own_list(): void
    {
        SalesType::query()->create(['workspace_id' => $this->space->id, 'name' => 'Trades']);
        $this->account->update(['status' => ClientStatus::Archived]);
        $this->as('admin')->postJson($this->url("clients/{$this->account->id}/profile/proposal"))->assertOk();
        $this->assertSame('Archived client', Lead::query()->sole()->salesType->name);
        $this->assertSame(['Archived client', 'Trades'], SalesType::query()->whereBelongsTo($this->space)->orderBy('name')->pluck('name')->all());
    }

    public function test_an_archived_client_is_followed_up_only_through_the_outbox(): void
    {
        $url = $this->url("clients/{$this->account->id}/profile/");
        $this->as('admin')->postJson($url.'follow-up')->assertUnprocessable();
        $this->account->update(['status' => ClientStatus::Archived]);
        $this->postJson($url.'follow-up')->assertOk();
        $this->postJson($url.'follow-up')->assertUnprocessable();
        $this->assertSame(['waiting', 'kim@acorn.example'], [OutboxMessage::query()->sole()->status->value, OutboxMessage::query()->sole()->to]);
        $this->as('writer')->postJson($url.'follow-up')->assertForbidden();

        $this->as('admin')->postJson($url.'proposal')->assertOk();
        $this->postJson($url.'proposal')->assertOk();
        $lead = Lead::query()->sole();
        $this->assertSame([$this->account->id, 'Archived client'], [$lead->client_id, $lead->salesType->name]);
        // Tied to the client, so outreach cannot go around the outbox.
        $this->postJson($this->url("sales/leads/{$lead->id}/sends"), ['subject' => 'Hi', 'body' => 'Hello'])->assertUnprocessable();
        $this->as('team_leader')->postJson($url.'proposal')->assertForbidden();
        $this->as('admin')->postJson($this->url("clients/{$this->foreign->id}/profile/proposal"))->assertNotFound();
    }

    public function test_requested_access_is_chased_through_the_outbox(): void
    {
        $row = $this->account->accessDetails()->create(['workspace_id' => $this->space->id, 'service' => 'WordPress', 'status' => 'granted', 'secret' => 'hunter2']);
        $url = $this->url("clients/{$this->account->id}/profile/access/{$row->id}/chase");
        $this->as('team_leader')->postJson($url)->assertUnprocessable();
        $row->update(['status' => 'requested']);
        $this->postJson($url)->assertOk();
        $this->assertStringNotContainsString('hunter2', OutboxMessage::query()->sole()->body);
        $this->as('va')->postJson($url)->assertForbidden();
    }

    public function test_next_month_drafts_are_created_once_and_can_be_printed(): void
    {
        $this->terms(['retainer_fee' => 1999.99]);
        $this->as('admin')->postJson($this->url('money/invoice-drafts'))->assertOk()->assertJsonPath('data.created', 1);
        $this->postJson($this->url('money/invoice-drafts'))->assertOk()->assertJsonPath('data.created', 0);
        $invoice = Invoice::query()->sole();
        $this->assertSame(['draft', '2199.99', 1], [$invoice->status->value, $invoice->total, $invoice->issue_date->day]);

        $this->account->update(['name' => '<script>x</script>']);
        $this->get($this->url("money/invoices/{$invoice->id}/document"))->assertOk()->assertSee('Draft invoice')->assertSee('2,199.99')->assertDontSee('<script>', false);
        $this->as('team_leader')->get($this->url("money/invoices/{$invoice->id}/document"))->assertForbidden();
        $this->postJson($this->url('money/invoice-drafts'))->assertForbidden();
    }

    public function test_opening_a_proposal_tells_its_owner_once(): void
    {
        $lead = $this->lead(['status' => 'sent', 'owner_id' => $this->people['sales']->id]);
        $proposal = $lead->proposal()->create(['workspace_id' => $this->space->id, 'slug' => 'harbour-1', 'stage' => 'ready', 'content' => ['headline' => 'Hi'], 'is_public' => true]);
        $visit = Request::create('/p/harbour-1', server: ['HTTP_USER_AGENT' => 'Mozilla/5.0']);
        app(ProposalService::class)->recordView($proposal, $visit);
        app(ProposalService::class)->recordView($proposal->refresh(), $visit);
        $this->assertSame(2, $proposal->refresh()->views);
        $this->assertSame($this->people['sales']->id, UserNotification::query()->where('event', 'proposal.opened')->sole()->user_id);
    }

    public function test_the_home_page_lists_only_what_waits_for_that_person(): void
    {
        $this->piece(['stage' => 'tl_edit']);
        $this->piece(['stage' => 'approved', 'client_approved_at' => now()]);
        $this->as('admin')->postJson($this->url('outbox'), ['client_id' => $this->account->id, 'to' => 'kim@acorn.example', 'subject' => 'Hi', 'body' => 'Hello'])->assertSuccessful();
        $waiting = fn (string $role) => collect($this->as($role)->getJson($this->url('dashboard'))->assertOk()->json('data.waiting'))->pluck('count', 'label')->all();
        $this->assertSame(['Client emails to approve' => 1, 'Pieces to edit and score' => 1, 'Approved pieces to upload' => 1], $waiting('team_leader'));
        $this->assertSame(['Approved pieces to upload' => 1], $waiting('va'));
        $this->assertSame([], $waiting('writer'));
        $this->assertArrayNotHasKey('Client emails to approve', $waiting('admin'));
    }

    public function test_each_limited_action_has_its_own_counter(): void
    {
        $this->as('admin');
        foreach (range(1, 6) as $i) {
            $this->postJson($this->url('sales/finder'), ['query' => 'Dentists', 'count' => 20, 'dry_run' => true])->assertSuccessful();
        }
        $this->postJson($this->url('people/training-draft'), ['topic' => 'Meta titles'])->assertUnprocessable()->assertJsonValidationErrors('topic');
    }

    public function test_new_document_types_wait_for_an_admin(): void
    {
        $url = $this->url("clients/{$this->account->id}/profile/checklist");
        $types = $this->as('team_leader')->postJson($url, ['name' => 'Case study permission'])->assertOk()->json('data');
        $type = collect($types)->firstWhere('name', 'Case study permission');
        $this->assertFalse($type['verified']);
        $this->postJson($url, ['name' => 'Case study permission'])->assertUnprocessable();
        $this->postJson("$url/{$type['id']}/verify")->assertForbidden();
        $this->as('admin')->postJson("$url/{$type['id']}/verify")->assertOk();
        $this->assertTrue(collect($this->getJson($url)->json('data'))->firstWhere('id', $type['id'])['verified']);
    }

    public function test_claude_drafts_stay_drafts(): void
    {
        $this->as('admin')->postJson($this->url('people/training-draft'), ['topic' => 'Meta titles'])->assertUnprocessable();
        $this->connectClaude();
        $question = fn (int $correct) => ['question' => 'How long?', 'answers' => ['60', '600'], 'correct' => $correct];
        $this->fakeClaude(json_encode(['title' => 'Meta titles', 'body' => 'Keep them short.', 'quiz' => [$question(0), $question(9)]]), 'A first draft.');
        $this->postJson($this->url('people/training-draft'), ['topic' => 'Meta titles'])->assertOk()->assertJsonPath('data.is_published', false)->assertJsonCount(1, 'data.quiz');
        $this->assertNull(TrainingModule::query()->sole()->verified_at);
        $this->as('writer')->postJson($this->url('people/training-draft'), ['topic' => 'x'])->assertForbidden();

        $piece = $this->piece();
        // Text somebody wrote is never replaced without their word.
        $this->postJson($this->url("delivery/articles/{$piece->id}/generate/draft"))->assertUnprocessable();
        $this->assertSame('<p>one two three four five</p>', $piece->refresh()->content_body);
    }
}
