<?php

namespace App\Services\Users;

use App\Enums\ActivityEvent;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Clients\TeamLeaderService;
use App\Support\Pagination;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UserService
{
    /** What happened to the invitation of the account that was just created: sent, simulated, failed, client or null. */
    public ?string $invitation = null;

    public function __construct(private ActivityLogger $activity, private TeamLeaderService $leaders, private StaffDetailsService $details, private InvitationService $invitations) {}

    public function list(?Workspace $workspace, User $actor, array $filters = []): LengthAwarePaginator
    {
        abort_unless($actor->can('viewAny', [User::class, $workspace]), 403);
        $search = trim((string) ($filters['search'] ?? ''));
        $role = UserRole::tryFrom((string) ($filters['role'] ?? ''));
        $status = $filters['status'] ?? null;

        $query = User::query()
            ->with(['staffProfiles' => fn ($q) => $q->when($workspace, fn ($q) => $q->where('workspace_id', $workspace->id))->with('teamLeader:id,name'), 'memberships' => fn ($q) => $q->when($workspace, fn ($q) => $q->where('workspace_id', $workspace->id))->with('workspace'),
                'clientAccess' => fn ($q) => $q->when($workspace, fn ($q) => $q->where('clients.workspace_id', $workspace->id)->where('user_client_access.workspace_id', $workspace->id))])
            ->when($role === UserRole::SuperAdmin, fn ($q) => $q->where('role', $role))
            ->when($workspace || ! empty($filters['workspace_id']) || ($role && $role !== UserRole::SuperAdmin), fn ($q) => $q->whereHas('memberships', fn ($m) => $m
                ->when($workspace?->id ?? ($filters['workspace_id'] ?? null), fn ($q, $id) => $q->where('workspace_id', (int) $id))
                ->when($role, fn ($q) => $q->where('role', $role))
                ->when($workspace && in_array($status, ['active', 'inactive']), fn ($q) => $q->where('is_active', $status === 'active'))))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->whereLike('name', "%{$search}%")
                ->orWhereLike('email', "%{$search}%")))
            ->when(! $workspace && $status === 'active', fn ($query) => $query->where('is_active', true))
            ->when(! $workspace && $status === 'inactive', fn ($query) => $query->where('is_active', false))
            ->orderBy('name');

        return Pagination::paginate($query, $filters);
    }

    public function create(?Workspace $workspace, User $actor, array $data): User
    {
        abort_unless($workspace ? $actor->can('create', [User::class, $workspace]) : $actor->isSuperAdmin(), 403);

        $this->invitation = null;
        $user = DB::transaction(function () use ($workspace, $actor, $data) {
            $user = User::where('email', $data['email'])->lockForUpdate()->first();
            if ($user && (! $workspace || $user->isSuperAdmin() || $user->membershipFor($workspace))) {
                throw ValidationException::withMessages(['email' => 'This email cannot be added again.']);
            }
            if (! $user) {
                if (empty($data['name'])) {
                    throw ValidationException::withMessages(['name' => 'Enter a name for the new account.']);
                }
                $user = User::create([
                    ...Arr::only($data, ['name', 'email', 'phone', 'avatar_url']),
                    'role' => ! $workspace && ($data['role'] ?? null) === 'super_admin' ? UserRole::SuperAdmin : UserRole::Employee,
                    'password' => $workspace ? Str::password(40) : ($data['password'] ?? Str::password(40)),
                    'is_active' => $workspace ? true : ($data['is_active'] ?? true),
                ]);
                $this->activity->log(ActivityEvent::UserCreated, $workspace, $actor, $user, ['name' => $user->name]);
            }
            if ($workspace) {
                $this->change($user, $actor, [$workspace->id => $data], $workspace);
                $this->details->save($workspace, $user, $data);
            } elseif (! $user->isSuperAdmin()) {
                $this->change($user, $actor, $this->rows($user, $data));
            }

            return $user;
        }, 3);
        // Someone who got a password from a Super Admin, or already had an account, needs no invitation.
        if ($user->wasRecentlyCreated && $user->is_active && ($workspace || blank($data['password'] ?? null))) {
            $this->invitation = $this->invitations->send($user, $actor, $workspace);
        }

        return $user;
    }

    // Older single-assignment clients may only replace an unambiguous assignment.
    private function rows(User $user, array $data): ?array
    {
        if (isset($data['memberships'])) {
            $rows = collect($data['memberships'])->keyBy(fn ($row) => (int) $row['workspace_id']);
            if ($rows->count() !== count($data['memberships'])) {
                throw ValidationException::withMessages(['memberships' => 'Choose each workspace only once.']);
            }

            return $rows->all();
        }
        if (! Arr::hasAny($data, ['role', 'workspace_id', 'client_ids'])) {
            return null;
        }
        $existing = $user->memberships()->get();
        if ($existing->count() > 1) {
            throw ValidationException::withMessages(['memberships' => 'Edit each membership separately.']);
        }
        $old = $existing->first();
        $id = (int) ($data['workspace_id'] ?? $old?->workspace_id);
        if (! $id) {
            throw ValidationException::withMessages(['workspace_id' => 'Choose a workspace for this role.']);
        }

        return [$id => ['role' => $data['role'] ?? $old?->role?->value, ...Arr::only($data, ['client_ids'])]];
    }

    public function updateMember(Workspace $workspace, User $user, User $actor, ?array $data): User
    {
        return DB::transaction(function () use ($workspace, $user, $actor, $data) {
            $user = User::lockForUpdate()->findOrFail($user->id);
            abort_unless(! $user->isSuperAdmin() && $user->membershipFor($workspace), 404);
            $this->change($user, $actor, [$workspace->id => $data], $workspace);
            if ($data && ($fields = $this->details->save($workspace, $user, $data))) {
                $this->activity->log(ActivityEvent::UserUpdated, $workspace, $actor, $user, ['name' => $user->name, 'fields' => $fields]);
            }

            return $user;
        }, 3);
    }

    public function setActive(User $user, User $actor, bool $active): User
    {
        return $this->update($user, $actor, ['is_active' => $active]);
    }

    public function update(User $user, User $actor, array $data): User
    {
        abort_unless($actor->isSuperAdmin(), 403);

        return $this->saveGlobal($user, $actor, $data);
    }

    public function promoteFromConsole(string $email, string $name, string $password): void
    {
        $user = User::where('email', $email)->first();
        $data = compact('name', 'email', 'password') + ['role' => 'super_admin', 'is_active' => true];
        if (! $user) {
            User::create($data);

            return;
        }
        $this->saveGlobal($user, null, $data);
    }

    private function saveGlobal(User $user, ?User $actor, array $data): User
    {
        return DB::transaction(function () use ($user, $actor, $data) {
            $user = User::lockForUpdate()->findOrFail($user->id);
            $wasPlatform = $user->isSuperAdmin();
            $user->fill(Arr::only($data, ['name', 'email', 'phone', 'avatar_url', 'is_active']));
            if (filled($data['password'] ?? null)) {
                $user->password = $data['password'];
            }
            if (($data['role'] ?? null) === 'super_admin') {
                $user->role = UserRole::SuperAdmin;
                $user->workspace_id = null;
                $user->last_workspace_id = null;
            } elseif ($wasPlatform && (isset($data['role']) || isset($data['memberships']))) {
                $user->role = UserRole::Employee;
            }
            if ($actor) {
                $this->guardSelfChanges($user, $actor);
            }
            $this->guardLastSuperAdmin($user);
            $rows = $user->isSuperAdmin() ? [] : $this->rows($user, $data);
            if ($wasPlatform && ! $user->isSuperAdmin() && ! $rows) {
                throw ValidationException::withMessages(['memberships' => 'Choose a workspace when removing platform access.']);
            }
            $revoked = null;
            if ($user->isDirty('password') || ! $user->is_active || $wasPlatform !== $user->isSuperAdmin()) {
                $revoked = $user->tokens()->delete();
            }
            $this->change($user, $actor, $rows, null, $revoked);
            if ($user->wasChanged('is_active')) {
                $this->activity->log($user->is_active ? ActivityEvent::UserActivated : ActivityEvent::UserDeactivated, null, $actor, $user, ['name' => $user->name]);
            }
            if ($user->wasChanged()) {
                $this->activity->log(ActivityEvent::UserUpdated, null, $actor, $user, ['name' => $user->name, 'fields' => array_keys($user->getChanges())]);
            }

            return $user;
        }, 3);
    }

    public function delete(User $user, User $actor): void
    {
        abort_unless($actor->isSuperAdmin(), 403);
        DB::transaction(function () use ($user, $actor) {
            $user = User::lockForUpdate()->findOrFail($user->id);
            $this->guardLastSuperAdmin($user, true);
            if ($user->is($actor)) {
                throw ValidationException::withMessages(['user' => 'You cannot delete your own account.']);
            }
            if ($user->isSuperAdmin()) {
                throw ValidationException::withMessages(['user' => 'Super Admin accounts cannot be deleted.']);
            }
            if (DB::table('time_entries')->where('user_id', $user->id)->exists()) {
                throw ValidationException::withMessages(['user' => 'This user has logged time and cannot be deleted. Deactivate the account instead.']);
            }
            $workspaces = $user->workspaces()->get();
            $this->change($user, $actor, []);
            foreach ($workspaces->isEmpty() ? [null] : $workspaces as $workspace) {
                $this->activity->log(ActivityEvent::UserDeleted, $workspace, $actor, $user, ['name' => $user->name]);
            }
            $user->tokens()->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            InvitationService::forget($user);
            $user->delete();
        }, 3);
    }

    /**
     * Caller locks the account first. Lock all affected workspaces in ID order
     * so concurrent membership and lifecycle changes are serialized. Null rows
     * preserve assignments. A workspace does not need an Admin.
     */
    private function change(User $user, ?User $actor, ?array $rows, ?Workspace $scope = null, ?int $revoked = null): void
    {
        $old = $user->memberships()->when($scope, fn ($q) => $q->where('workspace_id', $scope->id))->get()->keyBy('workspace_id');
        $ids = $old->keys()->merge(array_keys($rows ?? []))->unique();
        $workspaces = Workspace::whereKey($ids->all())->orderBy('id')->lockForUpdate()->get();
        if ($ids->count() !== $workspaces->count()) {
            throw ValidationException::withMessages(['memberships' => 'Workspace no longer exists.']);
        }
        if ($scope) {
            abort_unless($workspaces->sole()->is_active && $actor->fresh()?->hasPermission('workspace.members.update', $scope), 403);
        }
        foreach ($workspaces as $workspace) {
            $id = $workspace->id;
            $member = $old->get($id);
            $row = $rows === null ? [] : ($rows[$id] ?? null);
            $role = $row === null ? null : UserRole::tryFrom($row['role'] ?? $member?->role->value ?? '');
            // Recheck under lock. An Employee may only be retained on the same membership.
            if ($row !== null && (! $role || ($role !== $member?->role && ! in_array($role, UserRole::workspaceRoles(), true)))) {
                throw ValidationException::withMessages(['role' => 'Choose an assignable workspace role. Employee can only be retained on an existing membership.']);
            }
            $active = $row !== null && ($row['is_active'] ?? $member?->is_active ?? true);
            abort_if($role === UserRole::SuperAdmin, 403);
            if ($scope && $actor->is($user) && ($role !== $member?->role || $active !== $member?->is_active)) {
                throw ValidationException::withMessages(['user' => 'You cannot change your own role or status.']);
            }
            if ($rows === null) {
                continue;
            }
            $details = ['name' => $user->name, 'from' => $member?->role->value, 'to' => $role?->value, 'active_before' => $member?->is_active, 'active_after' => $active];
            if ($user->isDirty('role')) {
                $promotion = $user->isSuperAdmin();
                $this->activity->log(ActivityEvent::WorkspaceMemberRoleChanged, $workspace, $actor, $user, [
                    'name' => $user->name, 'from' => $promotion ? $member->role->value : 'super_admin', 'to' => $promotion ? 'super_admin' : $role->value,
                    'from_workspace' => $promotion ? $workspace->name : 'Platform', 'to_workspace' => $promotion ? 'Platform' : $workspace->name, 'api_tokens_revoked' => $revoked]);
            }
            if ($row === null) {
                $member->delete();
                $this->syncClients($actor, $user, $workspace, []);
                $details['api_tokens_revoked'] = $user->tokens()->where('workspace_id', $id)->delete();
                if ($user->workspace_id == $id) {
                    $user->workspace_id = null;
                }
                $this->activity->log(ActivityEvent::WorkspaceMemberRemoved, $workspace, $actor, $user, $details);

                continue;
            }
            if (! $member) {
                $this->activity->log(ActivityEvent::WorkspaceMemberAdded, $workspace, $actor, $user, $details);
            } elseif ($member->role !== $role) {
                $this->activity->log(ActivityEvent::WorkspaceMemberRoleChanged, $workspace, $actor, $user, $details);
            }
            if ($member && $member->is_active !== $active) {
                $this->activity->log($active ? ActivityEvent::WorkspaceMemberActivated : ActivityEvent::WorkspaceMemberDeactivated, $workspace, $actor, $user, $details);
            }
            $user->memberships()->updateOrCreate(['workspace_id' => $id], ['role' => $role, 'is_active' => $active]);
            // Admins reach every client through their role. Ignore submitted grants
            // and keep stored ones, which apply again if the role changes later.
            $submitted = $role->canAccessAllWorkspaceClients() ? null : ($row['client_ids'] ?? null);
            if ($submitted !== null || ! $member) {
                $this->syncClients($actor, $user, $workspace, $submitted ?? []);
            }
        }
        if ($user->isDirty()) {
            $user->save();
        }
        $this->leaders->memberChanged($user, $ids, $actor);
    }

    private function syncClients(?User $actor, User $user, Workspace $workspace, array $ids): void
    {
        $ids = array_unique(array_map('intval', $ids));
        if (Client::where('workspace_id', $workspace->id)->whereKey($ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['client_ids' => 'Select clients belonging to the corresponding workspace.']);
        }
        $before = $user->grantedClients($workspace->id)->pluck('clients.id')->all();
        sort($before);
        sort($ids);
        if ($before !== $ids) {
            $this->activity->log(ActivityEvent::GrantsChanged, $workspace, $actor, $user, ['before' => $before, 'after' => $ids]);
        }
        $user->clientAccess()->wherePivot('workspace_id', $workspace->id)->syncWithPivotValues($ids, ['workspace_id' => $workspace->id]);
    }

    private function guardSelfChanges(User $user, User $actor): void
    {
        if (! $user->is($actor)) {
            return;
        }

        if ($user->isDirty('role') || $user->isDirty('workspace_id') || ($user->isDirty('is_active') && ! $user->is_active)) {
            throw ValidationException::withMessages([
                'user' => 'You cannot change your own role, workspace or active status.',
            ]);
        }
    }

    /**
     * Blocks taking the role from, deactivating or deleting the last active
     * Super Admin, so the platform always keeps one.
     */
    private function guardLastSuperAdmin(User $user, bool $removing = false): void
    {
        $wasActiveSuperAdmin = $user->getOriginal('role') === UserRole::SuperAdmin && $user->getOriginal('is_active');
        $staysActiveSuperAdmin = ! $removing && $user->role === UserRole::SuperAdmin && $user->is_active;

        if (! $wasActiveSuperAdmin || $staysActiveSuperAdmin) {
            return;
        }

        // Serialize platform demotions independently of workspace row locks.
        DB::select("SELECT pg_advisory_xact_lock(hashtext('portal.active-super-admin'))");
        $others = User::query()
            ->where('role', UserRole::SuperAdmin)
            ->where('is_active', true)
            ->whereKeyNot($user->id)
            ->exists();

        if (! $others) {
            throw ValidationException::withMessages([
                'user' => 'This is the last active Super Admin. Make another user a Super Admin first.',
            ]);
        }
    }
}
