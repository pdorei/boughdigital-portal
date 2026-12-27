<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Services\Authorization\WorkspacePermissions;
use App\Support\Tenancy\DatabaseContext;
use Closure;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['workspace_id', 'name', 'email', 'phone', 'password', 'role', 'avatar_url', 'timezone', 'date_format', 'datetime_format', 'is_active', 'last_login'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_step', 'google_id'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable {
        createToken as private issueToken;
    }

    public function createToken(string $name, array $abilities = ['*'], ?\DateTimeInterface $expiresAt = null, ?Workspace $workspace = null)
    {
        if (! $this->isSuperAdmin() && ! $workspace) {
            $workspace = $this->activeWorkspaces()->wherePivotIn('role', UserRole::internalRoles())->sole();
        }
        if ($workspace && ! $this->hasInternalAccess($workspace)) {
            throw new \InvalidArgumentException('An accessible workspace is required.');
        }

        return DB::transaction(function () use ($name, $abilities, $expiresAt, $workspace) {
            $token = $this->issueToken($name, $abilities, $expiresAt);
            $token->accessToken->forceFill(['workspace_id' => $workspace?->id])->save();

            return $token;
        });
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(WorkspaceMembership::class);
    }

    /** Working details, one row per workspace. */
    public function staffProfiles(): HasMany
    {
        return $this->hasMany(WriterProfile::class);
    }

    public function workspaces(): BelongsToMany
    {
        return $this->belongsToMany(Workspace::class, 'workspace_user')->withPivot('role', 'is_active')->withTimestamps();
    }

    /** @var ?array<string, mixed> answers of this request, only while rememberingAccess() runs */
    private ?array $access = null;

    /**
     * Asks the database only once for the same role, permission or client while the work runs. For requests
     * that only read: a list checks every row, and nothing may change a role in between.
     */
    public function rememberingAccess(Closure $work): mixed
    {
        $this->access = [];
        try {
            return $work();
        } finally {
            $this->access = null;
        }
    }

    private function remembered(string $question, Closure $answer): mixed
    {
        if ($this->access === null) {
            return $answer();
        }
        // The same question can have another answer in another database context.
        $key = $question.'|'.implode(':', app(DatabaseContext::class)->current());

        return array_key_exists($key, $this->access) ? $this->access[$key] : $this->access[$key] = $answer();
    }

    public function hasPermission(string $key, Workspace|int $workspace): bool
    {
        return $this->remembered("permission:$key:".($workspace instanceof Workspace ? $workspace->id : $workspace), fn () => WorkspacePermissions::allows($this, $workspace, $key));
    }

    /** Every workspace the user may select, whatever the role or its permissions. Features authorize separately. */
    public function activeWorkspaces(): BelongsToMany
    {
        return $this->workspaces()
            ->wherePivot('is_active', true)
            ->where('workspaces.is_active', true);
    }

    public function clientAccess(): BelongsToMany
    {
        return $this->belongsToMany(Client::class, 'user_client_access')
            ->withPivot('workspace_id')
            ->withTimestamps();
    }

    /** Explicit grants only. Callers still authorize the requested operation. */
    public function grantedClients(int $workspaceId): BelongsToMany
    {
        return $this->clientAccess()->wherePivot('workspace_id', $workspaceId)
            ->where('clients.workspace_id', $workspaceId);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === UserRole::SuperAdmin;
    }

    public function membershipFor(Workspace|int $workspace): ?WorkspaceMembership
    {
        return $this->memberships()->where('workspace_id', $workspace instanceof Workspace ? $workspace->id : $workspace)->first();
    }

    /**
     * Resolve the active assignment. Policies distinguish directory-only
     * access from internal operations, even when old grants still exist.
     */
    public function roleInWorkspace(Workspace|int $workspace): ?UserRole
    {
        if (! $this->is_active) {
            return null;
        }
        if ($this->isSuperAdmin()) {
            return UserRole::SuperAdmin;
        }

        $id = $workspace instanceof Workspace ? $workspace->id : $workspace;

        return $this->remembered("role:$id", fn () => $this->memberships()
            ->where('workspace_id', $id)
            ->where('is_active', true)
            ->whereHas('workspace', fn ($query) => $query->where('is_active', true))
            ->first()?->role);
    }

    public function belongsToWorkspace(Workspace|int $workspace): bool
    {
        return $this->roleInWorkspace($workspace) !== null;
    }

    public function hasInternalAccess(Workspace|int $workspace): bool
    {
        return $this->roleInWorkspace($workspace)?->hasInternalAccess() ?? false;
    }

    /** A Client whose role may open the shared directory. Grants decide which clients it lists. */
    public function hasDirectoryAccess(Workspace|int $workspace): bool
    {
        return $this->roleInWorkspace($workspace) === UserRole::Client && $this->hasPermission('workspace.directory.view', $workspace);
    }

    public function canAccessClient(int $clientId, int $workspaceId): bool
    {
        $role = $this->roleInWorkspace($workspaceId);

        return $this->remembered("client:$workspaceId:$clientId", fn () => $role?->hasInternalAccess() && Client::whereKey($clientId)->where('workspace_id', $workspaceId)->exists()
            && ($role->canAccessAllWorkspaceClients() || $this->grantedClients($workspaceId)->whereKey($clientId)->exists()));
    }

    #[Scope]
    protected function activeIn(Builder $query, Workspace|int $workspace): void
    {
        $query->where('users.is_active', true)->where('users.role', '!=', UserRole::SuperAdmin)
            ->whereHas('memberships', fn ($q) => $q->where('workspace_id', $workspace instanceof Workspace ? $workspace->id : $workspace)->where('is_active', true)->whereIn('role', UserRole::internalRoles())->whereHas('workspace', fn ($w) => $w->where('is_active', true)));
    }

    #[Scope]
    protected function assignableToClient(Builder $query, Client $client): void
    {
        $query->activeIn($client->workspace_id)->where(fn ($q) => $q
            ->whereHas('memberships', fn ($m) => $m->where('workspace_id', $client->workspace_id)->whereIn('role', UserRole::allClientRoles()))
            ->orWhereHas('clientAccess', fn ($c) => $c->whereKey($client->id)->where('user_client_access.workspace_id', $client->workspace_id)));
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'notification_copies' => 'array',
            'password' => 'hashed',
            'role' => UserRole::class,
            'is_active' => 'boolean',
            'last_login' => 'datetime',
            'invited_at' => 'datetime',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_grace_from' => 'datetime',
        ];
    }
}
