<?php

namespace Tests\Feature\Security;

use App\Enums\PlatformIntegrationProvider;
use App\Enums\UpworkJobStatus;
use App\Enums\UpworkProposalStatus;
use App\Models\ActivityLog;
use App\Models\ClientMetric;
use App\Models\DomainSnapshot;
use App\Models\KeywordPosition;
use App\Models\LeadProposal;
use App\Models\PlatformIntegration;
use App\Models\RetentionRun;
use App\Models\TrackedKeyword;
use App\Models\UpworkJob;
use App\Models\UpworkJobDecision;
use App\Models\UpworkProposal;
use App\Models\UpworkRun;
use App\Services\Reporting\KeywordGapService;
use App\Services\Reporting\PerformanceService;
use App\Services\Reporting\PositionCheckService;
use App\Services\Retention\ProviderDataSweep;
use App\Services\Retention\ProviderRetention;
use App\Services\Semrush\SemrushClient;
use App\Services\Semrush\SemrushData;
use App\Services\Semrush\SemrushException;
use App\Services\Upwork\UpworkCapabilities;
use App\Services\Upwork\UpworkJobDiscoveryService;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/** Data of Upwork and Semrush is kept no longer than their terms allow, and nothing is collected until that works. */
class DataRetentionTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase, UpworkFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        config(['retention.default_mode' => 'preview']);
        $this->account->update(['website_url' => 'https://acorn.example', 'country' => 'Australia']);
    }

    private function removal(string $provider, array $more = [])
    {
        return $this->as('owner')->putJson("/admin/api/retention/$provider", ['mode' => 'delete', 'period' => $provider === 'upwork' ? 1 : 30, ...$more]);
    }

    /** The schedule: nobody is signed in. */
    private function hourly(): void
    {
        auth()->logout();
        $this->app['auth']->forgetGuards();
        $this->asPortalRole(fn () => DatabaseContext::forPlatform(fn () => app(ProviderDataSweep::class)->due()));
    }

    private function job(array $attributes = []): UpworkJob
    {
        return UpworkJob::query()->create(['upwork_job_id' => '~01'.uniqid(), 'title' => 'Secret job title', 'description' => 'Client text.', 'url' => 'https://www.upwork.com/jobs/~01x', 'track' => 'content', 'job_type' => 'hourly', 'client_country' => 'Australia', 'skills' => ['SEO'],
            'screening_questions' => ['Why you?'], 'raw' => ['id' => '123'], 'first_seen_at' => now(), 'status' => UpworkJobStatus::New, ...$attributes]);
    }

    private function proposal(UpworkJob $job, array $attributes = []): UpworkProposal
    {
        $proposal = $job->proposal()->create(['bid_type' => 'hourly', 'bid_amount' => 77, 'cover_letter' => 'Our own letter.', 'status' => UpworkProposalStatus::Sent, 'sent_at' => $job->first_seen_at, 'screening_answers' => [['question' => 'Why you?', 'answer' => 'Our own answer.']]]);
        $proposal->forceFill(['upwork_proposal_id' => 'p-1', 'upwork_state' => 'Hired', 'upwork_room_id' => 'room-1', 'created_at' => $job->first_seen_at, ...$attributes])->save();

        return $proposal;
    }

    private function semrush(): void
    {
        PlatformIntegration::query()->create(['provider' => PlatformIntegrationProvider::Semrush, 'status' => 'connected', 'credentials' => ['api_key' => 'test-key'], 'connected_at' => now()]);
    }

    private function import(string $csv, bool $semrush): void
    {
        $this->as('admin')->post($this->url("reporting/clients/{$this->account->id}/import"), ['file' => UploadedFile::fake()->createWithContent('k.csv', $csv), 'date' => now()->toDateString(), 'semrush' => $semrush ? '1' : '0'], ['Accept' => 'application/json'])->assertOk();
    }

    public function test_nothing_is_removed_or_collected_until_a_super_admin_switches_removal_on(): void
    {
        $this->semrush();
        $this->connectUpwork();
        config(['upwork.driver' => 'graphql', 'upwork.reads.messages' => true]);
        $job = $this->job(['first_seen_at' => now()->subDays(9)]);

        $this->hourly();

        $this->assertTrue($job->refresh()->exists);
        $run = RetentionRun::query()->where('provider', 'upwork')->sole();
        $this->assertSame(['preview', 1, ['jobs' => 1], null], [$run->mode, $run->total, $run->counts, $run->user_id]);
        $this->hourly();
        $this->assertSame(2, RetentionRun::query()->count(), 'While removal is off it counts once a day for each service.');

        // No reader starts, whoever asks, and nothing leaves the server.
        $this->assertStringContainsString('automatic removal', (string) app(UpworkJobDiscoveryService::class)->blockedReason());
        $this->assertStringContainsString('automatic removal', (string) app(UpworkCapabilities::class)->lockReason('messages'));
        $this->assertSame(0, app(PositionCheckService::class)->checkDue($this->space));
        try {
            app(SemrushClient::class)->overview('acorn.example', 'au');
            $this->fail('Semrush was read.');
        } catch (SemrushException $exception) {
            $this->assertSame(SemrushException::RETENTION, $exception->reason);
        }
        $this->as('admin')->postJson($this->url("reporting/clients/{$this->account->id}/semrush"))->assertJsonValidationErrors('semrush');
        Http::assertNothingSent();

        $this->removal('semrush')->assertOk()->assertJsonPath('data.services.1.blocked', null);
        $this->assertNull(app(SemrushClient::class)->blocked());
        $this->assertNotNull(ProviderRetention::blocked('upwork'), 'Each service has its own switch.');
    }

    public function test_collection_stops_when_removal_stops(): void
    {
        $this->removal('semrush')->assertOk();
        $this->assertNull(ProviderRetention::blocked('semrush'));
        $this->travel(5)->hours();
        $this->assertNull(ProviderRetention::blocked('semrush'));
        $this->travel(2)->hours();
        $this->assertStringContainsString('scheduler', (string) ProviderRetention::blocked('semrush'));
        $this->hourly();
        $this->assertNull(ProviderRetention::blocked('semrush'));
    }

    public function test_upwork_data_goes_after_a_day_and_our_own_work_stays(): void
    {
        $old = $this->job(['first_seen_at' => now()->subHours(23)]);
        $old->decisions()->create(['stage' => 'fit', 'outcome' => 'review', 'reason' => 'Says a lot about the client.', 'decided_at' => now()]);
        $fresh = $this->job();
        $kept = $this->job(['first_seen_at' => now()->subHours(23)]);
        $kept->decisions()->create(['stage' => 'fit', 'outcome' => 'accept', 'reason' => 'Says a lot about the client.', 'fit_score' => 90, 'decided_at' => now()]);
        $proposal = $this->proposal($kept);
        $newer = $this->proposal($this->job());
        UpworkRun::query()->create(['status' => 'completed', 'trigger' => 'manual', 'started_at' => now()->subHours(23), 'api_calls' => 3, 'errors' => [['type' => 'details_error', 'message' => 'x', 'context' => ['upwork_job_id' => '~0155', 'job' => 4]]]]);
        ActivityLog::query()->forceCreate(['action' => 'upwork.job_reviewed', 'source' => 'web', 'details' => ['job_title' => 'Secret job title', 'upwork_job_id' => '~0155', 'decision' => 'yes'], 'created_at' => now()->subHours(23)]);
        // The first answer about the older proposal came with it, not today.
        $proposal->forceFill(['upwork_read_at' => now()->subHours(23)])->save();
        $this->removal('upwork')->assertOk();

        $preview = $this->postJson('/admin/api/retention/upwork/preview')->assertOk()->json('data');
        $this->assertSame(['jobs' => 1, 'job_details' => 1, 'questions' => 1, 'proposal_states' => 1, 'runs' => 1, 'activity' => 1], $preview['counts']);
        $this->assertSame(4, UpworkJob::query()->count(), 'A preview changes nothing.');

        $this->postJson('/admin/api/retention/upwork/remove')->assertOk()->assertJsonPath('data.total', 6)->assertJsonPath('data.error', null);

        $this->assertNull(UpworkJob::query()->find($old->id));
        $this->assertSame('Secret job title', $fresh->refresh()->title);
        $kept->refresh();
        $this->assertSame([ProviderDataSweep::REMOVED, "removed-$kept->id", null, null, null, null, null], [$kept->title, $kept->upwork_job_id, $kept->description, $kept->url, $kept->raw, $kept->client_country, $kept->screening_questions]);
        $this->assertSame([null, null, 'accept'], [UpworkJobDecision::query()->where('upwork_job_id', $kept->id)->sole()->reason, $kept->decisions[0]->fit_score, $kept->decisions[0]->outcome->value]);
        $proposal->refresh();
        $this->assertSame(['Our own letter.', '77.00', '', 'Our own answer.', null, null, 'p-1'], [$proposal->cover_letter, $proposal->bid_amount, $proposal->screening_answers[0]['question'], $proposal->screening_answers[0]['answer'], $proposal->upwork_state, $proposal->upwork_room_id, $proposal->upwork_proposal_id]);
        $this->assertSame(['Hired', 'Why you?'], [$newer->refresh()->upwork_state, $newer->screening_answers[0]['question']]);
        $this->assertSame(['job' => 4], UpworkRun::query()->sole()->errors[0]['context']);
        $this->assertSame(['decision' => 'yes'], ActivityLog::query()->where('action', 'upwork.job_reviewed')->sole()->details);
        $this->assertSame(1, ActivityLog::query()->where('action', 'platform.provider_data_removed')->count());

        // The page still opens for a proposal whose job was emptied.
        $this->getJson("/admin/api/upwork/proposals/$proposal->id")->assertOk()->assertJsonPath('data.cover_letter', 'Our own letter.');
    }

    public function test_the_schedule_removes_upwork_data_without_a_signed_in_person(): void
    {
        $this->removal('upwork')->assertOk();
        $this->job(['first_seen_at' => now()->subHours(19)]);
        $this->hourly();
        $this->assertSame(1, UpworkJob::query()->count());
        $this->travel(2)->hours();
        $this->hourly();
        $this->assertSame(0, UpworkJob::query()->count(), 'It goes before the 24 hours are over.');
        $run = RetentionRun::query()->latest('id')->first();
        $this->assertSame(['delete', 1, null], [$run->mode, $run->total, $run->user_id]);
        $this->hourly();
        $this->assertSame($run->id, RetentionRun::query()->max('id'), 'An hour without anything to remove adds no line.');
    }

    public function test_upwork_data_never_gets_older_than_a_day(): void
    {
        $this->assertSame([24, null], [ProviderRetention::settings('upwork')['hours'], ProviderRetention::settings('upwork')['capped']]);
        $this->removal('upwork')->assertOk();
        // The question was read with the job, long before somebody wrote the proposal.
        $job = $this->job(['first_seen_at' => now()]);
        $this->travel(15)->hours();
        $proposal = $this->proposal($job, ['created_at' => now()]);
        $this->travel(4)->hours();
        $this->hourly();
        $this->assertSame('Why you?', $proposal->refresh()->screening_answers[0]['question']);
        // Removal runs every hour. Even when three runs are missed, everything goes in time.
        $this->travel(260)->minutes();
        $this->hourly();
        $this->assertSame(['', ProviderDataSweep::REMOVED], [$proposal->refresh()->screening_answers[0]['question'], $job->refresh()->title]);
    }

    public function test_a_longer_time_for_upwork_needs_the_written_permission_on_record(): void
    {
        $this->removal('upwork', ['period' => 30])->assertJsonValidationErrors('period');
        $this->removal('upwork', ['period' => 30, 'reference' => 'Letter of Upwork'])->assertJsonValidationErrors('granted_on');
        $this->removal('upwork', ['period' => 30, 'granted_on' => now()->toDateString()])->assertJsonValidationErrors('reference');
        $this->removal('upwork', ['period' => 30, 'reference' => 'Letter of Upwork', 'granted_on' => now()->addDays(2)->toDateString()])->assertJsonValidationErrors('granted_on');
        $this->assertSame(24, ProviderRetention::settings('upwork')['hours']);

        $permission = ['reference' => 'Letter of Upwork', 'granted_on' => now()->toDateString()];
        $this->removal('upwork', ['period' => 31, ...$permission])->assertJsonValidationErrors('period');
        $this->removal('upwork', ['period' => 30, ...$permission])->assertOk()->assertJsonPath('data.services.0.hours', 720)->assertJsonPath('data.services.0.capped', null)
            ->assertJsonPath('data.services.0.consent.reference', 'Letter of Upwork')->assertJsonPath('data.services.0.consent.date', now()->toDateString())->assertJsonPath('data.services.0.consent.ai', false);
        $this->job(['first_seen_at' => now()->subDays(29)]);
        $this->hourly();
        $this->assertSame(1, UpworkJob::query()->count());
        // Without the permission the long time is refused, and a day counts again.
        $this->removal('upwork', ['period' => 30])->assertJsonValidationErrors('period');
        $this->removal('upwork')->assertOk()->assertJsonPath('data.services.0.consent', null);
        $this->hourly();
        $this->assertSame(0, UpworkJob::query()->count());
    }

    /** @return array<string, array{0: ?array<string, mixed>}> */
    public static function incompletePermissions(): array
    {
        return ['none' => [null], 'no date' => [['reference' => 'A letter', 'date' => null, 'ai' => false]], 'no note' => [['reference' => '', 'date' => '2026-12-01', 'ai' => false]]];
    }

    #[DataProvider('incompletePermissions')]
    public function test_a_longer_time_saved_earlier_counts_as_a_day_until_there_is_a_permission(?array $consent): void
    {
        DB::table('application_settings')->insert(['key' => 'data_retention', 'encrypted_value' => json_encode(['upwork' => ['mode' => 'delete', 'hours' => 720, 'consent' => $consent, 'since' => now()->toISOString()]]), 'updated_at' => now()]);
        Cache::forget('data.retention');
        $this->as('owner')->getJson('/admin/api/retention')->assertOk()->assertJsonPath('data.services.0.hours', 24)->assertJsonPath('data.services.0.capped', 720)->assertJsonPath('data.services.0.consent', null);
        $this->job(['first_seen_at' => now()->subHours(23)]);
        $this->hourly();
        $this->assertSame(0, UpworkJob::query()->count());
    }

    public function test_new_upwork_records_keep_the_job_out_of_the_log(): void
    {
        $job = $this->job(['status' => UpworkJobStatus::Review]);
        $this->as('owner')->postJson("/admin/api/upwork/jobs/$job->id/review", ['decision' => 'no', 'approve' => false]);
        $this->assertStringNotContainsString('Secret job title', ActivityLog::query()->get()->toJson());
        $this->assertStringNotContainsString($job->upwork_job_id, ActivityLog::query()->get()->toJson());
    }

    public function test_semrush_figures_go_after_a_month_and_everything_else_stays(): void
    {
        $this->semrush();
        $this->import("keyword,position,volume\nown word,4,100\n", false);
        $keep = TrackedKeyword::query()->sole();
        app(PositionCheckService::class)->remember($this->account, ['keyword' => 'own word', 'volume' => 900, 'cpc' => 1.5, 'difficulty' => 30, 'intent' => 'commercial', 'url' => 'https://acorn.example/a', 'traffic_share' => 5.0]);
        $only = app(PositionCheckService::class)->remember($this->account, ['keyword' => 'semrush word', 'volume' => 50, 'cpc' => null, 'difficulty' => null, 'intent' => null]);
        $followed = app(PositionCheckService::class)->remember($this->account, ['keyword' => 'followed word', 'volume' => 70, 'cpc' => null, 'difficulty' => null, 'intent' => null]);
        $this->as('admin')->patchJson($this->url("reporting/clients/{$this->account->id}/keywords/$followed->id"), ['follow' => true]);
        $followed->refresh()->update(['is_tracked' => true]);
        KeywordPosition::query()->create(['workspace_id' => $this->space->id, 'tracked_keyword_id' => $only->id, 'date' => now()->toDateString(), 'position' => 9, 'source' => 'semrush']);
        ClientMetric::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'date' => now()->toDateString(), 'source' => 'semrush', 'metric' => 'estimated_traffic', 'value' => 10]);
        ClientMetric::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'date' => now()->toDateString(), 'source' => 'import', 'metric' => 'clicks', 'value' => 10]);
        DomainSnapshot::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'domain' => 'acorn.example', 'is_client' => true, 'month' => now()->startOfMonth()->toDateString(), 'database' => 'au', 'traffic' => 5]);
        $lead = $this->lead(['organic_traffic' => 500, 'organic_keywords' => 20, 'semrush_at' => now(), 'semrush_fields' => ['organic_traffic']]);
        LeadProposal::query()->create(['workspace_id' => $this->space->id, 'lead_id' => $lead->id, 'slug' => 'x', 'stage' => 'ready', 'content' => ['headline' => 'Ours'], 'semrush_snapshot' => ['source' => 'semrush', 'checked_at' => now()->toDateString(), 'traffic' => 500]]);
        $foreign = TrackedKeyword::query()->create(['workspace_id' => $this->other->id, 'client_id' => $this->foreign->id, 'keyword' => 'other', 'volume' => 5]);
        SemrushData::received($foreign, ['volume'])->save();
        $this->removal('semrush')->assertOk();

        $this->hourly();
        $this->assertSame([3, 1], [$this->account->trackedKeywords()->count(), DomainSnapshot::query()->count()], 'Nothing is a month old yet.');

        $this->travel(30)->days();
        $this->hourly();

        $keep->refresh();
        $this->assertSame([null, null, null, null, null, null], [$keep->volume, $keep->cpc, $keep->difficulty, $keep->intent, $keep->url, $keep->semrush_at]);
        $this->assertSame(['import', 4], [$keep->positions()->sole()->source, $keep->positions()->sole()->position]);
        $this->assertNull(TrackedKeyword::query()->find($only->id), 'Only Semrush named it and nobody chose it.');
        $this->assertSame([null, true], [$followed->refresh()->volume, $followed->is_tracked]);
        $this->assertSame(['import'], ClientMetric::query()->pluck('source')->all());
        $this->assertSame(0, DomainSnapshot::query()->count());
        $this->assertSame([null, 20, null], [$lead->refresh()->organic_traffic, $lead->organic_keywords, $lead->semrush_at]);
        $this->assertSame([null, 'Ours'], [LeadProposal::query()->sole()->semrush_snapshot, LeadProposal::query()->sole()->content['headline']]);
        $this->assertNull($foreign->refresh()->volume, 'Every workspace is covered.');
    }

    public function test_each_figure_has_its_own_date(): void
    {
        $this->semrush();
        Http::fake(['https://api.semrush.com/*' => Http::response("Keyword;rival.example;Search Volume;CPC;Keyword Difficulty Index\nboundary fence;3;400;1.20;20")]);
        $row = ['keyword' => 'boundary fence', 'volume' => 300, 'cpc' => null, 'difficulty' => null, 'intent' => null, 'url' => 'https://acorn.example/b'];
        $keyword = app(PositionCheckService::class)->remember($this->account, $row);
        $this->account->competitors()->create(['workspace_id' => $this->space->id, 'competitor_name' => 'Rival', 'competitor_domain' => 'rival.example', 'tier' => 'primary']);
        $this->removal('semrush')->assertOk();
        $this->travel(20)->days();
        $this->hourly();
        app(KeywordGapService::class)->find($this->account, $this->people['admin']);
        $this->travel(10)->days();
        $this->hourly();

        $keyword->refresh();
        $this->assertSame([400, null, ['rival.example' => 3]], [$keyword->volume, $keyword->url, $keyword->competitor_positions], 'Only the address was a month old.');
        $this->travel(20)->days();
        $this->hourly();
        $this->assertNull(TrackedKeyword::query()->find($keyword->id));
    }

    public function test_claude_gets_no_semrush_data_without_written_consent(): void
    {
        $this->import("keyword,position,volume,rival.example\nown word,4,100,2\n", false);
        $this->import("keyword,position,volume\nexported word,6,700\nown word,3,800\n", true);
        $this->assertSame(['semrush_file'], KeywordPosition::query()->whereRelation('keyword', 'keyword', 'exported word')->pluck('source')->all());
        $performance = app(PerformanceService::class);

        $this->assertSame([['exported word', 700, 6], ['own word', 800, 3]], $performance->dashboard($this->account)['keywords']->map(fn ($row) => [$row['keyword'], $row['volume'], $row['position']])->all(), 'People see it.');
        $this->assertSame([['own word', null, null]], $performance->dashboard($this->account, forAi: true)['keywords']->map(fn ($row) => [$row['keyword'], $row['volume'], $row['position']])->all());

        $this->removal('semrush', ['ai' => true])->assertJsonValidationErrors('reference');
        $this->removal('semrush', ['reference' => 'Email of Semrush of 3 March, in Drive', 'ai' => true, 'period' => 365])->assertOk()->assertJsonPath('data.services.1.consent.ai', true);
        $this->assertCount(2, $performance->dashboard($this->account, forAi: true)['keywords']);
        // Taking the consent away takes the longer period with it.
        $this->removal('semrush', ['period' => 365])->assertJsonValidationErrors('period');
        $this->removal('semrush')->assertOk()->assertJsonPath('data.services.1.consent', null);
        $this->assertCount(1, $performance->dashboard($this->account, forAi: true)['keywords']);
    }

    /** @return array<string, array{0: string, 1: int, 2: bool}> */
    public static function periods(): array
    {
        return ['Upwork, a day' => ['upwork', 1, true], 'Upwork, more' => ['upwork', 2, false], 'Semrush, a month' => ['semrush', 30, true], 'Semrush, more' => ['semrush', 31, false]];
    }

    #[DataProvider('periods')]
    public function test_nobody_can_keep_data_longer_than_the_limit(string $provider, int $period, bool $allowed): void
    {
        $answer = $this->removal($provider, ['period' => $period]);
        $allowed ? $answer->assertOk() : $answer->assertJsonValidationErrors('period');
        $this->assertSame($allowed ? 1 : 0, ActivityLog::query()->where('action', 'platform.retention_updated')->count());
    }

    public function test_only_a_super_admin_sees_or_changes_this(): void
    {
        foreach (['admin', 'team_leader', 'sales', 'writer', 'va', 'client'] as $role) {
            $this->as($role)->getJson('/admin/api/retention')->assertForbidden();
            $this->putJson('/admin/api/retention/upwork', ['mode' => 'delete', 'period' => 1])->assertForbidden();
            $this->postJson('/admin/api/retention/upwork/preview')->assertForbidden();
            $this->postJson('/admin/api/retention/semrush/remove')->assertForbidden();
        }
        $this->as('owner')->postJson('/admin/api/retention/semrush/remove')->assertForbidden();
        $this->getJson('/admin/api/retention')->assertOk()->assertJsonPath('data.services.0.mode', 'preview')->assertJsonPath('data.services.0.limit', 24)->assertJsonPath('data.services.0.hours', 24);
    }
}
