<?php

namespace Tests\Feature\Upwork;

use App\Enums\UpworkJobStatus;
use App\Enums\UpworkProposalStatus;
use App\Jobs\Upwork\CatchUpUpworkJobs;
use App\Jobs\Upwork\ExpireUpworkItems;
use App\Models\UpworkJob;
use App\Models\UpworkProposal;
use App\Models\User;
use App\Services\Upwork\UpworkSettingsService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

class UpworkSubmissionTest extends TestCase
{
    use RefreshDatabase;
    use UpworkFixtures;

    private User $admin;

    private string $mcpToken;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Log::listen(function ($event): void {
            $this->logged[] = $event->message.' '.json_encode($event->context);
        });

        $this->configureTasks();
        $this->admin = $this->superAdmin();
        $this->mcpToken = $this->upworkMcpToken();
        $this->submitVia(true);
    }

    private function submitVia(bool $on): void
    {
        app(UpworkSettingsService::class)->update(['submit_via_claude' => $on], $this->admin);
    }

    private function approved(string $id = 'apply', UpworkProposalStatus $status = UpworkProposalStatus::Approved): UpworkProposal
    {
        $job = UpworkJob::query()->create([
            'upwork_job_id' => '~01'.$id, 'title' => 'SEO writer '.$id, 'url' => 'https://www.upwork.com/jobs/~01'.$id, 'track' => 'content',
            'job_type' => 'hourly', 'hourly_max' => 40, 'duration' => '1 to 3 months', 'first_seen_at' => now(), 'posted_at' => now(),
            'status' => UpworkJobStatus::Accepted, 'raw' => ['connects_required' => 16],
        ]);

        return UpworkProposal::query()->create([
            'upwork_job_id' => $job->id, 'bid_type' => 'hourly', 'bid_amount' => 35, 'cover_letter' => 'Exactly this letter.',
            'screening_answers' => [['question' => 'Your niche?', 'answer' => 'B2B SaaS']],
            'status' => $status, 'expires_at' => now()->addDay(),
        ]);
    }

    private function apply(UpworkProposal $proposal, array $body = ['confirmed' => true]): TestResponse
    {
        return $this->actingAs($this->admin)->postJson("/admin/api/upwork/proposals/{$proposal->id}/submit", $body);
    }

    /**
     * The submit token from the last apply fire, as Claude received it.
     */
    private function firedToken(UpworkProposal $proposal): string
    {
        $request = collect(Http::recorded())->map(fn ($pair) => $pair[0])->last(fn (Request $request) => $request->url() === self::APPLY_URL);
        $this->assertNotNull($request, 'The apply task was fired.');
        $this->assertMatchesRegularExpression("/^proposal_id={$proposal->id} submit_token=([A-Za-z0-9]{48})$/", $request->data()['text']);

        return substr($request->data()['text'], -48);
    }

    private function applyFires(): int
    {
        return collect(Http::recorded())->filter(fn ($pair) => $pair[0]->url() === self::APPLY_URL)->count();
    }

    private function report(UpworkProposal $proposal, string $token, string $outcome, array $details = []): array
    {
        return $this->upworkTool($this->mcpToken, 'report_proposal_submission', [
            'proposal_id' => $proposal->id, 'submit_token' => $token, 'outcome' => $outcome, 'details' => $details,
        ]);
    }

    private function assertNoTokenLeaked(string ...$tokens): void
    {
        $haystack = implode("\n", $this->logged).DB::table('activity_log')->get()->toJson().UpworkProposal::query()->get()->toJson();

        foreach ([...$tokens, self::APPLY_TOKEN, self::DISCOVERY_TOKEN, $this->mcpToken] as $token) {
            $this->assertStringNotContainsString($token, $haystack);
        }
    }

    public function test_apply_is_off_by_default_and_needs_confirmation(): void
    {
        $this->fakeRoutines();
        $this->submitVia(false);
        $proposal = $this->approved();

        $this->actingAs($this->admin)->getJson("/admin/api/upwork/proposals/{$proposal->id}")
            ->assertOk()->assertJsonPath('apply.enabled', false)->assertJsonPath('apply.freelancer_name', 'Robert Reeve');
        $this->apply($proposal)->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->submitVia(true);
        $this->apply($proposal, [])->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $this->apply($proposal, ['confirmed' => false])->assertUnprocessable()->assertJsonValidationErrors('confirmed');

        $this->assertSame(0, $this->applyFires());
        $this->assertSame(UpworkProposalStatus::Approved, $proposal->refresh()->status);
    }

    public function test_a_confirmed_apply_is_submitted_and_reported_as_sent(): void
    {
        $this->fakeRoutines();
        app(UpworkSettingsService::class)->update(['bidding' => ['connects_balance' => 100]], $this->admin);
        $proposal = $this->approved();

        $this->apply($proposal)->assertOk()
            ->assertJsonPath('data.status', 'submitting')
            ->assertJsonPath('data.submission.claude_session_url', 'https://claude.ai/code/session_01TEST');

        $token = $this->firedToken($proposal);
        $proposal->refresh();
        $this->assertSame(UpworkProposalStatus::Submitting, $proposal->status);
        $this->assertSame(hash('sha256', $token), $proposal->submit_token_hash);
        $this->assertTrue($proposal->submit_token_expires_at->between(now()->addMinutes(19), now()->addMinutes(21)));
        Http::assertSent(fn (Request $request) => $request->url() === self::APPLY_URL && $request->hasHeader('Authorization', 'Bearer '.self::APPLY_TOKEN));

        // A wrong token learns nothing.
        [$error, $message] = $this->upworkTool($this->mcpToken, 'get_proposal_for_submission', ['proposal_id' => $proposal->id, 'submit_token' => str_repeat('x', 48)]);
        $this->assertTrue($error);
        $this->assertStringContainsString('not valid', $message);

        [$error, $payload] = $this->upworkTool($this->mcpToken, 'get_proposal_for_submission', ['proposal_id' => $proposal->id, 'submit_token' => $token]);
        $this->assertFalse($error);
        $this->assertSame('Exactly this letter.', $payload['cover_letter']);
        $this->assertSame('freelancer', $payload['apply_as']);
        $this->assertSame('Robert Reeve', $payload['freelancer_name']);
        $this->assertFalse($payload['boost']);
        $this->assertSame('hourly', $payload['bid_type']);
        $this->assertEquals(35, $payload['bid_amount']);
        $this->assertSame('1 to 3 months', $payload['project_duration']);
        $this->assertSame('https://www.upwork.com/jobs/~01apply', $payload['job']['url']);
        $this->assertSame([['question' => 'Your niche?', 'answer' => 'B2B SaaS']], $payload['screening_answers']);

        [$error, $result] = $this->report($proposal, $token, 'sent', ['upwork_proposal_id' => '1234567890', 'connects_spent' => 16, 'preview_bid' => 35, 'preview_connects' => 16]);
        $this->assertFalse($error, is_string($result) ? $result : '');

        $proposal->refresh();
        $this->assertSame(UpworkProposalStatus::Sent, $proposal->status);
        $this->assertSame(16, $proposal->connects_spent);
        $this->assertSame('1234567890', $proposal->upwork_proposal_id);
        $this->assertNotNull($proposal->submit_token_used_at);
        $this->assertSame(UpworkJobStatus::ProposalSent, $proposal->job->status);
        $this->assertSame(84, app(UpworkSettingsService::class)->get('bidding.connects_balance'));
        $this->assertSame('report_proposal_submission', collect($proposal->call_log)->last()['tool']);

        // Single use: the same token cannot read or report again.
        [$error] = $this->report($proposal, $token, 'failed');
        $this->assertTrue($error);
        [$error] = $this->upworkTool($this->mcpToken, 'get_proposal_for_submission', ['proposal_id' => $proposal->id, 'submit_token' => $token]);
        $this->assertTrue($error);

        $this->assertDatabaseHas('activity_log', ['action' => 'upwork.proposal_submit_started']);
        $this->assertDatabaseHas('activity_log', ['action' => 'upwork.proposal_submission_reported']);
        $this->assertStringNotContainsString('submit_token_hash', $this->actingAs($this->admin)->getJson("/admin/api/upwork/proposals/{$proposal->id}")->getContent());
        $this->assertNoTokenLeaked($token);
    }

    public function test_needs_confirmation_is_settled_by_robert(): void
    {
        $this->fakeRoutines();
        $first = $this->approved('first');
        $this->apply($first)->assertOk();
        $this->report($first, $this->firedToken($first), 'needs_confirmation', ['error_message' => 'Upwork asked for a final check.']);

        $first->refresh();
        $this->assertSame(UpworkProposalStatus::NeedsConfirmation, $first->status);
        $this->assertNotNull($first->submit_token_used_at);
        $this->assertSame('Upwork asked for a final check.', $first->submission_error);
        // Apply is not offered again until Robert has checked Upwork.
        $this->apply($first)->assertUnprocessable();

        $this->actingAs($this->admin)->postJson("/admin/api/upwork/proposals/{$first->id}/sent", ['connects_spent' => 12])
            ->assertOk()->assertJsonPath('data.status', 'sent');
        $this->assertSame($this->admin->id, $first->refresh()->submission_checked_by);
        $this->assertSame(12, $first->connects_spent);

        $second = $this->approved('second');
        $this->apply($second)->assertOk();
        $this->report($second, $this->firedToken($second), 'needs_confirmation');
        $this->actingAs($this->admin)->postJson("/admin/api/upwork/proposals/{$second->id}/not-sent")
            ->assertOk()->assertJsonPath('data.status', 'failed');
        $this->assertNotNull($second->refresh()->submission_checked_at);
    }

    public function test_a_failed_submission_can_be_retried_with_a_new_token(): void
    {
        $this->fakeRoutines();
        $proposal = $this->approved();
        $this->apply($proposal)->assertOk();
        $oldToken = $this->firedToken($proposal);
        $this->report($proposal, $oldToken, 'failed', ['error_message' => 'Job is no longer available.']);

        $this->assertSame(UpworkProposalStatus::Failed, $proposal->refresh()->status);
        $this->assertSame('Job is no longer available.', $proposal->submission_error);

        $this->apply($proposal)->assertOk()->assertJsonPath('data.status', 'submitting');
        $newToken = $this->firedToken($proposal);
        $this->assertNotSame($oldToken, $newToken);
        $this->assertSame(2, $this->applyFires());

        [$error] = $this->upworkTool($this->mcpToken, 'get_proposal_for_submission', ['proposal_id' => $proposal->id, 'submit_token' => $oldToken]);
        $this->assertTrue($error);
        [$error] = $this->upworkTool($this->mcpToken, 'get_proposal_for_submission', ['proposal_id' => $proposal->id, 'submit_token' => $newToken]);
        $this->assertFalse($error);
    }

    public function test_no_report_in_20_minutes_makes_the_result_unknown(): void
    {
        $this->fakeRoutines();
        $proposal = $this->approved();
        $this->apply($proposal)->assertOk();
        $token = $this->firedToken($proposal);

        $this->travel(21)->minutes();
        // The proposal page settles stale submissions when it is opened.
        $this->actingAs($this->admin)->getJson("/admin/api/upwork/proposals/{$proposal->id}")
            ->assertOk()->assertJsonPath('data.status', 'submission_unknown');

        // The token can no longer read the proposal, and retry is blocked.
        [$error] = $this->upworkTool($this->mcpToken, 'get_proposal_for_submission', ['proposal_id' => $proposal->id, 'submit_token' => $token]);
        $this->assertTrue($error);
        $this->apply($proposal)->assertUnprocessable();
        $this->assertSame(1, $this->applyFires());

        // A late report is still accepted (within two hours of the start).
        [$error] = $this->report($proposal, $token, 'sent', ['connects_spent' => 16]);
        $this->assertFalse($error);
        $this->assertSame(UpworkProposalStatus::Sent, $proposal->refresh()->status);
    }

    public function test_unknown_can_be_marked_not_sent_and_then_retried(): void
    {
        $this->fakeRoutines();
        $proposal = $this->approved();
        $this->apply($proposal)->assertOk();
        $this->travel(21)->minutes();
        $this->tickScheduler();
        $this->assertSame(UpworkProposalStatus::SubmissionUnknown, $proposal->refresh()->status);

        $this->actingAs($this->admin)->postJson("/admin/api/upwork/proposals/{$proposal->id}/not-sent")->assertOk();
        $this->apply($proposal)->assertOk()->assertJsonPath('data.status', 'submitting');
        $this->assertSame(2, $this->applyFires());
    }

    public function test_only_one_proposal_is_submitting_at_a_time(): void
    {
        $this->fakeRoutines();
        $first = $this->approved('one');
        $second = $this->approved('two');

        $this->apply($first)->assertOk();
        $this->apply($second)->assertUnprocessable()->assertJsonPath('errors.status.0', 'Another proposal is being submitted. Wait for its result first.');

        $this->assertSame(1, $this->applyFires());
        $this->assertSame(UpworkProposalStatus::Approved, $second->refresh()->status);
    }

    public function test_a_refused_fire_reverts_the_proposal(): void
    {
        $this->fakeRoutines(403);
        $proposal = $this->approved();

        $this->apply($proposal)->assertUnprocessable()->assertJsonValidationErrors('status');

        $proposal->refresh();
        $this->assertSame(UpworkProposalStatus::Approved, $proposal->status);
        $this->assertNull($proposal->submit_token_hash);
        $this->assertStringContainsString('HTTP 403', $proposal->submission_error);
    }

    public function test_a_server_error_keeps_the_proposal_submitting(): void
    {
        $this->fakeRoutines(500);
        $proposal = $this->approved();

        $this->apply($proposal)->assertOk()->assertJsonPath('data.status', 'submitting');

        $proposal->refresh();
        $this->assertSame(UpworkProposalStatus::Submitting, $proposal->status);
        $this->assertNotNull($proposal->submit_token_hash);
        $this->assertStringContainsString('may or may not have started', $proposal->submission_error);
    }

    public function test_the_connects_cap_blocks_apply(): void
    {
        $this->fakeRoutines();
        app(UpworkSettingsService::class)->update(['bidding' => ['connects_balance' => 5, 'connects_balance_floor' => 20]], $this->admin);
        $proposal = $this->approved();

        $this->apply($proposal)->assertUnprocessable()->assertJsonPath('errors.status.0', 'The Connects balance (5) is below the floor (20).');
        $this->assertSame(0, $this->applyFires());
    }

    public function test_nothing_but_the_apply_confirmation_fires_the_apply_task(): void
    {
        // Code: the apply task is fired in one place only.
        $sites = [];
        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            if (str_contains($file->getContents(), 'fire(UpworkClaudeTask::Apply')) {
                $sites[] = $file->getRelativePathname();
            }
        }
        $this->assertSame(['Services/Upwork/UpworkSubmissionService.php'], $sites);

        // Behaviour: scheduler, catch-up and expiry never fire it, even with
        // approved proposals waiting and automation on.
        $this->fakeRoutines();
        app(UpworkSettingsService::class)->update(['automation_enabled' => true], $this->admin);
        $this->approved('waiting');
        $this->approved('failed', UpworkProposalStatus::Failed);

        $this->tickScheduler();
        app()->call([new CatchUpUpworkJobs, 'handle']);
        app()->call([new ExpireUpworkItems, 'handle']);

        Http::assertNotSent(fn (Request $request) => $request->url() === self::APPLY_URL);
    }

    private function tickScheduler(): void
    {
        collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'upwork:discover')->run($this->app);
    }
}
