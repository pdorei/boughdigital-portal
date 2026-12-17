<?php

namespace Tests\Feature\Upwork;

use App\Enums\UpworkJobStatus;
use App\Enums\UpworkRunStatus;
use App\Enums\UserRole;
use App\Jobs\Upwork\ScoreUpworkJob;
use App\Models\UpworkJob;
use App\Models\UpworkRun;
use App\Models\User;
use App\Models\Workspace;
use App\Support\UpworkMcpToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\UpworkFixtures;
use Tests\TestCase;

class UpworkMcpEndpointTest extends TestCase
{
    use RefreshDatabase;
    use UpworkFixtures;

    private const TOOLS = ['get_upwork_discovery_plan', 'save_upwork_jobs', 'finish_upwork_run', 'get_proposal_for_submission', 'report_proposal_submission'];

    public function test_a_super_admin_upwork_token_sees_exactly_the_five_tools(): void
    {
        $names = collect($this->upworkMcp($this->upworkMcpToken(), 'tools/list')->assertOk()->json('result.tools'))->pluck('name')->sort()->values()->all();

        $this->assertSame(collect(self::TOOLS)->sort()->values()->all(), $names);
    }

    public function test_other_tokens_and_users_are_refused(): void
    {
        $superAdmin = $this->superAdmin();
        $workspace = Workspace::query()->create(['name' => 'Bough Digital', 'slug' => 'bough']);
        $workspaceAdmin = User::factory()->create(['workspace_id' => $workspace->id, 'role' => UserRole::Admin]);
        $inactive = User::factory()->create(['workspace_id' => null, 'role' => UserRole::SuperAdmin, 'is_active' => false]);

        $refused = [
            'super admin, wildcard token' => $superAdmin->createToken('general')->plainTextToken,
            'super admin, other ability' => $superAdmin->createToken('other', ['workspace-mcp'])->plainTextToken,
            'super admin, extra ability' => $superAdmin->createToken('mixed', [UpworkMcpToken::ABILITY, 'workspace-mcp'])->plainTextToken,
            'workspace admin with the ability' => $workspaceAdmin->createToken('x', [UpworkMcpToken::ABILITY])->plainTextToken,
            'inactive super admin' => $inactive->createToken('x', [UpworkMcpToken::ABILITY])->plainTextToken,
        ];

        foreach ($refused as $case => $token) {
            $this->assertSame(403, $this->upworkMcp($token, 'tools/list')->status(), $case);
        }

        $this->app['auth']->forgetGuards();
        $this->postJson('/mcp/upwork', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
    }

    public function test_an_upwork_token_is_refused_on_the_workspace_endpoints(): void
    {
        $workspace = Workspace::query()->create(['name' => 'Bough Digital', 'slug' => 'bough']);
        $admin = User::factory()->create(['workspace_id' => $workspace->id, 'role' => UserRole::Admin]);
        $upworkToken = $admin->createToken('x', [UpworkMcpToken::ABILITY])->plainTextToken;
        $normalToken = $admin->createToken('normal')->plainTextToken;
        $body = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];

        $this->withHeader('Authorization', "Bearer {$upworkToken}")->postJson('/mcp/bough', $body)->assertForbidden();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        // The workspace endpoint still works with a normal token.
        $this->withHeader('Authorization', "Bearer {$normalToken}")->postJson('/mcp/bough', $body)->assertOk();
        $this->flushHeaders();
    }

    public function test_an_upwork_token_does_not_authenticate_the_portal_api(): void
    {
        Workspace::query()->create(['name' => 'Bough Digital', 'slug' => 'bough']);
        $token = $this->upworkMcpToken();

        // The portal API is session-only: a bearer token never authenticates it.
        $this->withHeader('Authorization', "Bearer {$token}")->getJson('/bough/api/clients')->assertUnauthorized();
        $this->withHeader('Authorization', "Bearer {$token}")->getJson('/admin/api/upwork/overview')->assertUnauthorized();
    }

