<?php

namespace Tests\Feature\Runtime;

use App\Contracts\RunsInWorkspace;
use App\Contracts\RunsOnPlatform;
use App\Jobs\Connectors\FetchMessageMedia;
use App\Jobs\Connectors\FindKeywordGap;
use App\Jobs\Connectors\FindLeads;
use App\Jobs\Connectors\ReadMailbox;
use App\Jobs\Connectors\ReadSearchFigures;
use App\Jobs\Connectors\ReadSemrush;
use App\Jobs\Connectors\ReadXeroLedger;
use App\Jobs\Connectors\ReadXeroPayments;
use App\Jobs\Connectors\RefreshIntegration;
use App\Jobs\Connectors\SyncTrackerSheets;
use App\Jobs\Connectors\TakeDomainSnapshots;
use App\Jobs\Delivery\GenerateContent;
use App\Jobs\Delivery\ScoreArticle;
use App\Jobs\Delivery\WriteStrategy;
use App\Jobs\Messaging\TriageMessage;
use App\Jobs\Money\DraftInvoiceReminders;
use App\Jobs\Money\DraftMonthlyInvoices;
use App\Jobs\Notifications\SendNotificationCopies;
use App\Jobs\People\CheckWriters;
use App\Jobs\People\PullUpdates;
use App\Jobs\Reporting\AskDueSurveys;
use App\Jobs\Reporting\CheckKeywordPositions;
use App\Jobs\Reporting\DraftKeywordReports;
use App\Jobs\Reporting\ReadSiteCrawl;
use App\Jobs\Sales\BuildProposal;
use App\Jobs\Sales\PrepareProposals;
use App\Jobs\Sales\SendDueOutreach;
use App\Jobs\Upwork\DiscoverUpworkJobs;
use App\Jobs\Upwork\ExpireUpworkItems;
use App\Jobs\Upwork\GenerateUpworkProposal;
use App\Jobs\Upwork\ReadUpworkActivity;
use App\Jobs\Upwork\ScoreUpworkJob;
use App\Models\Article;
use App\Models\Invoice;
use App\Models\OutboxMessage;
use App\Models\UserNotification;
use App\Services\Queue\QueueHealth;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

