<?php

namespace App\Http\Controllers\Admin\Api;

use App\Enums\PlatformIntegrationProvider;
use App\Enums\UpworkClaudeTask;
use App\Http\Controllers\Controller;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Upwork\UpworkMcpTokenService;
use App\Services\Upwork\UpworkTaskInstructions;
use App\Services\Upwork\UpworkTaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin > Connections. Responses carry configured flags only: the Claude API
 * key, the task tokens and stored MCP tokens never leave the backend. A new
 * Upwork MCP token is returned once, in the response that creates it.
 */
class PlatformConnectionController extends Controller
{
    public function __construct(
        private PlatformIntegrationService $integrations,
        private UpworkTaskService $tasks,
        private UpworkMcpTokenService $mcpTokens,
        private UpworkTaskInstructions $instructions,
    ) {}

    public function index(): JsonResponse
    {
        $this->authorize('manage-platform-settings');

        return response()->json(['data' => $this->connections()]);
    }

    public function updateAnthropic(Request $request): JsonResponse
    {
        $this->authorize('manage-platform-settings');

        $models = array_keys(config('services.anthropic.models', []));
        $data = $request->validate([
            'api_key' => ['nullable', 'string', 'min:20', 'max:300', 'regex:/^\S+$/'],
            'model' => ['sometimes', Rule::in($models)],
            'fit_model' => ['sometimes', Rule::in($models)],
            'monthly_cap_usd' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
        ], ['api_key.regex' => 'The API key cannot contain spaces.']);

        $this->integrations->updateAnthropic($request->user(), $data);

        return response()->json(['data' => $this->connections(), 'message' => 'Claude connection saved.']);
    }

    public function disconnect(Request $request, string $provider): JsonResponse
    {
        $this->authorize('manage-platform-settings');

        $provider = PlatformIntegrationProvider::tryFrom($provider) ?? abort(404);
        $this->integrations->disconnect($provider, $request->user());

        return response()->json(['data' => $this->connections(), 'message' => "{$provider->label()} disconnected."]);
    }

    /**
     * Saves a Claude task's fire URL; a blank token keeps the saved one.
     */
    public function saveTask(Request $request, string $task): JsonResponse
    {
        $this->authorize('manage-platform-settings');

        $task = UpworkClaudeTask::tryFrom($task) ?? abort(404);
        $data = $request->validate([
            'fire_url' => ['required', 'string', 'max:500'],
            'token' => ['nullable', 'string', 'min:20', 'max:500', 'regex:/^\S+$/'],
        ], ['token.regex' => 'The token cannot contain spaces.']);

        $this->tasks->save($task, $data['fire_url'], $data['token'] ?? null, $request->user());

        return response()->json(['data' => $this->connections(), 'message' => "{$task->label()} task saved."]);
    }

    public function clearTask(Request $request, string $task): JsonResponse
    {
        $this->authorize('manage-platform-settings');

        $task = UpworkClaudeTask::tryFrom($task) ?? abort(404);
        $this->tasks->clear($task, $request->user());

        return response()->json(['data' => $this->connections(), 'message' => "{$task->label()} task removed."]);
    }

    /**
     * Fires the task with a test payload that has no run or proposal in it.
     * A failed fire is a normal answer (ok: false with the reason).
     */
    public function testTask(Request $request, string $task): JsonResponse
    {
        $this->authorize('manage-platform-settings');

        $task = UpworkClaudeTask::tryFrom($task) ?? abort(404);
        $result = $this->tasks->testFire($task, $request->user());

        return response()->json(['data' => $this->connections(), 'ok' => $result['ok'], 'message' => $result['message'], 'session_url' => $result['session_url']]);
    }

    /**
     * The new token is in this response only; it is never shown again.
     */
    public function createMcpToken(Request $request): JsonResponse
    {
        $this->authorize('manage-platform-settings');

        $token = $this->mcpTokens->create($request->user());

        return response()->json([
            'data' => $this->connections(),
            'token' => $token,
            'message' => 'Upwork MCP token created. Copy it now: it will not be shown again.',
        ], 201);
    }

    public function revokeMcpToken(Request $request, int $token): JsonResponse
    {
        $this->authorize('manage-platform-settings');

        $this->mcpTokens->revoke($token, $request->user());

        return response()->json(['data' => $this->connections(), 'message' => 'Upwork MCP token revoked.']);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function connections(): array
    {
        $connections = collect(PlatformIntegrationProvider::cases())
            ->mapWithKeys(fn (PlatformIntegrationProvider $provider) => [$provider->value => $this->integrations->publicStatus($provider)])
            ->all();

        $connections['upwork']['mcp'] = ['url' => $this->mcpTokens->url(), 'tokens' => $this->mcpTokens->list()];
        $connections['upwork']['instructions'] = $this->instructions->all();

        return $connections;
    }
}
