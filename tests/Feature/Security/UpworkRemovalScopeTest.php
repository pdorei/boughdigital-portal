<?php

namespace Tests\Feature\Security;

use App\Models\ActivityLog;
use App\Models\RetentionRun;
use App\Models\UpworkJob;
use App\Models\UpworkRun;
use App\Services\Retention\ProviderDataSweep;
use App\Services\Upwork\UpworkApiBudget;
use App\Services\Upwork\UpworkSettingsService;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/**
 * Removal of Upwork data with invented records. Every table is compared before and after, so anything that changes and
 * should not is found, whichever table it is in.
 */
class UpworkRemovalScopeTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase, UpworkFixtures;

    /** What removal may change. Everything else must stay as it is, row by row. */
    private const MAY_CHANGE = ['upwork_jobs', 'upwork_job_decisions', 'upwork_proposals', 'upwork_runs', 'activity_log', 'retention_runs', 'application_settings'];

    /** Signing in and caching, not data. */
    private const IGNORED = ['cache', 'cache_locks', 'sessions'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        config(['retention.default_mode' => 'preview']);
        $this->records();
    }

    /** Invented data of every kind around the Upwork jobs. */
    private function records(): void
    {
        $this->connectUpwork();
        $this->useKeywords(['seo writer']);
        $this->piece();
        $this->lead(['company' => 'Invented lead']);
        DatabaseContext::forPlatform(function (): void {
            app(UpworkSettingsService::class)->update(['bidding' => ['connects_balance' => 80]], $this->people['owner']);
            app(UpworkApiBudget::class)->reserve('search');
        });
        DB::table('upwork_samples')->insert(['title' => 'Invented sample', 'format' => 'article', 'url' => 'https://example.com/a', 'created_at' => now()->subYear(), 'updated_at' => now()->subYear()]);
        ActivityLog::query()->forceCreate(['action' => 'client.updated', 'source' => 'web', 'details' => ['job_title' => 'Head of marketing'], 'created_at' => now()->subYear()]);

        $run = UpworkRun::query()->create(['status' => 'completed', 'trigger' => 'manual', 'started_at' => now(), 'api_calls' => 1]);
        foreach (['Invented job', 'Invented job with proposal'] as $index => $title) {
            $job = UpworkJob::query()->create(['upwork_job_id' => "invented-$index", 'upwork_run_id' => $run->id, 'title' => $title, 'description' => 'Invented text.', 'url' => 'https://www.upwork.com/jobs/~01x', 'track' => 'content', 'job_type' => 'hourly', 'raw' => ['id' => '1'], 'first_seen_at' => now(), 'status' => 'review']);
            $job->decisions()->create(['stage' => 'fit', 'outcome' => 'review', 'reason' => 'Invented reason.', 'fit_score' => 50, 'decided_at' => now()]);
        }
        $job->proposal()->create(['bid_type' => 'hourly', 'bid_amount' => 40, 'cover_letter' => 'Our own letter.', 'status' => 'pending', 'screening_answers' => [['question' => 'Invented question?', 'answer' => 'Our own answer.']]]);
    }

    /** @return array<string, string> table => checksum of its rows */
    private function tables(): array
    {
        $tables = collect(DB::select('select tablename from pg_tables where schemaname = current_schema()'))->pluck('tablename')->diff(self::IGNORED)->sort();
        $this->assertGreaterThan(50, $tables->count());

        return $tables->mapWithKeys(fn (string $table) => [$table => DB::scalar("select md5(coalesce(string_agg(t::text, '|' order by t::text), '')) from \"$table\" t")])->all();
    }

    private function hourly(): void
    {
        auth()->logout();
        $this->app['auth']->forgetGuards();
        $this->asPortalRole(fn () => DatabaseContext::forPlatform(fn () => app(ProviderDataSweep::class)->due()));
    }

    private function switchOn(): void
    {
        $this->as('owner')->putJson('/admin/api/retention/upwork', ['mode' => 'delete', 'period' => 1])->assertOk();
    }

    public function test_a_preview_says_what_would_go_and_changes_nothing(): void
    {
        $this->travel(23)->hours();
        $this->as('owner');
        $before = $this->tables();

        $data = $this->postJson('/admin/api/retention/upwork/preview')->assertOk()->json('data');

        $this->assertSame(['jobs' => 1, 'job_details' => 1, 'questions' => 1], $data['counts']);
        $this->assertSame([1, 1], [$data['stock'][0]['stored'], $data['stock'][0]['expired']]);
        $this->assertSame(['retention_runs'], array_keys(array_diff_assoc($this->tables(), $before)));
        $this->assertSame('preview', RetentionRun::query()->latest('id')->first()->mode);

        // The schedule only counts as well, and nobody can remove while the switch is off.
        $this->postJson('/admin/api/retention/upwork/remove')->assertForbidden();
        $this->hourly();
        $this->assertSame(2, UpworkJob::query()->count());
    }

    public function test_removal_happens_before_the_chosen_day_is_over_and_not_much_earlier(): void
    {
        $this->switchOn();
        $this->travel(19)->hours();
        $this->hourly();
        $this->assertSame(['Invented job', 'Invented job with proposal'], UpworkJob::query()->orderBy('id')->pluck('title')->all());

        $this->travel(2)->hours();
        $this->hourly();
        $this->assertSame([ProviderDataSweep::REMOVED], UpworkJob::query()->pluck('title')->all());
        $this->assertSame(0, UpworkJob::query()->whereNotNull('description')->count());
    }

    public function test_removal_takes_the_expired_upwork_data_and_nothing_else(): void
    {
        $this->switchOn();
        $this->travel(23)->hours();
        $fresh = UpworkJob::query()->create(['upwork_job_id' => 'fresh', 'title' => 'New invented job', 'track' => 'content', 'job_type' => 'fixed', 'url' => 'https://www.upwork.com/jobs/~01y', 'first_seen_at' => now(), 'status' => 'review']);
        // Signing out renews a value on the user, so it happens before the comparison.
        auth()->logout();
        $before = $this->tables();

        $this->hourly();

        $changed = array_keys(array_diff_assoc($this->tables(), $before));
        $this->assertSame([], array_values(array_diff($changed, self::MAY_CHANGE)), 'Only Upwork data may change.');
        $this->assertSame('New invented job', $fresh->refresh()->title);
        $proposal = DB::table('upwork_proposals')->sole();
        $this->assertSame(['Our own letter.', '40.00'], [$proposal->cover_letter, $proposal->bid_amount]);
        $this->assertStringContainsString('Our own answer.', $proposal->screening_answers);
        $this->assertStringNotContainsString('Invented question', $proposal->screening_answers);
        $this->assertSame(0, DB::table('upwork_job_decisions')->whereNotNull('reason')->count());
        $this->assertSame(1, UpworkRun::query()->count(), 'That a check ran stays known.');
        $this->assertSame('Head of marketing', ActivityLog::query()->where('action', 'client.updated')->sole()->details['job_title']);
        $this->assertSame(80, app(UpworkSettingsService::class)->get('bidding.connects_balance'));

        // A second run finds nothing more.
        $after = $this->tables();
        $this->hourly();
        $this->assertSame([], array_values(array_diff(array_keys(array_diff_assoc($this->tables(), $after)), ['application_settings'])));
    }
}
