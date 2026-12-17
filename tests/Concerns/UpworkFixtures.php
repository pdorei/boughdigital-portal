<?php

namespace Tests\Concerns;

use App\Enums\IntegrationStatus;
use App\Enums\PlatformIntegrationProvider;
use App\Enums\UserRole;
use App\Models\PlatformIntegration;
use App\Models\UpworkRun;
use App\Models\User;
use App\Support\UpworkMcpToken;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

trait UpworkFixtures
{
    protected const CLAUDE_KEY = 'sk-ant-test-SECRET-claude-key-0123456789';

    protected const DISCOVERY_TOKEN = 'sk-ant-oat01-SECRET-discovery-routine-token';

    protected const APPLY_TOKEN = 'sk-ant-oat01-SECRET-apply-routine-token-xyz';

    protected const DISCOVERY_URL = 'https://api.anthropic.com/v1/claude_code/routines/trig_01DISCOVERYTASK0001/fire';

    protected const APPLY_URL = 'https://api.anthropic.com/v1/claude_code/routines/trig_01APPLYTASK00000001/fire';

    protected function superAdmin(): User
    {
        return User::factory()->create(['workspace_id' => null, 'role' => UserRole::SuperAdmin, 'is_active' => true]);
    }

    /**
     * Both Claude tasks set up, as Connections would save them.
     */
    protected function configureTasks(bool $discovery = true, bool $apply = true): PlatformIntegration
    {
        $credentials = array_filter(['discovery_token' => $discovery ? self::DISCOVERY_TOKEN : null, 'apply_token' => $apply ? self::APPLY_TOKEN : null]);
        $tasks = array_filter(['discovery' => $discovery ? ['fire_url' => self::DISCOVERY_URL] : null, 'apply' => $apply ? ['fire_url' => self::APPLY_URL] : null]);

        return PlatformIntegration::query()->updateOrCreate(['provider' => PlatformIntegrationProvider::Upwork->value], [
            'status' => IntegrationStatus::Connected,
            'credentials' => $credentials ?: null,
            'settings' => ['tasks' => $tasks],
            'connected_at' => now(),
        ]);
    }

    /**
     * Fakes the routine fire endpoint (and Claude's Messages API when texts
     * are given). Returns nothing; assert with Http::assertSent.
     */
    protected function fakeRoutines(int $status = 200, string ...$claudeTexts): void
    {
        $fire = $status === 200
            ? Http::response(['type' => 'routine_fire', 'claude_code_session_id' => 'session_01TEST', 'claude_code_session_url' => 'https://claude.ai/code/session_01TEST'])
            : Http::response(['type' => 'error', 'error' => ['type' => 'test_error', 'message' => 'refused in test']], $status);

        $sequence = Http::sequence();
        foreach ($claudeTexts as $text) {
            $sequence->push($this->claudeResponse($text));
        }

        Http::fake([
            'api.anthropic.com/v1/claude_code/routines/*' => $fire,
            'api.anthropic.com/v1/messages' => $sequence,
        ]);
    }

    protected function upworkMcpToken(?User $user = null): string
    {
        return ($user ?? $this->superAdmin())->createToken(UpworkMcpToken::NAME, [UpworkMcpToken::ABILITY])->plainTextToken;
    }

    /**
     * One JSON-RPC call to /mcp/upwork with a bearer token.
     *
     * @param  array<string, mixed>  $params
     */
    protected function upworkMcp(string $token, string $method, array $params = []): TestResponse
    {
        // Each call is a fresh request: no session or user carried over.
        $this->app['auth']->forgetGuards();

        $response = $this->withHeader('Authorization', "Bearer {$token}")->postJson('/mcp/upwork', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => $params,
        ]);
        $this->flushHeaders();

        // auth:sanctum made sanctum the default guard for this app instance;
        // a real next request starts fresh, so the test does too.
        $this->app['auth']->shouldUse('web');
        $this->app['auth']->forgetGuards();

        return $response;
    }

    /**
     * Calls a tool and returns [isError, structured content or error text].
     *
     * @param  array<string, mixed>  $arguments
     * @return array{0: bool, 1: mixed}
     */
    protected function upworkTool(string $token, string $tool, array $arguments): array
    {
        $result = $this->upworkMcp($token, 'tools/call', ['name' => $tool, 'arguments' => $arguments])->assertOk()->json('result');
        $text = $result['content'][0]['text'] ?? '';
        $isError = (bool) ($result['isError'] ?? false);

        return [$isError, $isError ? $text : ($result['structuredContent'] ?? json_decode($text, true))];
    }

    protected function openRun(): UpworkRun
    {
        return UpworkRun::query()->create(['status' => 'fired', 'trigger' => 'schedule', 'started_at' => now(), 'fired_at' => now()]);
    }

    /**
     * A job as the discovery task would send it to save_upwork_jobs.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function incomingJob(string $id, array $overrides = []): array
    {
        return array_replace([
            'upwork_job_id' => '~01'.$id,
            'title' => 'SEO content writer for SaaS blog',
            'url' => 'https://www.upwork.com/jobs/~01'.$id,
            'posted_at' => now()->subMinutes(10)->toIso8601String(),
            'keyword' => 'content writer',
            'description' => 'Ongoing SEO content writer needed for long-form articles.',
            'job_type' => 'hourly',
            'hourly_min' => 30,
            'hourly_max' => 50,
            'experience_level' => 'expert',
            'skills' => ['SEO'],
            'proposals_count' => 5,
            'client_country' => 'United States',
            'client_payment_verified' => true,
            'client_total_spent' => 20000,
            'screening_questions' => [],
            'raw' => ['ciphertext' => '~01'.$id],
        ], $overrides);
    }

    protected function connectClaude(float $cap = 50): PlatformIntegration
    {
        return PlatformIntegration::query()->create([
            'provider' => PlatformIntegrationProvider::Anthropic,
            'status' => IntegrationStatus::Connected,
            'credentials' => ['api_key' => self::CLAUDE_KEY],
            'settings' => ['model' => 'claude-sonnet-5-5', 'fit_model' => 'claude-haiku-5-5', 'monthly_cap_usd' => $cap],
            'connected_at' => now(),
        ]);
    }

    /**
     * A Claude Messages API response whose text is $text.
     *
     * @return array<string, mixed>
     */
    protected function claudeResponse(string $text, string $model = 'claude-haiku-5-5'): array
    {
        return [
            'id' => 'msg_test',
            'type' => 'message',
            'role' => 'assistant',
            'model' => $model,
            'content' => [['type' => 'text', 'text' => $text]],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 200],
        ];
    }

    protected function fakeClaude(string ...$texts): void
    {
        $sequence = Http::sequence();
        foreach ($texts as $text) {
            $sequence->push($this->claudeResponse($text));
        }

        Http::fake(['api.anthropic.com/*' => $sequence]);
    }

    protected function coverLetter(int $words = 180): string
    {
        return trim(str_repeat('Your content plan needs steady articles that answer real buyer questions. ', (int) ceil($words / 11)));
    }
}
