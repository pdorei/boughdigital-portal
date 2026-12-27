<?php

namespace App\Services\Platform;

use App\Enums\ActivityEvent;
use App\Enums\McpScope;
use App\Models\ActivityLog;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Tokens for Claude and other MCP clients. One token belongs to one person and one workspace. It never gives more
 * than that person may do at the moment of the call: the endpoint and every tool check the membership and permissions again.
 */
class McpTokenService
{
    /** Days a new token can live. There is no token without an end. */
    public const LIFETIMES = [7, 30, 90, 180];

    private const MOST = 10;

    public function __construct(private ActivityLogger $activity) {}

    /** @return list<array{value: string, label: string}> what this person may put on a token today */
    public function scopes(Workspace $workspace, User $user): array
    {
        return array_values(array_map(fn (McpScope $scope) => ['value' => $scope->value, 'label' => $scope->label()],
            array_filter(McpScope::cases(), fn (McpScope $scope) => $scope->allowedFor($user, $workspace))));
    }

    /** Their own tokens; whoever manages the workspace sees everyone's. */
    public function list(Workspace $workspace, User $user): Collection
    {
        $this->allow($workspace, $user);

        return $this->present($this->visible($workspace, $user)->get(), $user);
    }

    /** Super Admin: every token, also the ones without a workspace. */
    public function all(User $user, ?int $workspaceId = null): Collection
    {
        abort_unless($user->isSuperAdmin(), 403);

        return $this->present($this->query()->when($workspaceId, fn ($query) => $query->where('workspace_id', $workspaceId))->get(), $user);
    }

    /** @param  list<string>  $scopes */
    public function issue(Workspace $workspace, User $user, string $name, array $scopes, int $days): string
    {
        $this->allow($workspace, $user);
        if (array_diff($scopes, array_column($this->scopes($workspace, $user), 'value'))) {
            throw ValidationException::withMessages(['scopes' => 'Choose only what your role allows.']);
        }
        if ($this->query()->where('workspace_id', $workspace->id)->where('tokenable_id', $user->id)->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count() >= self::MOST) {
            throw ValidationException::withMessages(['name' => 'You have '.self::MOST.' tokens already. Revoke one you no longer use first.']);
        }
        $token = $user->createToken($name, [McpScope::BASE, ...array_map(fn (string $scope) => McpScope::from($scope)->ability(), $scopes)], now()->addDays($days), $workspace);
        $this->record(ActivityEvent::McpTokenIssued, $workspace, $user, $token->accessToken, $user);

        return $token->plainTextToken;
    }

    /** Without a workspace: a Super Admin on the platform page. */
    public function revoke(?Workspace $workspace, User $user, int $id): void
    {
        if ($workspace) {
            $this->allow($workspace, $user);
        } else {
            abort_unless($user->isSuperAdmin(), 403);
        }
        $token = ($workspace ? $this->visible($workspace, $user) : $this->query())->findOrFail($id);
        $token->delete();
        $this->record(ActivityEvent::McpTokenRevoked, $workspace ?? Workspace::query()->find($token->workspace_id), $user, $token, $token->tokenable);
    }

    /** Who issued and revoked what. People see their own; whoever manages the workspace sees all of it. */
    public function history(Workspace $workspace, User $user): Collection
    {
        $this->allow($workspace, $user);

        // Staff cannot read the activity log themselves, so the rows are limited here to their own tokens.
        return DatabaseContext::forWorkspace($workspace, fn () => ActivityLog::query()->where('workspace_id', $workspace->id)
            ->whereIn('action', [ActivityEvent::McpTokenIssued->value, ActivityEvent::McpTokenRevoked->value])
            ->when(! $this->manages($workspace, $user), fn ($query) => $query->where('details->owner_id', $user->id))
            ->with('user:id,name')->latest('id')->limit(50)->get()
            ->map(fn (ActivityLog $line) => [
                'id' => $line->id, 'action' => $line->action === ActivityEvent::McpTokenIssued->value ? 'Issued' : 'Revoked', 'by' => $line->user?->name, 'at' => $line->created_at?->toISOString(),
                'name' => $line->details['name'] ?? '', 'owner' => $line->details['owner'] ?? '',
            ]));
    }

    public function manages(Workspace $workspace, User $user): bool
    {
        return $user->roleInWorkspace($workspace)?->canManageWorkspace() ?? false;
    }

    private function allow(Workspace $workspace, User $user): void
    {
        abort_unless($user->hasInternalAccess($workspace), 403);
    }

    private function visible(Workspace $workspace, User $user): Builder
    {
        return $this->query()->where('workspace_id', $workspace->id)->when(! $this->manages($workspace, $user), fn ($query) => $query->where('tokenable_id', $user->id));
    }

    private function query(): Builder
    {
        return PersonalAccessToken::query()->where('tokenable_type', (new User)->getMorphClass())->with('tokenable')->latest('id');
    }

    private function present(Collection $tokens, User $viewer): Collection
    {
        $workspaces = Workspace::query()->whereIn('id', $tokens->pluck('workspace_id')->filter()->unique())->pluck('name', 'id');

        return $tokens->map(fn (PersonalAccessToken $token) => [
            'id' => $token->id, 'name' => $token->name, 'owner' => $token->tokenable?->name, 'mine' => $token->tokenable_id === $viewer->id,
            'workspace' => $workspaces[$token->workspace_id] ?? 'Every workspace',
            'scopes' => array_map(fn (McpScope $scope) => $scope->label(), McpScope::on($token->abilities ?? [])),
            'created_at' => $token->created_at?->toISOString(), 'last_used_at' => $token->last_used_at?->toISOString(), 'expires_at' => $token->expires_at?->toISOString(), 'expired' => (bool) $token->expires_at?->isPast(),
        ])->values();
    }

    private function record(ActivityEvent $event, ?Workspace $workspace, User $actor, PersonalAccessToken $token, ?User $owner): void
    {
        $this->activity->log($event, $workspace, $actor, null, [
            'name' => $token->name, 'owner' => $owner?->name, 'owner_id' => $owner?->id, 'scopes' => array_map(fn (McpScope $scope) => $scope->value, McpScope::on($token->abilities ?? [])), 'expires_at' => $token->expires_at?->toISOString(),
        ]);
    }
}