/** Runs jobs through the real database queue and the real worker command. */
class QueueTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        config(['queue.default' => 'database']);
    }

    private function work(): void
    {
        $this->asPortalRole(fn () => $this->artisan('queue:work', ['--queue' => implode(',', QueueHealth::names()), '--stop-when-empty' => true, '--tries' => 1, '--sleep' => 0])->run());
    }

    private function jobs(): array
    {
        return [
            new CheckWriters(1), new ScoreArticle(1, 1, 1), new GenerateContent(1, 1), new WriteStrategy(1, 1, 0), new TriageMessage(1, 1), new BuildProposal(1, 1), new SendDueOutreach(1), new DraftInvoiceReminders(1), new DraftKeywordReports(1), new ReadSiteCrawl(1, 1), new CheckKeywordPositions(1), new PullUpdates(1), new SendNotificationCopies(1, [1], 'x', null),
            new ReadMailbox(1), new ReadSemrush(1, 1, 1), new ReadXeroLedger(1), new DraftMonthlyInvoices(1), new AskDueSurveys(1), new PrepareProposals(1, 1, [1]), new FetchMessageMedia(1, 1), new ReadXeroPayments(1), new ReadSearchFigures(1), new SyncTrackerSheets(1), new TakeDomainSnapshots(1), new RefreshIntegration(1, 1), new FindLeads(1, 1, 'x', 1, 1), new FindKeywordGap(1, 1, 1),
            new DiscoverUpworkJobs, new ScoreUpworkJob(1), new GenerateUpworkProposal(1), new ExpireUpworkItems, new ReadUpworkActivity,
        ];
    }

    public function test_every_job_says_whose_data_it_uses_and_finishes_before_it_could_run_twice(): void
    {
        $classes = collect(Finder::create()->files()->in(app_path('Jobs'))->name('*.php'))->map(fn ($file) => 'App\\Jobs\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname()))
            ->reject(fn ($class) => (new \ReflectionClass($class))->isAbstract())->sort()->values()->all();
        $this->assertSame($classes, collect($this->jobs())->map(fn ($job) => $job::class)->sort()->values()->all(), 'Add the new job to this test.');
        foreach ($this->jobs() as $job) {
            $this->assertTrue($job instanceof RunsInWorkspace xor $job instanceof RunsOnPlatform, $job::class);
            $this->assertContains($job->queue ?? 'default', QueueHealth::names(), $job::class);
            foreach (['database', 'redis'] as $connection) {
                $this->assertLessThan(config("queue.connections.$connection.retry_after"), $job->timeout ?? 60, $job::class);
            }
            $supervisor = collect(config('horizon.defaults'))->first(fn ($row) => in_array($job->queue ?? 'default', $row['queue'], true));
            $this->assertNotNull($supervisor, 'No worker for '.$job::class);
            $this->assertGreaterThanOrEqual($job->timeout ?? 60, $supervisor['timeout'], $job::class);
        }
    }

    public function test_submitting_twice_checks_the_piece_once_and_moves_it_on(): void
    {
        $piece = $this->piece();
        $this->as('writer')->postJson($this->url("delivery/articles/$piece->id/actions/submit"))->assertOk()->assertJsonPath('data.stage', 'ai_check');
        ScoreArticle::dispatch($piece->workspace_id, $piece->id, $piece->refresh()->revision);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'ai')->count());
        $this->work();
        $this->assertSame('tl_edit', $piece->refresh()->stage->value);
        $this->assertSame([0, 0], [DB::table('jobs')->count(), DB::table('failed_jobs')->count()]);
        // Delivered a second time, as a queue may do: nothing moves.
        ScoreArticle::dispatch($piece->workspace_id, $piece->id, $piece->revision);
        $this->work();
        $this->assertSame(1, $piece->transitions()->where('to_stage', 'tl_edit')->count());
    }

    public function test_scheduled_steps_run_in_their_own_workspace_and_repeat_safely(): void
    {
        foreach ([[$this->space, $this->account], [$this->other, $this->foreign]] as [$workspace, $client]) {
            $client->contacts()->firstOrCreate(['email' => "pay@$client->slug.example"], ['name' => 'Pat']);
            Invoice::query()->create(['workspace_id' => $workspace->id, 'client_id' => $client->id, 'number' => 'T-1', 'issue_date' => now()->subDays(30)->toDateString(), 'due_date' => now()->subDays(8)->toDateString(), 'currency' => 'AUD', 'gst' => true, 'subtotal' => 100, 'gst_amount' => 10, 'total' => 110, 'rate_to_aud' => 1, 'status' => 'issued']);
        }
        foreach (range(1, 2) as $ignored) {
            foreach ([$this->space, $this->other] as $workspace) {
                DraftInvoiceReminders::dispatch($workspace->id);
                DraftInvoiceReminders::dispatch($workspace->id);
            }
            $this->assertSame(2, DB::table('jobs')->where('queue', 'reports')->count());
            $this->work();
        }
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertEqualsCanonicalizing([[$this->space->id, $this->account->id], [$this->other->id, $this->foreign->id]], OutboxMessage::query()->get()->map(fn ($m) => [$m->workspace_id, $m->client_id])->all());
    }

    public function test_work_for_a_deactivated_workspace_is_skipped(): void
    {
        DraftInvoiceReminders::dispatch($this->space->id);
        $this->space->update(['is_active' => false]);
        $this->work();
        $this->assertSame([0, 0, 0], [DB::table('jobs')->count(), DB::table('failed_jobs')->count(), OutboxMessage::query()->count()]);
    }

    public function test_a_failure_is_reported_once_and_can_be_tried_again(): void
    {
        FailsUntilFixed::$broken = true;
        FailsUntilFixed::dispatch($this->space->id);
        FailsUntilFixed::dispatch($this->space->id);
        FailsUntilFixed::dispatch($this->other->id);
        $this->work();
        foreach (['admin', 'owner'] as $role) {
            $this->assertSame(1, UserNotification::query()->where('workspace_id', $this->space->id)->where('user_id', $this->people[$role]->id)->where('event', 'queue.failed')->count(), $role);
        }
        $this->assertSame(0, UserNotification::query()->where('user_id', $this->people['writer']->id)->count());

        $this->as('admin')->getJson('/admin/api/queue')->assertForbidden();
        $health = $this->as('owner')->getJson('/admin/api/queue')->assertOk()->assertJsonPath('data.failed_total', 3)->assertJsonPath('data.processes.0.ok', true)->assertDontSee('secret-value');
        $this->assertSame('RuntimeException', $health->json('data.failed.0.reason'));
        FailsUntilFixed::$broken = false;
        [$first, $second] = array_column($health->json('data.failed'), 'id');
        $this->postJson("/admin/api/queue/failed/$first/retry")->assertOk()->assertJsonPath('data.failed_total', 2);
        $this->deleteJson("/admin/api/queue/failed/$second")->assertOk()->assertJsonPath('data.failed_total', 1);
        $this->postJson('/admin/api/queue/failed/'.fake()->uuid().'/retry')->assertNotFound();
        $this->work();
        $this->assertSame(1, FailsUntilFixed::$done);
    }

    public function test_a_job_inside_a_rolled_back_change_is_never_queued(): void
    {
        rescue(fn () => DB::transaction(function (): void {
            DraftKeywordReports::dispatch($this->space->id);
            throw new RuntimeException('undo');
        }), report: false);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_no_secret_is_stored_in_a_job(): void
    {
        Queue::connection('database')->push(new BuildProposal($this->space->id, 1));
        $payload = DB::table('jobs')->value('payload');
        $this->assertStringNotContainsString((string) config('app.key'), $payload);
        $this->assertSame(['workspace', null, $this->space->id], json_decode($payload, true)['databaseContext']);
        $this->assertSame(0, Article::query()->count());
    }
}

class FailsUntilFixed implements RunsInWorkspace, ShouldQueue
{
    use Queueable;

    public static bool $broken = true;

    public static int $done = 0;

    public function __construct(public int $workspace) {}

    public function workspaceId(): int
    {
        return $this->workspace;
    }

    public function handle(): void
    {
        self::$broken ? throw new RuntimeException('secret-value') : self::$done++;
    }
}
