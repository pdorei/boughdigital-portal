<?php

namespace App\Services\Platform;

use App\Mcp\Servers\WorkspaceServer;
use App\Models\McpCall;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Pagination;
use App\Support\Tenancy\DatabaseContext;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Which tool Claude used, for whom, with which token, and how it ended. Text from a call is never kept, only the IDs of
 * records. People see their own calls, an Admin those of the workspace and a Super Admin all of them.
 */
class McpCallLog
{
    public const OK = 'ok';

    public const REFUSED = 'refused';

    public const FAILED = 'failed';

    public function __construct(private McpTokenService $tokens, private TenantContext $tenant) {}

    /** Refused: not allowed or not there. Failed: wrong input, or something broke. */
    public static function result(?Throwable $problem): string
    {
        return match (true) {
            $problem === null => self::OK,
            $problem instanceof AuthorizationException, $problem instanceof ModelNotFoundException,
            $problem instanceof HttpExceptionInterface && in_array($problem->getStatusCode(), [401, 403, 404], true) => self::REFUSED,
            default => self::FAILED,
        };
    }

    /** @param  int  $started  hrtime() at the start of the call */
    public function add(string $tool, string $result, array $arguments, int $started): void
    {
        $user = auth()->user();
        $token = $user?->currentAccessToken();
        // The answer to the call never depends on the log.
        rescue(fn () => McpCall::query()->create([
            'workspace_id' => $this->tenant->workspace()->id, 'user_id' => $user->id,
            'token_id' => $token instanceof PersonalAccessToken ? $token->id : null, 'token_name' => $token instanceof PersonalAccessToken ? mb_substr($token->name, 0, 100) : null,
            // A name that is no tool is text from outside.
            'tool' => in_array($tool, self::tools(), true) ? $tool : 'unknown', 'result' => $result,
            'records' => array_filter($arguments, fn ($value, $key) => is_int($value) && preg_match('/^[a-z_]{1,40}_id$/', (string) $key), ARRAY_FILTER_USE_BOTH) ?: null,
            'duration_ms' => (int) round((hrtime(true) - $started) / 1e6),
        ]));
    }

    public function list(Workspace $workspace, User $user, array $filters = []): LengthAwarePaginator
    {
        abort_unless($user->hasInternalAccess($workspace), 403);

        return $this->page(['workspace_id' => $workspace->id] + ($this->tokens->manages($workspace, $user) ? [] : ['user_id' => $user->id]), $filters);
    }

    public function all(User $user, array $filters = []): LengthAwarePaginator
    {
        abort_unless($user->isSuperAdmin(), 403);

        return $this->page(array_filter(['workspace_id' => $filters['workspace_id'] ?? null]), $filters);
    }

    public static function present(McpCall $call): array
    {
        return [
            'id' => $call->id, 'at' => $call->created_at?->toISOString(), 'person' => $call->user?->name, 'token' => $call->token_name, 'workspace' => $call->workspace?->name,
            'tool' => $call->tool, 'result' => $call->result, 'records' => (object) ($call->records ?? []), 'duration_ms' => $call->duration_ms,
        ];
    }

    /** Removes lines that are older than the period a Super Admin chose. */
    public function prune(): int
    {
        $before = now()->subDays(PortalDefaults::get('mcp_log_days'));

        return (int) Workspace::query()->pluck('id')->sum(fn (int $id) => DatabaseContext::forWorkspace($id, fn () => McpCall::query()->where('workspace_id', $id)->where('created_at', '<', $before)->delete()));
    }

    /** @return list<string> */
    public static function tools(): array
    {
        return array_map(fn (string $tool) => app($tool)->name(), WorkspaceServer::TOOLS);
    }

    private function page(array $where, array $filters): LengthAwarePaginator
    {
        return Pagination::paginate(McpCall::query()->where($where)->when(in_array($filters['result'] ?? null, [self::OK, self::REFUSED, self::FAILED], true), fn ($query) => $query->where('result', $filters['result']))
            ->with(['user:id,name', 'workspace:id,name'])->latest('id'), $filters);
    }
}
