<?php

namespace Tests\Feature\Portal2027;

use App\Models\KeywordPosition;
use App\Models\OutboxMessage;
use App\Models\UserNotification;
use App\Services\Reporting\KeywordReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

class ReportingTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    private function import(string $csv, string $date)
    {
        return $this->as('team_leader')->post($this->url("reporting/clients/{$this->account->id}/import"), ['file' => UploadedFile::fake()->createWithContent('k.csv', $csv), 'date' => $date], ['Accept' => 'application/json']);
    }

    public function test_imported_positions_drive_the_dashboard_and_missing_ones_are_not_zero(): void
    {
        $this->as('team_leader')->getJson($this->url("reporting/clients/{$this->account->id}/performance"))->assertOk()->assertJsonPath('data.has_data', false)->assertJsonPath('data.updated_at', null);
        $this->import("Keyword,Position,Volume,Brand\nwills,12,900,no\nacorn legal,1,50,yes\nprobate,,300,no\nbad,abc,1,no\n", '2026-03-01')->assertOk()->assertJsonPath('data', ['saved' => 3, 'skipped' => 1]);
        $this->import("Keyword,Position\nwills,8\n", '2026-03-08')->assertOk();
        $this->import("Keyword,Position\nwills,7\n", '2026-03-08')->assertOk();
        $this->assertSame(4, KeywordPosition::query()->count(), 'the same date is replaced, not repeated');
        $data = $this->getJson($this->url("reporting/clients/{$this->account->id}/performance"))->json('data');
        $this->assertSame(['tracked' => 3, 'ranked' => 2, 'top_10' => 2, 'top_3' => 1], $data['totals']);
        $this->assertSame(['wills'], array_column($data['quick_wins'], 'keyword'));
        $rows = array_column($data['keywords'], null, 'keyword');
        $this->assertSame([5, null], [$rows['wills']['change'], $rows['probate']['position']]);
    }

    public function test_keyword_reports_follow_the_retainer_and_wait_for_approval(): void
    {
        $this->import("Keyword,Position\nwills,20\n", '2026-05-25');
        $this->import("Keyword,Position\nwills,8\n", '2026-05-31');
        $service = app(KeywordReportService::class);
        $this->assertSame(['weekly', 'daily', 'daily', 'daily_alerts', null], array_map($service->cadence(...), [1499.0, 1500.0, 4000.0, 4000.01, null]));
        // Monday 1 June 2026 is both the start of a week and of a month.
        $this->travelTo('2026-06-01 02:00:00');
        $terms = fn (int $fee) => $this->as('admin')->putJson($this->url("clients/{$this->account->id}/profile/terms"), ['billing_model' => 'retainer', 'currency' => 'AUD', 'retainer_fee' => $fee])->assertOk();
        $terms(1000);
        $this->assertSame([1, 0], [$service->draftDue($this->space), $service->draftDue($this->space)]);
        $terms(5000);
        $this->assertSame(1, $service->draftDue($this->space));
        $this->assertSame(['waiting'], OutboxMessage::query()->get()->map(fn ($m) => $m->status->value)->unique()->all());
        $this->assertSame(1, UserNotification::query()->where('event', 'keywords.moved')->count());
        $this->assertSame(0, $service->draftDue($this->other));
    }

    public function test_the_agency_dashboard_compares_like_with_like(): void
    {
        $this->travelTo('2026-03-11 02:00:00');
        foreach (['2026-03-11 01:00:00', '2026-03-05 01:00:00', '2026-02-03 01:00:00', '2026-02-25 01:00:00'] as $at) {
            $this->piece(['stage' => 'published', 'client_approved_at' => $at]);
        }
        $this->lead(['status' => 'won', 'won_at' => now()->subMinute(), 'monthly_value' => 500]);
        $data = $this->as('admin')->getJson($this->url('reporting/agency'))->assertOk()->json('data');
        $this->assertSame(['value' => 1, 'previous' => 0], $data['pieces']['today']);
        $this->assertSame(['value' => 2, 'previous' => 1], $data['pieces']['month']);
        $this->assertSame(['count' => 1, 'value' => 500, 'unvalued' => 0], $data['sales']);
        $this->assertSame([2, 10], [$data['writers'][0]['pieces'], $data['writers'][0]['words']]);
        $this->assertNull($data['finance']['months'][11]['income'], 'future months are empty, not zero');
        $this->as('team_leader')->getJson($this->url('reporting/agency'))->assertForbidden();
    }

    public function test_satisfaction_weights_must_add_up(): void
    {
        $this->as('admin')->putJson($this->url('reporting/weights'), ['weights' => ['nps' => 50, 'tone' => 25, 'on_time' => 20, 'performance' => 6]])->assertUnprocessable();
        $this->putJson($this->url('reporting/weights'), ['weights' => ['nps' => 50, 'tone' => 25, 'on_time' => 20, 'performance' => 5]])->assertOk()->assertJsonPath('data.nps', 50);
        $this->as('team_leader')->putJson($this->url('reporting/weights'), ['weights' => ['nps' => 100, 'tone' => 0, 'on_time' => 0, 'performance' => 0]])->assertForbidden();
    }

    public function test_ranking_moves_appear_in_the_action_plan(): void
    {
        foreach (['family lawyer' => [12, 9], 'divorce cost' => [4, 2], 'steady term' => [15, 14], 'lost term' => [8, 20], 'gone term' => [30, null]] as $word => [$before, $now]) {
            $keyword = $this->account->trackedKeywords()->create(['workspace_id' => $this->space->id, 'keyword' => $word]);
            foreach ([7 => $before, 0 => $now] as $days => $position) {
                $keyword->positions()->create(['workspace_id' => $this->space->id, 'date' => now()->subDays($days)->toDateString(), 'position' => $position, 'source' => 'import']);
            }
        }
        $rows = collect($this->as('team_leader')->getJson($this->url('delivery/plan?tab=all'))->assertOk()->json('data.rows'))->where('kind', 'ranking')->pluck('title');
        $this->assertEqualsCanonicalizing(['"family lawyer" entered the top 10', '"divorce cost" entered the top 3', '"lost term" fell 12 places', '"gone term" left the top 100'], $rows->all());
        $this->assertStringNotContainsString('family lawyer', $this->as('client')->getJson($this->url('portal/plan'))->assertOk()->content());
    }
}
