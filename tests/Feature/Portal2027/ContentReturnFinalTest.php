<?php

namespace Tests\Feature\Portal2027;

use App\Enums\IntegrationProvider;
use App\Enums\PlatformIntegrationProvider;
use App\Models\AiRun;
use App\Models\Article;
use App\Models\ClientCommercial;
use App\Models\CostEntry;
use App\Models\PlatformIntegration;
use App\Services\Connectors\SearchFiguresService;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

class ContentReturnFinalTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase, UpworkFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 03:00:00');
        $this->setUpPortal();
    }

    private function live(array $attributes = []): Article
    {
        return $this->piece(['stage' => 'published', 'status' => 'published', 'published_url' => 'https://acorn.example/guide', 'published_at' => '2026-10-10', 'client_approved_at' => '2026-10-08', 'word_target' => 1000, 'word_count' => 1000, ...$attributes]);
    }

    private function day(string $date, array $figures, string $page = '/guide'): void
    {
        DB::table('page_metrics')->insert(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'date' => $date, 'page' => $page, 'created_at' => now(), 'updated_at' => now(), ...$figures]);
    }

    private function performance(string $role): array
    {
        return $this->as($role)->getJson($this->url("reporting/clients/{$this->account->id}/performance"))->assertOk()->json('data');
    }

    private function figures(): Article
    {
        $piece = $this->live();
        $this->live(['title' => 'Quiet piece', 'published_url' => 'https://acorn.example/quiet', 'writer_rate' => null, 'writer_rate_type' => null]);
        ClientCommercial::query()->updateOrCreate(['client_id' => $this->account->id], ['workspace_id' => $this->space->id, 'billing_model' => 'retainer', 'currency' => 'AUD', 'enquiry_value' => 50]);
        $this->day('2026-10-11', ['views' => 40, 'sessions' => 30, 'conversions' => 1, 'page_conversions' => 2, 'clicks' => 10, 'impressions' => 100, 'position' => 10]);
        $this->day('2026-10-12', ['clicks' => 2, 'impressions' => 300, 'position' => 6]);
        $this->day('2026-11-02', ['views' => 60, 'sessions' => 50, 'conversions' => 3, 'page_conversions' => 1]);
        $this->as('owner')->postJson('/admin/api/operations/rates', ['currency' => 'USD', 'date' => '2026-10-05', 'rate' => 1.5])->assertOk();
        $run = AiRun::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'article_id' => $piece->id, 'purpose' => 'delivery.draft', 'model' => 'claude-sonnet-5-5', 'status' => 'completed', 'cost_usd' => 2]);
        DB::table('ai_runs')->where('id', $run->id)->update(['created_at' => '2026-10-07']);
        $this->as('admin')->postJson($this->url('money/costs'), ['month' => '2026-10', 'category' => 'other', 'description' => 'Photos', 'amount_aud' => 27, 'client_id' => $this->account->id, 'article_id' => $piece->id])->assertOk();
        $this->postJson($this->url('money/costs'), ['month' => '2026-10', 'category' => 'tools', 'description' => 'Tool', 'amount_aud' => 10, 'client_id' => $this->account->id])->assertOk();

        return $piece;
    }

    public function test_each_piece_shows_what_it_cost_and_its_estimated_return(): void
    {
        $piece = $this->figures();
        $result = $this->performance('admin')['content_return']['pieces'];
        $row = collect($result['rows'])->firstWhere('id', $piece->id);
        // 1,000 words at 0.10, US$2 at 1.5, and the photos.
        $this->assertEquals([100, 3, 27, 130], [$row['writer_cost'], $row['ai_cost'], $row['other_cost'], $row['cost']]);
        $this->assertEquals([4, 200, 1.5, 2, []], [$row['enquiries'], $row['returned'], $row['ratio'], $row['payback_month'], $row['missing']]);
        $this->assertEquals([['month' => '2026-10', 'enquiries' => 1, 'returned' => 50], ['month' => '2026-11', 'enquiries' => 3, 'returned' => 150]], $row['months']);
        $quiet = collect($result['rows'])->firstWhere('title', 'Quiet piece');
        $this->assertNull($quiet['returned'], 'A page without figures has no return, which is not zero.');
        $this->assertNull($quiet['writer_cost']);
        $this->assertSame(['writer pay'], $quiet['missing']);
        $this->assertEquals([2, 10, 140, 200, 1], [$result['totals']['pieces'], $result['totals']['shared_cost'], $result['totals']['cost'], $result['totals']['returned'], $result['totals']['incomplete']]);

        DB::table('fx_rates')->delete();
        $this->assertContains('AI cost', collect($this->performance('admin')['content_return']['pieces']['rows'])->firstWhere('id', $piece->id)['missing']);
    }

    public function test_without_a_value_there_is_no_return(): void
    {
        $this->figures();
        ClientCommercial::query()->update(['enquiry_value' => null]);
        $result = $this->performance('admin')['content_return']['pieces'];
        $this->assertNull($result['totals']['returned']);
        $this->assertSame(4, $result['totals']['enquiries']);
    }

    public function test_results_without_money_reach_the_team_leader_the_writer_and_the_client(): void
    {
        $piece = $this->figures();
        $data = $this->performance('team_leader');
        $this->assertNull($data['content_return']);
        $row = collect($data['content'])->firstWhere('title', $piece->title);
        $this->assertEquals([100, 12, 400, 80, 4, 3], [$row['views'], $row['clicks'], $row['impressions'], $row['sessions'], $row['enquiries'], $row['conversions']]);
        $this->assertEquals(['2026-10', '2026-11'], array_column($row['months'], 'month'));
        $this->assertEquals([7, null], array_column($row['months'], 'position'), 'Weighted by how often it was shown.');
        $this->as('writer')->getJson($this->url("delivery/articles/$piece->id"))->assertOk()->assertJsonPath('data.results.views', 100)->assertJsonCount(2, 'data.results.months');

        $answers = [
            'team leader' => json_encode($data), 'team leader, piece' => $this->as('team_leader')->getJson($this->url("delivery/articles/$piece->id"))->content(),
            'writer' => $this->as('writer')->getJson($this->url("delivery/articles/$piece->id"))->content(), 'va' => $this->as('va')->getJson($this->url("delivery/articles/$piece->id"))->content(),
            'client' => $this->as('client')->getJson($this->url('portal/overview'))->content().$this->getJson($this->url('portal/content'))->content(),
        ];
        $this->assertStringContainsString('"conversions"', $answers['client']);
        foreach ($answers as $who => $answer) {
            foreach (['writer_cost', 'ai_cost', 'other_cost', 'returned', 'enquiry_value', 'writer_rate', 'amount_aud', 'payback_month'] as $secret) {
                $this->assertStringNotContainsString($secret, $answer, "$who: $secret");
            }
        }
        foreach (['sales', 'writer', 'va', 'client'] as $role) {
            $this->assertContains($this->as($role)->getJson($this->url("reporting/clients/{$this->account->id}/performance"))->status(), [403, 404], $role);
        }
        foreach (['sales', 'team_leader', 'writer', 'va', 'client'] as $role) {
            $this->assertContains($this->as($role)->postJson($this->url('money/costs'), ['month' => '2026-10', 'category' => 'other', 'description' => 'x', 'amount_aud' => 1])->status(), [403, 404], $role);
        }
    }

    public function test_a_cost_belongs_to_a_client_of_this_workspace_and_keeps_its_piece(): void
    {
        $piece = $this->live();
        $other = $this->client($this->space, 'second-client');
        $data = ['month' => '2026-10', 'category' => 'other', 'description' => 'Photos', 'amount_aud' => 27];
        $this->as('admin')->postJson($this->url('money/costs'), [...$data, 'client_id' => $this->foreign->id])->assertNotFound();
        $this->postJson($this->url('money/costs'), [...$data, 'client_id' => $other->id, 'article_id' => $piece->id])->assertNotFound();
        $this->postJson($this->url('money/costs'), [...$data, 'client_id' => $this->account->id, 'article_id' => $piece->id])->assertOk();
        $entry = CostEntry::query()->sole();
        $this->putJson($this->url("money/costs/$entry->id"), [...$data, 'amount_aud' => 30])->assertOk();
        $this->assertSame([$piece->id, '30.00'], [$entry->refresh()->article_id, $entry->amount_aud]);
        $this->assertStringContainsString($piece->title, $this->getJson($this->url('money/costs?year=2026'))->json('data.0.for'));
    }

    public function test_claude_costs_are_recorded_with_the_piece(): void
    {
        $this->connectClaude();
        $this->fakeClaude('Fine.');
        $piece = $this->piece();
        $this->as('writer')->postJson($this->url("delivery/articles/$piece->id/self-check"))->assertOk();
        $this->assertSame($piece->id, DatabaseContext::forWorkspace($this->space, fn () => AiRun::query()->latest('id')->value('article_id')));
    }

    public function test_analytics_gives_views_and_enquiries_on_the_page_itself(): void
    {
        PlatformIntegration::query()->create(['provider' => PlatformIntegrationProvider::Google, 'status' => 'connected', 'connected_at' => now(), 'credentials' => ['access_token' => 't', 'refresh_token' => 'r', 'expires_at' => now()->addHour()->getTimestamp()], 'settings' => ['workspace_id' => $this->space->id, 'scope' => 'https://www.googleapis.com/auth/analytics.readonly']]);
        $this->account->integrations()->create(['workspace_id' => $this->space->id, 'provider' => IntegrationProvider::GoogleAnalytics, 'auth_type' => 'reference', 'status' => 'connected', 'external_account_id' => '123']);
        // Everything but the views was read before.
        $this->account->metrics()->create(['workspace_id' => $this->space->id, 'date' => '2026-12-18', 'source' => 'google', 'metric' => 'visits', 'value' => 7]);
        $asked = [];
        Http::fake(['analyticsdata.googleapis.com/*' => function ($request) use (&$asked) {
            $asked[] = [array_column($request['dimensions'], 'name'), array_column($request['metrics'], 'name'), $request['dateRanges'][0]['startDate']];
            $row = fn (array $keys, int $first, int $events) => ['dimensionValues' => array_map(fn ($value) => compact('value'), $keys), 'metricValues' => [['value' => (string) $first], ['value' => (string) $events]]];

            return Http::response(['rows' => match ($request['dimensions'][1]['name'] ?? null) {
                'landingPage' => [$row(['20261219', '/guide'], 5, 1)], 'pagePath' => [$row(['20261219', '/guide'], 9, 2), $row(['20261219', '/contact'], 4, 3)], default => [$row(['20261219'], 6, 3)],
            }]);
        }]);
        DatabaseContext::forWorkspace($this->space, fn () => app(SearchFiguresService::class)->analytics($this->account, '123'));
        $this->assertContains([['date', 'pagePath'], ['screenPageViews', 'keyEvents'], '2026-09-21'], $asked);
        $this->assertEquals(['sessions' => 5, 'conversions' => 1, 'views' => 9, 'page_conversions' => 2], (array) DB::table('page_metrics')->where('page', '/guide')->first(['sessions', 'conversions', 'views', 'page_conversions']));
        $this->assertEquals(['sessions' => null, 'views' => 4], (array) DB::table('page_metrics')->where('page', '/contact')->first(['sessions', 'views']));
    }
}
