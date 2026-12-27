<?php

namespace Tests\Feature\Upwork;

use App\Enums\UpworkJobStatus;
use App\Jobs\Upwork\GenerateUpworkProposal;
use App\Jobs\Upwork\ScoreUpworkJob;
use App\Models\AiRun;
use App\Models\UpworkJob;
use App\Models\UpworkProposal;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

/** Scoring when Claude cannot help: the job always reaches a person, with the reason. Claude is never really called. */
class UpworkScoringFailureTest extends TestCase
{
    use RefreshDatabase;
    use UpworkFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
    }

    private function newJob(): UpworkJob
    {
        return UpworkJob::query()->create([
            'upwork_job_id' => 'invented', 'title' => 'Invented job', 'description' => 'Invented text.', 'url' => 'https://www.upwork.com/jobs/~01x', 'track' => 'content', 'upwork_category_id' => $this->category('content')->id,
            'job_type' => 'hourly', 'hourly_min' => 30, 'hourly_max' => 50, 'client_payment_verified' => true, 'details_fetched_at' => now(), 'posted_at' => now(), 'first_seen_at' => now(), 'status' => UpworkJobStatus::New,
        ]);
    }

    private function score(UpworkJob $job): void
    {
        // The queue gives a platform job this context (AppServiceProvider).
        $this->asPortalRole(fn () => DatabaseContext::forPlatform(fn () => app()->call([new ScoreUpworkJob($job->id), 'handle'])));
    }

    private function goodScore(): string
    {
        return json_encode(['category_slug' => 'content', 'score' => 90, 'outcome' => 'accept', 'reason' => 'Clear scope.', 'sector' => 'Garden', 'deliverables' => ['2 articles'], 'ongoing' => true, 'red_flags' => []]);
    }

    /** @return array<string, array{\Closure(self): mixed, string}> */
    public static function failures(): array
    {
        $answer = fn (array $change) => fn (self $test) => Http::response([...$test->claudeResponse('{}'), ...$change]);

        return [
            'no answer in time' => [fn () => throw new ConnectionException('cURL error 28: timed out'), 'Could not reach the Claude API'],
            'key refused' => [fn () => Http::response(['error' => ['type' => 'authentication_error']], 401), 'does not accept the API key'],
            'cut short' => [$answer(['stop_reason' => 'max_tokens']), 'ran out of output tokens'],
            'declined' => [$answer(['stop_reason' => 'refusal']), 'declined'],
            'not JSON' => [$answer(['content' => [['type' => 'text', 'text' => 'Great job, apply!']]]), 'invalid JSON'],
            'no text at all' => [$answer(['content' => []]), 'invalid JSON'],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_failed_answer_sends_the_job_to_a_person_with_the_reason(\Closure $answer, string $reason): void
    {
        $this->connectClaude();
        Http::fake(['api.anthropic.com/*' => fn () => $answer($this)]);
        $job = $this->newJob();

        $this->score($job);

        $this->assertSame(UpworkJobStatus::Review, $job->refresh()->status);
        $this->assertStringContainsString($reason, $job->latestDecision->reason);
        $this->assertStringNotContainsString(self::CLAUDE_KEY, $job->latestDecision->reason);
        Queue::assertNotPushed(GenerateUpworkProposal::class);
        // Not scored twice.
        $this->score($job);
        $this->assertSame(1, $job->decisions()->count());
    }

    public function test_a_missing_key_and_a_reached_limit_make_no_call(): void
    {
        $job = $this->newJob();
        $this->score($job);
        $this->assertStringContainsString('Claude is not connected', $job->refresh()->latestDecision->reason);

        $this->connectClaude(cap: 0);
        $job->forceFill(['status' => UpworkJobStatus::New])->save();
        $this->score($job);
        $this->assertStringContainsString('spending cap', $job->refresh()->load('latestDecision')->latestDecision->reason);
        $this->assertSame(UpworkJobStatus::Review, $job->status);
        Http::assertNothingSent();
    }

    public function test_a_check_that_is_killed_leaves_the_job_with_a_person(): void
    {
        $job = $this->newJob();

        $this->asPortalRole(fn () => (new ScoreUpworkJob($job->id))->failed());
        $this->asPortalRole(fn () => (new ScoreUpworkJob($job->id))->failed());

        $this->assertSame(UpworkJobStatus::Review, $job->refresh()->status);
        $this->assertStringContainsString('stopped before it was finished', $job->latestDecision->reason);
        $this->assertSame(1, $job->decisions()->count());
    }

    // --- The one test with an invented job (upwork:try-claude) -----------------

    public function test_the_trial_shows_what_it_would_send_and_sends_nothing(): void
    {
        $this->connectClaude();

        $this->artisan('upwork:try-claude')->expectsOutputToContain('invented test job')->expectsOutputToContain('Nothing was sent')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(0, AiRun::query()->count());
    }

    public function test_the_trial_asks_first_and_saves_no_job(): void
    {
        $this->connectClaude();
        $this->fakeClaude($this->goodScore(), $this->coverLetter());

        $this->artisan('upwork:try-claude --live')->expectsConfirmation($this->question(), 'no')->assertSuccessful();
        Http::assertNothingSent();

        $this->artisan('upwork:try-claude --live')->expectsConfirmation($this->question(), 'yes')
            ->expectsOutputToContain('PASS. Score 90')->expectsOutputToContain('No job or proposal was saved')->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => str_contains(json_encode($request->data()), 'Sam Example'));
        $this->assertSame([0, 0, 2], [UpworkJob::query()->count(), UpworkProposal::query()->count(), AiRun::query()->where('purpose', 'upwork.trial')->count()]);
    }

    public function test_the_trial_fails_clearly_without_a_key_or_with_a_bad_answer(): void
    {
        $this->artisan('upwork:try-claude --live')->expectsConfirmation($this->question(), 'yes')->expectsOutputToContain('Claude is not connected')->assertFailed();

        $this->connectClaude();
        $this->fakeClaude('no JSON');
        $this->artisan('upwork:try-claude --live')->expectsConfirmation($this->question(), 'yes')->expectsOutputToContain('not in the expected form')->assertFailed();
        Http::assertSentCount(1);
    }

    /** The exact question, which holds the estimated cost. */
    private function question(): string
    {
        Artisan::call('upwork:try-claude');
        preg_match('/at most about (\$\d+\.\d\d)/', Artisan::output(), $match);

        return "This asks Claude 2 questions about an invented job and costs at most about {$match[1]}. Go on?";
    }
}
