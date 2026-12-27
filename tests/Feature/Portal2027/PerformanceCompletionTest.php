<?php

namespace Tests\Feature\Portal2027;

use App\Jobs\Reporting\AskDueSurveys;
use App\Jobs\Reporting\CheckKeywordPositions;
use App\Models\Client;
use App\Models\ClientMetric;
use App\Models\ClientRelease;
use App\Models\ClientSync;
use App\Models\OutboxMessage;
use App\Models\TrackedKeyword;
use App\Services\Reporting\KeywordGapService;
use App\Services\Reporting\KeywordReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

class PerformanceCompletionTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    /** @var array<string, string> report type => answer */
    private array $semrush = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        Http::preventStrayRequests();
        Http::fake(['api.semrush.com/*' => fn ($request) => Http::response($this->semrush[$request['type']] ?? 'ERROR 50 :: NOTHING FOUND')]);
    }

    private function connect(int $units = 100000): void
    {
        config(['portal.semrush.key' => 'secret-key', 'portal.semrush.monthly_units' => $units]);
        $this->account->update(['website_url' => 'https://acorn.example', 'country' => 'Australia']);
        $this->account->commercial()->create(['workspace_id' => $this->space->id, 'billing_model' => 'retainer', 'currency' => 'AUD', 'retainer_fee' => 2000, 'margin_percent' => 35]);
    }

    private function keyword(string $word, array $more = []): TrackedKeyword
    {
        return $this->account->trackedKeywords()->create(['workspace_id' => $this->space->id, 'keyword' => $word, ...$more]);
    }

    private function page(): string
    {
        return $this->url("reporting/clients/{$this->account->id}/performance");
    }

    public function test_every_ranking_keyword_joins_the_database_and_only_chosen_ones_are_followed(): void
    {
        $this->travelTo('2026-03-04 03:00:00');
        $this->connect();
        $this->keyword('estate plan');
        $this->semrush = [
            'domain_organic' => "Keyword;Position;Search Volume;CPC;Keyword Difficulty Index;Url;Traffic (%);Intents\nwill lawyer;4;900;4.50;31;https://acorn.example/wills;62.50;0,3\nprobate;12;500;2.00;20;https://acorn.example/probate;10.00;1\n",
            'domain_rank_history' => "Organic Keywords;Organic Traffic;Date\n20;300;20260215\n15;200;20260115\n",
            'domain_ranks' => "Domain;Organic Keywords;Organic Traffic\nacorn.example;25;350\n",
            'phrase_these' => "Keyword;Search Volume;CPC;Keyword Difficulty Index;Intents\nestate plan;70;1.00;12;1\n",
        ];
        CheckKeywordPositions::dispatchSync($this->space->id);
        $data = $this->as('team_leader')->getJson($this->page())->assertOk()->json('data');
        $this->assertSame(['tracked' => 1, 'ranked' => 2, 'top_10' => 1, 'top_3' => 0], $data['totals']);
        $rows = collect($data['keywords'])->keyBy('keyword');
        $this->assertSame([true, 70, 'informational', null], [$rows['estate plan']['tracked'], $rows['estate plan']['volume'], $rows['estate plan']['intent'], $rows['estate plan']['position']]);
        $this->assertSame([false, 'commercial', 62.5], [$rows['will lawyer']['tracked'], $rows['will lawyer']['intent'], $rows['will lawyer']['traffic_share']]);
        $months = collect($data['traffic'])->keyBy('month');
        $this->assertSame([200, 300, 350, null], [$months['2026-01']['estimated_traffic'], $months['2026-02']['estimated_traffic'], $months['2026-03']['estimated_traffic'], $months['2025-12']['estimated_traffic']]);
        $this->assertNull($months['2026-03']['visits']);
        $this->assertSame(['google_analytics' => 'missing', 'google_search_console' => 'missing', 'semrush' => 'connected'], collect($data['sources'])->pluck('state', 'key')->sortKeys()->all());

        $url = $this->url("reporting/clients/{$this->account->id}/keywords/{$rows['will lawyer']['id']}");
        $this->patchJson($url, ['follow' => true])->assertOk()->assertJsonPath('data.totals.tracked', 2);
        foreach (['writer', 'client', 'sales'] as $role) {
            $this->assertContains($this->as($role)->patchJson($url, ['follow' => false])->status(), [403, 404]);
        }
        $this->assertTrue(TrackedKeyword::query()->find($rows['will lawyer']['id'])->is_tracked);
    }

    public function test_a_failed_reading_is_shown_without_telling_the_client_why(): void
    {
        $this->travelTo('2026-03-04 03:00:00');
        $this->connect();
        $this->semrush = ['domain_organic' => 'ERROR 120 :: WRONG KEY secret-key'];
        CheckKeywordPositions::dispatchSync($this->space->id);
        $this->assertSame('Semrush does not accept the API key. Enter the right key under Connections.', ClientSync::query()->sole()->error);
        $this->as('team_leader')->getJson($this->page())->assertOk()->assertJsonPath('data.sync_problem', 'Semrush does not accept the API key. Enter the right key under Connections.')->assertJsonPath('data.sources.2.state', 'error');
        $portal = $this->as('client')->getJson($this->url('portal/overview'))->assertOk()->assertJsonPath('data.performance.sources.2.state', 'error');
        $this->assertStringNotContainsString('API key', $portal->getContent());
    }

    public function test_reading_now_and_ideas_ask_first_whether_there_are_units_left(): void
    {
        $url = $this->url("reporting/clients/{$this->account->id}/semrush");
        $this->as('team_leader')->postJson($url)->assertUnprocessable()->assertJsonPath('errors.semrush.0', 'Semrush is not connected.');
        $this->connect(1200);
        $this->postJson($url)->assertUnprocessable()->assertJsonPath('errors.semrush.0', 'The monthly Semrush limit is used up.');
        $this->semrush = ['phrase_related' => "Keyword;Search Volume;CPC;Keyword Difficulty Index;Intents\nwills online;400;1.00;22;3\n"];
        $this->postJson($url, ['topic' => 'wills'])->assertStatus(202);
        $row = TrackedKeyword::query()->sole();
        $this->assertSame(['wills online', false, 'wills', 'transactional'], [$row->keyword, $row->is_tracked, $row->cluster, $row->intent]);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->people['team_leader']->id, 'event' => 'keywords.semrush']);
        foreach (['writer', 'client', 'sales', 'va'] as $role) {
            $this->assertContains($this->as($role)->postJson($url, ['topic' => 'wills'])->status(), [403, 404]);
        }
    }

    public function test_up_to_ten_competitors_are_compared_four_at_a_time(): void
    {
        $this->connect();
        foreach (range(1, 11) as $number) {
            $this->account->competitors()->create(['competitor_name' => "Rival $number", 'competitor_domain' => "rival$number.example"]);
        }
        $offer = app(KeywordGapService::class)->offer($this->account);
        $this->assertSame([10, 24000], [count($offer['competitors']), $offer['cost']]);
        $this->as('team_leader')->postJson($this->url("reporting/clients/{$this->account->id}/gap"))->assertStatus(202);
        Http::assertSentCount(3);
    }

    public function test_a_client_chooses_keywords_for_their_own_account_only(): void
    {
        foreach (range(1, 105) as $number) {
            $this->keyword("word $number", ['is_tracked' => $number > 5]);
        }
        $this->as('client')->getJson($this->url('portal/overview'))->assertOk()->assertJsonCount(105, 'data.performance.keywords');
        $url = $this->url('portal/keywords');
        $first = TrackedKeyword::query()->orderBy('id')->first();
        $this->postJson($url, ['id' => $first->id, 'follow' => true])->assertOk()->assertJsonPath('data.totals.tracked', 101);
        $this->postJson($url, ['keyword' => '  New  Topic ', 'follow' => true])->assertOk()->assertJsonPath('data.totals.tracked', 102);
        $this->assertDatabaseHas('tracked_keywords', ['client_id' => $this->account->id, 'keyword' => 'new topic', 'is_tracked' => true]);
        $this->postJson($url, ['id' => $first->id, 'follow' => false])->assertOk()->assertJsonPath('data.totals.tracked', 101);
        $this->postJson($url, ['follow' => true])->assertUnprocessable();
        $foreign = $this->foreign->trackedKeywords()->create(['workspace_id' => $this->other->id, 'keyword' => 'secret', 'is_tracked' => false]);
        $this->postJson($url, ['id' => $foreign->id, 'follow' => true])->assertNotFound();
        $this->postJson($url.'?client_id='.$this->foreign->id, ['keyword' => 'x', 'follow' => true])->assertNotFound();
        DB::table('tracked_keywords')->where('client_id', $this->account->id)->update(['is_tracked' => true]);
        foreach (range(1, 94) as $number) {
            $this->keyword("more $number");
        }
        $this->postJson($url, ['keyword' => 'one too many', 'follow' => true])->assertUnprocessable()->assertJsonValidationErrors('keyword');
        $this->as('writer')->postJson($url, ['keyword' => 'x', 'follow' => true])->assertForbidden();
    }

    public function test_figures_of_two_sources_on_one_day_count_once_and_missing_months_stay_empty(): void
    {
        $this->travelTo('2026-03-04 03:00:00');
        foreach (['import' => 50, 'google_analytics' => 60] as $source => $value) {
            ClientMetric::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'date' => '2026-03-02', 'source' => $source, 'metric' => 'visits', 'value' => $value]);
        }
        $months = collect($this->as('team_leader')->getJson($this->page())->assertOk()->json('data.traffic'))->keyBy('month');
        $this->assertSame([60, null, null], [$months['2026-03']['visits'], $months['2026-02']['visits'], $months['2026-03']['clicks']]);
    }

    public function test_a_report_a_day_late_is_still_written_once_and_only_about_followed_keywords(): void
    {
        $this->account->commercial()->create(['workspace_id' => $this->space->id, 'billing_model' => 'retainer', 'currency' => 'AUD', 'retainer_fee' => 1000, 'margin_percent' => 35]);
        foreach (['followed word' => true, 'other word' => false] as $word => $follow) {
            $this->keyword($word, ['is_tracked' => $follow])->positions()->create(['workspace_id' => $this->space->id, 'date' => '2026-05-30', 'position' => 5, 'source' => 'import']);
        }
        $service = app(KeywordReportService::class);
        $this->travelTo('2026-06-05 02:00:00');
        $this->assertSame(0, $service->draftDue($this->space));
        $this->travelTo('2026-06-02 02:00:00');
        $this->assertSame([1, 0], [$service->draftDue($this->space), $service->draftDue($this->space)]);
        $message = OutboxMessage::query()->sole();
        $this->assertSame('waiting', $message->status->value);
        $this->assertStringNotContainsString('other word', $message->body);
    }

    public function test_due_surveys_ask_the_team_leader_and_open_only_after_release(): void
    {
        $this->travelTo('2026-10-01 03:00:00');
        Client::query()->whereKey($this->account->id)->update(['start_date' => '2026-06-01']);
        AskDueSurveys::dispatchSync($this->space->id);
        $this->assertDatabaseCount('client_releases', 0);
        Client::query()->whereKey($this->account->id)->update(['start_date' => '2026-01-01']);
        AskDueSurveys::dispatchSync($this->space->id);
        AskDueSurveys::dispatchSync($this->space->id);
        $release = ClientRelease::query()->sole();
        $this->assertSame(['survey', 'waiting', $this->account->id], [$release->type, $release->status, $release->client_id]);
        $this->assertDatabaseCount('surveys', 0);
        $this->as('client')->getJson($this->url('portal/overview'))->assertOk()->assertJsonPath('data.survey_open', false);
        // Declined: not proposed again before the next round.
        $release->update(['status' => 'declined']);
        AskDueSurveys::dispatchSync($this->space->id);
        $this->assertDatabaseCount('client_releases', 1);
    }

    public function test_answers_and_reviews_keep_their_history_and_prices_stay_away_from_team_leaders(): void
    {
        foreach ([[9, 'Great', '2026-01-05'], [6, 'Slow', '2026-08-05']] as [$nps, $comment, $at]) {
            $this->account->surveys()->create(['workspace_id' => $this->space->id, 'nps' => $nps, 'comment' => $comment, 'completed_at' => $at]);
        }
        foreach ([5, 4] as $stars) {
            $this->account->reviews()->create(['workspace_id' => $this->space->id, 'stars' => $stars, 'text' => "Text $stars", 'reviewed_on' => '2026-02-0'.$stars]);
        }
        $row = collect($this->as('team_leader')->getJson($this->url('reporting/surveys'))->assertOk()->json('data'))->firstWhere('id', $this->account->id);
        $this->assertSame([[6, 9], 2, 4.5], [array_column($row['rounds'], 'nps'), $row['reviews_count'], $row['stars']]);
        $this->getJson($this->page())->assertOk()->assertJsonCount(2, 'data.reviews')->assertJsonPath('data.content_return', null);
        $portal = $this->as('client')->getJson($this->url('portal/overview'))->assertOk()->json('data.performance');
        $this->assertArrayNotHasKey('reviews', $portal);
        $this->assertArrayNotHasKey('content_return', $portal);
    }
}