    public function test_mcp_upwork_is_never_treated_as_a_workspace(): void
    {
        // Even a workspace with that slug (created around validation) cannot take the route.
        $workspace = Workspace::query()->create(['name' => 'Sneaky', 'slug' => 'upwork']);
        $admin = User::factory()->create(['workspace_id' => $workspace->id, 'role' => UserRole::Admin]);

        $this->upworkMcp($admin->createToken('normal')->plainTextToken, 'tools/list')->assertForbidden();
        $this->upworkMcp($this->upworkMcpToken(), 'tools/list')->assertOk();
    }

    public function test_reserved_slugs_fail_workspace_validation(): void
    {
        $admin = $this->superAdmin();

        foreach (['upwork', 'admin', 'superadmin', 'platform', 'mcp'] as $slug) {
            $this->actingAs($admin)->postJson('/admin/api/workspaces', ['name' => 'Test '.$slug, 'slug' => $slug])
                ->assertUnprocessable()->assertJsonValidationErrors('slug');
        }

        $this->assertDatabaseMissing('workspaces', ['slug' => 'upwork']);
    }

    public function test_the_plan_lists_keywords_filters_and_seen_jobs_for_an_open_run_only(): void
    {
        $token = $this->upworkMcpToken();
        $run = $this->openRun();
        UpworkJob::query()->create([
            'upwork_job_id' => '~01seen', 'title' => 'Seen', 'url' => 'https://www.upwork.com/jobs/~01seen', 'track' => 'content',
            'job_type' => 'hourly', 'first_seen_at' => now()->subDay(), 'status' => UpworkJobStatus::Skipped,
        ]);

        [$error, $plan] = $this->upworkTool($token, 'get_upwork_discovery_plan', ['run_id' => $run->id]);

        $this->assertFalse($error);
        $this->assertContains('content writer', $plan['keywords']['content']);
        $this->assertSame(['a', 'b', 'c'], array_keys($plan['searches']));
        $this->assertSame(90, $plan['max_job_age_minutes']);
        $this->assertSame(['~01seen'], $plan['seen_job_ids']);
        $this->assertSame('get_upwork_discovery_plan', $run->refresh()->call_log[0]['tool']);

        $run->update(['status' => UpworkRunStatus::Completed]);
        [$error, $message] = $this->upworkTool($token, 'get_upwork_discovery_plan', ['run_id' => $run->id]);
        $this->assertTrue($error);
        $this->assertStringContainsString('not open', $message);

        [$error] = $this->upworkTool($token, 'get_upwork_discovery_plan', ['run_id' => 999999]);
        $this->assertTrue($error);
    }

    public function test_saving_jobs_validates_dedupes_and_ignores_incoming_status_and_score(): void
    {
        Queue::fake();
        $token = $this->upworkMcpToken();
        $run = $this->openRun();

        [$error, $result] = $this->upworkTool($token, 'save_upwork_jobs', ['run_id' => $run->id, 'jobs' => [
            $this->incomingJob('one', ['status' => 'accepted', 'score' => 99, 'client_payment_verified' => null]),
            $this->incomingJob('one'),
            $this->incomingJob('two'),
            ['title' => 'No id or url'],
            $this->incomingJob('old', ['posted_at' => now()->subHours(5)->toIso8601String()]),
            $this->incomingJob('elsewhere', ['url' => 'https://example.com/jobs/1']),
            $this->incomingJob('cheap', ['hourly_min' => 5, 'hourly_max' => 8, 'client_country' => 'India']),
            'not an object',
        ]]);

        $this->assertFalse($error);
        $this->assertSame(['received' => 8, 'new' => 2, 'duplicates' => 1, 'rejected' => 5], array_intersect_key($result, array_flip(['received', 'new', 'duplicates', 'rejected'])));
        $reasons = collect($result['rejections'])->keyBy('index');
        $this->assertStringContainsString('upwork job id', strtolower(implode(' ', $reasons[3]['reasons'])));
        $this->assertStringContainsString('90 minutes', $reasons[4]['reasons'][0]);
        $this->assertStringContainsString('url', strtolower(implode(' ', $reasons[5]['reasons'])));
        $this->assertStringContainsString('none of the enabled searches', $reasons[6]['reasons'][0]);

        $one = UpworkJob::query()->where('upwork_job_id', '~01one')->firstOrFail();
        $this->assertSame(UpworkJobStatus::New, $one->status);
        $this->assertNull($one->client_payment_verified);
        $this->assertSame('content', $one->track->value);
        $this->assertSame($run->id, $one->upwork_run_id);
        $this->assertNotNull($one->details_fetched_at);
        $this->assertArrayNotHasKey('score', $one->raw ?? []);
        Queue::assertPushed(ScoreUpworkJob::class, 2);

        // The same jobs again in a later call are duplicates, not new.
        [, $again] = $this->upworkTool($token, 'save_upwork_jobs', ['run_id' => $run->id, 'jobs' => [$this->incomingJob('one'), $this->incomingJob('two')]]);
        $this->assertSame(0, $again['new']);
        $this->assertSame(2, $again['duplicates']);

        $run->refresh();
        $this->assertSame(2, $run->jobs_new);
        $this->assertSame(['save_upwork_jobs', 'save_upwork_jobs'], array_column($run->call_log, 'tool'));
        $this->assertStringNotContainsString($token, json_encode($run->call_log));
    }

