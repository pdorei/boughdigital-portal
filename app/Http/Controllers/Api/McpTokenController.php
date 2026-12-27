<?php

namespace App\Http\Controllers\Api;

use App\Enums\McpScope;
use App\Http\Controllers\Api\Features\FeatureController;
use App\Services\Platform\McpCallLog;
use App\Services\Platform\McpTokenService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class McpTokenController extends FeatureController
{
    public function __construct(private McpTokenService $tokens, private McpCallLog $calls, private TenantContext $tenant) {}

    public function index(Request $request): JsonResponse
    {
        $workspace = $this->tenant->workspace();

        return response()->json([
            'data' => $this->tokens->list($workspace, $request->user()), 'history' => $this->tokens->history($workspace, $request->user()),
            'scopes' => $this->tokens->scopes($workspace, $request->user()), 'lifetimes' => McpTokenService::LIFETIMES, 'url' => url("/mcp/$workspace->slug"), 'manages' => $this->tokens->manages($workspace, $request->user()),
        ]);
    }

    /** The only answer that ever holds the token itself. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'], 'scopes' => ['required', 'array', 'min:1'], 'scopes.*' => ['distinct', Rule::enum(McpScope::class)],
            'days' => ['required', 'integer', Rule::in(McpTokenService::LIFETIMES)], 'password' => ['required', 'current_password'],
        ]);

        return response()->json(['data' => ['token' => $this->tokens->issue($this->tenant->workspace(), $request->user(), $data['name'], $data['scopes'], (int) $data['days'])]], 201)->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, string $workspace, int $token): JsonResponse
    {
        $this->tokens->revoke($this->tenant->workspace(), $request->user(), $token);

        return response()->json(['data' => null]);
    }

    /** What Claude did: their own calls, or everyone's for an Admin. */
    public function calls(Request $request): JsonResponse
    {
        return $this->page($this->calls->list($this->tenant->workspace(), $request->user(), $this->callFilters($request)), McpCallLog::present(...));
    }

    public function platformCalls(Request $request): JsonResponse
    {
        return $this->page($this->calls->all($request->user(), $this->callFilters($request)), McpCallLog::present(...));
    }

    private function callFilters(Request $request): array
    {
        return $request->validate(['result' => ['nullable', 'string', 'max:10'], 'workspace_id' => ['nullable', 'integer'], 'page' => ['nullable', 'integer'], 'per_page' => ['nullable', 'integer']]);
    }

    public function platform(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->tokens->all($request->user(), $request->filled('workspace_id') ? $request->integer('workspace_id') : null)]);
    }

    public function platformDestroy(Request $request, int $token): JsonResponse
    {
        $this->tokens->revoke(null, $request->user(), $token);

        return response()->json(['data' => null]);
    }
}
