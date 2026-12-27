<?php

namespace Tests\Feature\Portal2027;

use App\Jobs\Reporting\CheckKeywordPositions;
use App\Models\ClientMetric;
use App\Models\ContentCalendarEntry;
use App\Models\InboxMessage;
use App\Models\KeywordPosition;
use App\Services\Reporting\SatisfactionService;
use App\Services\Semrush\SemrushClient;
use App\Services\Semrush\SemrushException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

class KeywordPlanningTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    private const CSV = "Keyword,Position,Volume,KD,CPC,Intent,Cluster,Gap type,rival.example,other.example\n"
        ."will lawyer,,900,30,4.50,Commercial,Wills,,3,8\n"
        ."probate cost,,500,20,2,Informational,Probate,,7,\n"
        ."family lawyer,12,1200,50,9.10,Commercial,Family,,2,4\n"
        ."acorn guide,2,50,5,,Informational,,,,\n"
        ."estate planning,,300,10,1,Informational,Wills,Missing,,\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->travelTo('2027-03-10 02:00:00');
    }

    private function importKeywords(): void
    {
        $this->as('team_leader')->post($this->url("reporting/clients/{$this->account->id}/import"), ['file' => UploadedFile::fake()->createWithContent('k.csv', self::CSV), 'date' => '2027-03-09'], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.saved', 5);
    }

    public function test_gaps_are_worked_out_from_the_positions_of_competitors(): void
    {
        $this->importKeywords();
        $data = $this->as('team_leader')->getJson($this->url("reporting/clients/{$this->account->id}/performance"))->assertOk()->json('data');
        $rows = collect($data['gap']['rows'])->pluck('gap', 'keyword');
        // A file can name the type itself, but positions decide when there are any.
        $this->assertSame(['family lawyer' => 'shared', 'will lawyer' => 'missing', 'probate cost' => 'untapped', 'acorn guide' => 'unique'], $rows->all());
        $this->assertSame(['other.example', 'rival.example'], $data['gap']['competitors']);
        $this->assertSame([['label' => 'Wills', 'count' => 1, 'volume' => 900], ['label' => 'Probate', 'count' => 1, 'volume' => 500]], $data['gap']['clusters']);
        $this->assertEquals(4.5, collect($data['keywords'])->firstWhere('keyword', 'will lawyer')['cpc']);
        $this->as('client')->getJson($this->url('portal/overview'))->assertOk()->assertJsonPath('data.performance.gap.totals.1.count', 1);
        $this->as('sales')->getJson($this->url("reporting/clients/{$this->account->id}/performance"))->assertNoAccess();
    }

    public function test_the_calendar_is_planned_from_keywords_and_sized_to_the_words_a_month(): void
    {
        $this->importKeywords();
        $this->account->update(['monthly_word_allowance' => 3000]);
        $kept = $this->account->calendarEntries()->create(['workspace_id' => $this->space->id, 'title' => 'By hand', 'target_keyword' => 'by hand', 'status' => 'planned', 'content_type' => 'article', 'due_date' => '2027-04-15']);
        $url = $this->url("delivery/clients/{$this->account->id}/calendar");

        $preview = $this->as('team_leader')->postJson($url, ['apply' => false])->assertOk()->assertJsonPath('data.kept', 1)->json('data.entries');
        $this->assertSame(['will lawyer', 'probate cost'], array_column($preview, 'keyword'));
        $this->assertSame(1, ContentCalendarEntry::query()->count(), 'A preview saves nothing.');

        $this->as('team_leader')->postJson($url, ['apply' => true])->assertOk();
        $this->assertSame(3, ContentCalendarEntry::query()->count());
        // Without a publish date an entry is found by, and ordered on, its due date.
        $this->assertSame(3, $this->getJson($this->url("clients/{$this->account->id}/content-calendar").'?from=2027-04-01&to=2027-04-30')->assertOk()->json('meta.total'));
        $this->assertSame(0, $this->getJson($this->url("clients/{$this->account->id}/content-calendar").'?from=2027-05-01')->assertOk()->json('meta.total'));
        $touched = ContentCalendarEntry::query()->where('target_keyword', 'will lawyer')->sole();
        $this->assertSame('2027-04', $touched->due_date->format('Y-m'));
        $this->assertTrue($touched->due_date->isWeekday());
        $this->assertSame($this->people['team_leader']->id, $touched->created_by);

        // Someone changes one proposal, so only the other may be replaced.
        $this->travel(1)->hours();
        $this->as('team_leader')->patchJson($this->url("clients/{$this->account->id}/content-calendar/$touched->id"), ['title' => 'Choosing a will lawyer'])->assertOk();
        $this->as('team_leader')->postJson($url, ['apply' => true])->assertOk()->assertJsonPath('data.removed', 1)->assertJsonPath('data.kept', 2);
        $this->assertSame('Choosing a will lawyer', $touched->refresh()->title);
        $this->assertModelExists($kept);
        $this->assertSame(3, ContentCalendarEntry::query()->count());

        foreach (['writer', 'va', 'sales', 'client'] as $role) {
            $this->as($role)->postJson($url, ['apply' => true])->assertNoAccess();
        }
        $this->account->update(['monthly_word_allowance' => null]);
        $this->as('admin')->postJson($url, ['apply' => true])->assertUnprocessable();
    }

    public function test_chosen_gap_keywords_join_the_calendar_once(): void
    {
        $this->importKeywords();
        $ids = $this->account->trackedKeywords()->whereIn('keyword', ['will lawyer', 'probate cost'])->pluck('id')->all();
        $url = $this->url("delivery/clients/{$this->account->id}/calendar/keywords");
        $this->as('team_leader')->postJson($url, ['keyword_ids' => $ids])->assertOk()->assertJsonPath('data.added', 2);
        $this->as('team_leader')->postJson($url, ['keyword_ids' => $ids])->assertOk()->assertJsonPath('data.added', 0);
        $other = $this->foreign->trackedKeywords()->create(['workspace_id' => $this->other->id, 'keyword' => 'secret']);
        $this->as('team_leader')->postJson($url, ['keyword_ids' => [$other->id]])->assertUnprocessable();

        $list = $this->as('team_leader')->getJson($this->url("clients/{$this->account->id}/content-calendar?type=article"))->assertOk()->assertJsonPath('meta.types.article', 2);
        $this->assertSame(900, collect($list->json('data'))->firstWhere('target_keyword', 'will lawyer')['results']['volume']);
        $this->as('team_leader')->getJson($this->url("clients/{$this->account->id}/content-calendar?type=email"))->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.types.article', 2);
    }

    public function test_imported_visits_show_weekly_changes_and_count_in_satisfaction(): void
    {
        $csv = "Date,Sessions,Notes\n2027-02-22,100,\n2027-03-01,140,\nnonsense,5,\n";
        $url = $this->url("reporting/clients/{$this->account->id}/metrics");
        $this->as('team_leader')->post($url, ['file' => UploadedFile::fake()->createWithContent('v.csv', $csv)], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data', ['saved' => 2, 'skipped' => 1]);
        $rows = $this->as('team_leader')->getJson($this->url('delivery/plan?tab=all'))->assertOk()->json('data.rows');
        $change = collect($rows)->firstWhere('kind', 'traffic');
        $this->assertSame(['Visits rose by 40% in a week', '2027-03-07'], [$change['title'], $change['due']]);

        // A change of exactly a fifth is not worth a line.
        ClientMetric::query()->where('date', '2027-03-01')->update(['value' => 120]);
        $this->assertNull(collect($this->as('team_leader')->getJson($this->url('delivery/plan?tab=all'))->json('data.rows'))->firstWhere('kind', 'traffic'));

        ClientMetric::query()->delete();
        foreach (['2027-01-25' => 100, '2027-03-01' => 130] as $date => $value) {
            ClientMetric::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'date' => $date, 'source' => 'import', 'metric' => 'visits', 'value' => $value]);
        }
        InboxMessage::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'channel' => 'email', 'from_name' => 'Kim', 'body' => 'ok', 'needs_review' => false, 'tone' => 60, 'status' => 'open', 'received_at' => now()]);
        InboxMessage::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'channel' => 'email', 'from_name' => 'Kim', 'body' => 'bad', 'needs_review' => false, 'category' => 'complaint', 'status' => 'open', 'received_at' => now()]);
        $inputs = array_column(app(SatisfactionService::class)->score($this->account)['inputs'], 'value', 'key');
        $this->assertSame([30, 80], [$inputs['tone'], $inputs['performance']]);
    }

    public function test_semrush_positions_are_read_counted_and_kept_within_the_limit(): void
    {
        config(['portal.semrush.key' => 'test-key', 'portal.semrush.monthly_units' => 6000]);
        $this->account->update(['website_url' => 'https://www.acorn.example', 'country' => 'Ireland']);
        $this->account->commercial()->create(['workspace_id' => $this->space->id, 'billing_model' => 'retainer', 'currency' => 'AUD', 'retainer_fee' => 2000, 'margin_percent' => 35]);
        foreach (['will lawyer', 'probate cost'] as $word) {
            $this->account->trackedKeywords()->create(['workspace_id' => $this->space->id, 'keyword' => $word]);
        }
        Http::fake(['api.semrush.com/*' => fn ($request) => Http::response(match ($request['type']) {
            'domain_organic' => "Keyword;Position;Search Volume;CPC;Keyword Difficulty Index;Url;Traffic (%);Intents\r\nWill Lawyer;4;900;4.50;31;https://acorn.example/wills;62.5;3\r\n",
            default => 'ERROR 50 :: NOTHING FOUND',
        })]);
        CheckKeywordPositions::dispatchSync($this->space->id);
        CheckKeywordPositions::dispatchSync($this->space->id);
        $this->assertSame(['domain_organic', 'domain_rank_history', 'domain_ranks', 'phrase_these'], Http::recorded()->map(fn ($pair) => $pair[0]['type'])->all());
        Http::assertSent(fn ($request) => $request['type'] === 'domain_organic' && $request['domain'] === 'acorn.example' && $request['database'] === 'ie');
        $this->assertSame(['probate cost' => null, 'will lawyer' => 4], KeywordPosition::query()->with('keyword')->get()->pluck('position', 'keyword.keyword')->sortKeys()->all());
        $this->assertSame(10, (int) DB::table('service_usage')->value('units'));

        DB::table('service_usage')->update(['units' => 5999]);
        $this->expectException(SemrushException::class);
        app(SemrushClient::class)->overview('acorn.example', 'ie');
    }

    public function test_an_error_from_semrush_never_shows_the_key(): void
    {
        config(['portal.semrush.key' => 'very-secret']);
        Http::fake(['api.semrush.com/*' => Http::response('ERROR 120 :: WRONG KEY - ID PAIR very-secret', 200)]);
        try {
            app(SemrushClient::class)->overview('acorn.example', 'au');
            $this->fail('Expected an error.');
        } catch (SemrushException $exception) {
            $this->assertSame('Semrush does not accept the API key. Enter the right key under Connections.', $exception->getMessage());
        }
    }

    public function test_the_keyword_gap_is_searched_once_and_only_when_it_is_affordable(): void
    {
        $url = $this->url("reporting/clients/{$this->account->id}/gap");
        $page = $this->url("reporting/clients/{$this->account->id}/performance");
        $this->as('team_leader')->postJson($url)->assertUnprocessable()->assertJsonPath('errors.gap.0', 'Semrush is not connected.');
        $this->getJson($page)->assertJsonPath('data.gap_search', null);
        config(['portal.semrush.key' => 'k', 'portal.semrush.monthly_units' => 9000]);
        $this->account->update(['website_url' => 'https://www.acorn.example', 'country' => 'Ireland']);
        $this->postJson($url)->assertUnprocessable()->assertJsonPath('errors.gap.0', 'Add a competitor with a website to the client first.');
        foreach (['https://www.rival.example/', 'other.example', 'acorn.example'] as $domain) {
            $this->account->competitors()->create(['competitor_name' => $domain, 'competitor_domain' => $domain]);
        }
        $this->account->trackedKeywords()->create(['workspace_id' => $this->space->id, 'keyword' => 'will lawyer', 'volume' => 5, 'intent' => 'commercial']);
        Http::fake(['api.semrush.com/*' => Http::response("Keyword;rival.example;other.example;Search Volume;CPC;Keyword Difficulty Index\nWill Lawyer;3;8;900;4.50;31\nprobate cost;0;7;500;2.00;20\n")]);
        $this->getJson($page)->assertJsonPath('data.gap_search.competitors', ['rival.example', 'other.example'])->assertJsonPath('data.gap_search.cost', 8000);
        $this->postJson($url)->assertStatus(202);
        Http::assertSent(fn ($request) => $request['domains'] === '*|or|rival.example|+|or|other.example|-|or|acorn.example' && $request['export_columns'] === 'Ph,P0,P1,Nq,Cp,Kd' && $request['database'] === 'ie');
        $data = $this->getJson($page)->json('data');
        $this->assertSame(['will lawyer' => 'missing', 'probate cost' => 'untapped'], collect($data['gap']['rows'])->pluck('gap', 'keyword')->all());
        $this->assertSame([900, 'commercial'], [$this->account->trackedKeywords()->where('keyword', 'will lawyer')->sole()->volume, $this->account->trackedKeywords()->where('keyword', 'will lawyer')->sole()->intent]);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->people['team_leader']->id, 'event' => 'keywords.gap']);
        DB::table('service_usage')->update(['units' => 8000]);
        $this->postJson($url)->assertUnprocessable()->assertJsonPath('errors.gap.0', 'The monthly Semrush limit is used up.');
        foreach (['writer', 'sales', 'client'] as $role) {
            $this->as($role)->postJson($url)->assertNoAccess();
        }
        Http::assertSentCount(1);
    }
}