    public function test_more_than_100_jobs_in_one_call_is_refused(): void
    {
        $run = $this->openRun();
        $jobs = array_map(fn ($i) => $this->incomingJob("bulk{$i}"), range(1, 101));

        [$error, $message] = $this->upworkTool($this->upworkMcpToken(), 'save_upwork_jobs', ['run_id' => $run->id, 'jobs' => $jobs]);

        $this->assertTrue($error);
        $this->assertStringContainsString('at most 100', $message);
        $this->assertDatabaseCount('upwork_jobs', 0);
    }

    public function test_unknown_payment_status_goes_to_review_never_skip(): void
    {
        $this->fakeRoutines(200, json_encode([
            'score' => 90, 'outcome' => 'accept', 'reason' => 'Great fit.', 'sector' => 'SaaS',
            'deliverables' => ['Articles'], 'ongoing' => true, 'red_flags' => [],
        ]));
        $this->connectClaude();
        $run = $this->openRun();

        $incoming = $this->incomingJob('unknownpay');
        unset($incoming['client_payment_verified']);
        $this->upworkTool($this->upworkMcpToken(), 'save_upwork_jobs', ['run_id' => $run->id, 'jobs' => [$incoming]]);

        $job = UpworkJob::query()->firstOrFail();
        $this->assertNull($job->client_payment_verified);
        $this->assertSame(UpworkJobStatus::Review, $job->status);
    }

    public function test_finishing_a_run_closes_it_and_later_calls_are_refused(): void
    {
        $token = $this->upworkMcpToken();
        $run = $this->openRun();

        [$error, $result] = $this->upworkTool($token, 'finish_upwork_run', [
            'run_id' => $run->id, 'status' => 'rate_limited', 'summary' => '3 keywords searched, then Upwork rate limit',
            'errors' => [['type' => 'rate_limit', 'message' => 'Upwork said: too many requests']],
        ]);

        $this->assertFalse($error);
        $this->assertSame('rate_limited', $result['status']);
        $run->refresh();
        $this->assertSame(UpworkRunStatus::RateLimited, $run->status);
        $this->assertNotNull($run->finished_at);
        $this->assertSame('3 keywords searched, then Upwork rate limit', $run->summary);
        $this->assertSame('rate_limit', $run->errors[0]['type']);

        [$error] = $this->upworkTool($token, 'finish_upwork_run', ['run_id' => $run->id, 'status' => 'completed', 'summary' => 'again']);
        $this->assertTrue($error);
        [$error] = $this->upworkTool($token, 'save_upwork_jobs', ['run_id' => $run->id, 'jobs' => [$this->incomingJob('late')]]);
        $this->assertTrue($error);
        $this->assertDatabaseCount('upwork_jobs', 0);

        [$error, $message] = $this->upworkTool($token, 'finish_upwork_run', ['run_id' => $this->openRun()->id, 'status' => 'fired', 'summary' => 'x']);
        $this->assertTrue($error);
        $this->assertStringContainsString('status', strtolower($message));
        $this->assertSame(UpworkRunStatus::Fired, UpworkRun::query()->latest('id')->first()->status);
    }
}
