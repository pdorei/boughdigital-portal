<?php

namespace Tests\Feature\Portal2027;

use App\Jobs\Messaging\TriageMessage;
use App\Models\AskMessage;
use App\Models\DocumentType;
use App\Models\InboxMessage;
use App\Models\Invoice;
use App\Models\OutboxMessage;
use App\Services\Messaging\OutboxService;
use App\Services\Portal\ClientPortalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/** The client record, its prices and documents, and what the client reads in the portal. */
class ClientsCompletionTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase, UpworkFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        Queue::fake([TriageMessage::class]);
    }

    private function profile(string $path = ''): string
    {
        return $this->url("clients/{$this->account->id}/profile$path");
    }

    /** @param array<string, mixed>|null $answer */
    private function claude(?array $answer, ?string &$asked = null): void
    {
        $this->connectClaude();
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($answer, &$asked) {
            $asked = $request->body();

            return Http::response($this->claudeResponse(json_encode($answer)));
        });
    }

    public function test_access_details_have_notes_for_those_who_see_them(): void
    {
        $this->as('admin')->postJson($this->profile('/access'), ['service' => 'WordPress', 'status' => 'granted', 'notes' => 'Ask Kim for the code'])->assertOk()->assertJsonPath('data.access.0.notes', 'Ask Kim for the code');
        $id = $this->account->accessDetails()->sole()->id;
        $this->patchJson($this->profile("/access/$id"), ['service' => 'WordPress', 'status' => 'granted', 'notes' => null])->assertOk()->assertJsonPath('data.access.0.notes', null);
        $this->account->accessDetails()->sole()->update(['notes' => 'Ask Kim for the code']);
        $this->as('writer')->getJson($this->profile())->assertOk()->assertDontSee('Ask Kim');
        $this->postJson($this->profile('/access'), ['service' => 'GA4', 'status' => 'granted', 'notes' => 'x'])->assertForbidden();
    }

    public function test_a_client_added_without_a_start_date_counts_as_new(): void
    {
        $this->as('admin')->postJson($this->url('clients'), ['name' => 'Fresh'])->assertCreated()->assertJsonPath('data.is_new', true)->assertJsonPath('data.start_date', now('Australia/Sydney')->toDateString());
        $this->postJson($this->url('clients'), ['name' => 'Older', 'start_date' => null])->assertCreated()->assertJsonPath('data.is_new', false);
    }

    public function test_a_type_of_content_has_its_own_price_offer_and_invoice_line(): void
    {
        $put = fn (string $type, array $price) => $this->putJson($this->profile("/type-prices/$type"), $price);
        $this->as('admin');
        $put('blog', ['piece_price' => 100])->assertUnprocessable();
        $this->account->commercial()->create(['workspace_id' => $this->space->id, 'billing_model' => 'pay_per_piece', 'currency' => 'AUD', 'word_price' => 0.50, 'margin_percent' => 40]);
        $type = 'article';
        $put('made_up', ['piece_price' => 100])->assertUnprocessable();
        $put($type, [])->assertUnprocessable();
        $put($type, ['piece_price' => 0])->assertUnprocessable();
        $put($type, ['piece_price' => 300])->assertOk()->assertJsonPath('data.type_prices.0.piece_price', 300)->assertJsonPath('data.offer.types.0.per_piece', 180);

        $leader = $this->as('team_leader')->getJson($this->profile())->assertOk()->assertJsonPath('data.offer.types.0.per_piece', 180)->assertJsonPath('data.type_prices', null);
        $this->assertStringNotContainsString('300', $leader->content());
        $put($type, ['piece_price' => 1])->assertForbidden();
        $this->as('writer')->getJson($this->profile())->assertOk()->assertJsonPath('data.type_prices', null)->assertJsonPath('data.offer', null);
        $this->as('admin')->putJson($this->url("clients/{$this->foreign->id}/profile/type-prices/$type"), ['piece_price' => 1])->assertNotFound();

        $done = ['stage' => 'approved', 'client_approved_at' => now(), 'word_count' => 1000];
        $this->piece([...$done, 'title' => 'With its own price']);
        $this->piece([...$done, 'title' => 'With the general price', 'content_type' => 'landing_page']);
        $this->postJson($this->url('money/invoice-drafts'))->assertOk()->assertJsonPath('data.created', 1);
        $lines = Invoice::query()->sole()->lines()->pluck('amount', 'description')->map(fn ($amount) => (float) $amount)->all();
        $this->assertEquals(['With its own price' => 300.0, 'With the general price (1,000 words)' => 500.0], $lines);
        $this->deleteJson($this->profile("/type-prices/$type"))->assertOk()->assertJsonPath('data.type_prices', []);
    }

    public function test_the_satisfaction_breakdown_is_on_the_client_record(): void
    {
        $this->account->surveys()->create(['workspace_id' => $this->space->id, 'nps' => 8, 'completed_at' => now()]);
        $this->as('team_leader')->getJson($this->profile('/satisfaction'))->assertOk()->assertJsonPath('data.score', 80)->assertJsonCount(4, 'data.inputs')->assertJsonPath('data.inputs.0.value', 80);
        foreach (['writer', 'va', 'sales', 'client'] as $role) {
            $this->assertContains($this->as($role)->getJson($this->profile('/satisfaction'))->status(), [403, 404], $role);
        }
        $this->as('admin')->getJson($this->url("clients/{$this->foreign->id}/profile/satisfaction"))->assertNotFound();
    }

    public function test_a_document_type_can_have_its_own_instructions(): void
    {
        $this->as('admin')->postJson($this->profile('/checklist'), ['name' => 'Service list'])->assertOk();
        $type = DocumentType::query()->where('name', 'Service list')->sole();
        $url = $this->profile("/checklist/$type->id");
        $this->putJson($url, ['prompt' => 'documents.own'])->assertUnprocessable()->assertJsonValidationErrors('instructions');
        $this->as('team_leader')->putJson($url, ['prompt' => 'documents.own', 'instructions' => 'x'])->assertForbidden();
        $this->as('admin')->putJson($url, ['prompt' => 'documents.own', 'instructions' => 'List every service with one line.'])->assertOk();
        $row = fn (string $role) => collect($this->as($role)->getJson($this->profile('/checklist'))->assertOk()->json('data'))->firstWhere('id', $type->id);
        $this->assertSame(['documents.own', 'List every service with one line.'], [$row('admin')['prompt'], $row('admin')['instructions']]);
        $this->assertArrayNotHasKey('instructions', $row('team_leader'));

        $asked = '';
        $this->connectClaude();
        Http::fake(function (Request $request) use (&$asked) {
            $asked .= $request->body();

            return Http::response($this->claudeResponse('## Services'));
        });
        $this->postJson("$url/draft")->assertOk()->assertJsonPath('data.text', '## Services');
        $this->assertStringContainsString('List every service with one line.', $asked);
    }

    public function test_a_client_reads_requests_from_every_channel_and_their_answers(): void
    {
        $make = fn (string $body, array $more) => InboxMessage::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'channel' => 'email', 'from_name' => 'Kim', 'body' => $body, 'received_at' => now(), 'needs_review' => false, ...$more]);
        $asked = $make('Please add two pages', ['category' => 'new_request', 'routing_note' => 'ROUTING', 'status' => 'replied']);
        $make('WHATSAPP-QUESTION', ['channel' => 'whatsapp', 'category' => 'question']);
        $make('BILLING-TEXT', ['category' => 'billing']);
        $make('COMPLAINT-TEXT', ['category' => 'complaint']);
        $make('UNSORTED-TEXT', ['category' => 'new_request', 'needs_review' => true]);
        $make('SIBLING-TEXT', ['category' => 'new_request', 'client_id' => $this->client($this->space, 'birch')->id]);
        $outbox = app(OutboxService::class);
        $reply = $outbox->draft($this->account, $this->people['team_leader'], ['to' => 'kim@acorn.example', 'subject' => 'Re', 'body' => 'DRAFT-ANSWER', 'source' => 'reply', 'inbox_message_id' => $asked->id]);
        $this->as('client')->getJson($this->url('portal/requests'))->assertOk()->assertDontSee('DRAFT-ANSWER');

        // Only an answer that really left. Test mode is in SimulatedClientMessagesTest.
        config(['portal.outbound_mail' => 'mail', 'mail.default' => 'array']);
        $this->as('team_leader')->postJson($this->url("outbox/$reply->id/approve"), ['send' => true, 'content_hash' => $outbox->hash($reply->refresh())])->assertOk();
        $rows = $this->as('client')->getJson($this->url('portal/requests'))->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.1.answer.body', 'DRAFT-ANSWER')->assertJsonPath('data.1.channel', 'Email')->assertJsonPath('data.1.status', 'Answered')->assertJsonPath('data.0.answer', null);
        foreach (['BILLING', 'COMPLAINT', 'UNSORTED', 'SIBLING', 'ROUTING', 'QA '] as $hidden) {
            $rows->assertDontSee($hidden);
        }
        $this->getJson('/elsewhere/api/portal/requests')->assertForbidden();
    }

    public function test_ask_bough_links_to_the_records_it_used(): void
    {
        $live = $this->piece(['title' => 'Best article', 'stage' => 'published', 'published_at' => now()->subDays(20), 'published_url' => 'https://acorn.example/best/']);
        $sibling = $this->piece(['client_id' => $this->client($this->space, 'birch')->id, 'title' => 'SIBLING-PIECE']);
        DB::table('page_metrics')->insert(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'date' => now()->subDays(3)->toDateString(), 'page' => '/best', 'clicks' => 42, 'impressions' => 900, 'created_at' => now(), 'updated_at' => now()]);
        $records = app(ClientPortalService::class)->records($this->account);
        $this->assertSame(["piece-$live->id", 42], [$records['pieces'][0]['ref'], $records['pieces'][0]['traffic']['clicks']]);
        $this->assertSame(['Published' => 1], $records['totals']);

        // Without Claude the plain answer still names the best piece and links to it.
        $ask = fn () => $this->as('client')->postJson($this->url('portal/ask'), ['question' => 'Which article does best?'])->assertOk();
        $plain = $ask();
        $this->assertStringContainsString('Best article (42)', $plain->json('data.answer'));
        $this->assertContains("content-plan?piece=$live->id", array_column($plain->json('data.sources'), 'path'));

        $body = null;
        $this->claude(['answer' => 'Best article, with 42 clicks.', 'refs' => ["piece-$live->id", "piece-$sibling->id", 'piece-999999', '../admin']], $body);
        $ask()->assertJsonPath('data.answer', 'Best article, with 42 clicks.')->assertJsonPath('data.sources', [['label' => 'Best article', 'path' => "content-plan?piece=$live->id"]]);
        $this->assertStringNotContainsString('SIBLING', $body);
        $this->assertSame(['records', 'ai'], AskMessage::query()->orderBy('id')->pluck('answered_by')->all());
    }

    public function test_the_newest_pieces_are_kept_when_there_are_many(): void
    {
        $row = $this->piece(['title' => 'Old', 'due_date' => now()->subYears(3)])->getAttributes();
        unset($row['id']);
        DB::table('articles')->insert(array_map(fn ($day) => [...$row, 'title' => "Piece $day", 'due_date' => now()->subDays($day)->toDateString()], range(0, 204)));
        $records = app(ClientPortalService::class)->records($this->account);
        $this->assertCount(200, $records['pieces']);
        $this->assertSame('Piece 0', $records['pieces'][0]['title']);
        $this->assertSame(206, array_sum($records['totals']));
    }

    public function test_client_emails_link_to_their_page_and_open_the_right_client(): void
    {
        $this->as('team_leader')->postJson($this->url("reporting/clients/{$this->account->id}/survey"))->assertOk();
        $this->assertStringContainsString("/bough/survey?client={$this->account->id}", OutboxMessage::query()->where('source', 'survey')->sole()->body);

        $second = $this->client($this->space, 'aaa-first');
        $this->grantClientAccess($this->people['client'], $second);
        $this->as('client')->get("/bough/survey?client={$this->account->id}")->assertOk()->assertViewHas('boughPayload', fn (array $payload) => $payload['portalClient']['id'] === $this->account->id);
        $hidden = $this->client($this->space, 'hidden-client');
        $this->get("/bough/survey?client=$hidden->id")->assertOk()->assertViewHas('boughPayload', fn (array $payload) => $payload['portalClient']['id'] === $second->id);
    }
}
