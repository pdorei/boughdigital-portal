<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\Workspace;

class UserPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        if ($ability === 'assignRole') {
            return null;
        }

        return $user->isSuperAdmin() ? true : null;
    }

    public function viewAny(User $user, ?Workspace $workspace = null): bool
    {
        return $this->managesWorkspace($user, $workspace);
    }

    public function create(User $user, ?Workspace $workspace = null): bool
    {
        return $this->managesWorkspace($user, $workspace, 'add');
    }

    public function view(User $user, User $member): bool
    {
        return $this->managesMember($user, $member);
    }

    public function update(User $user, User $member): bool
    {
        return $this->managesMember($user, $member, 'update');
    }

    public function deactivate(User $user, User $member): bool
    {
        return $this->managesMember($user, $member, 'deactivate') && ! $user->is($member);
    }

    public function removeFromWorkspace(User $user, User $member): bool
    {
        return $this->managesMember($user, $member, 'remove') && ! $user->is($member);
    }

    /**
     * Deleting a platform account is reserved for Super Admins (see before()).
     */
    public function delete(User $user, User $member): bool
    {
        return false;
    }

    public function changeCredentials(User $user, User $member): bool
    {
        return false;
    }

    public function assignRole(User $user, UserRole $role, ?Workspace $workspace = null): bool
    {
        return $workspace !== null && $user->is_active && in_array($role, UserRole::workspaceRoles(), true)
            && ($user->isSuperAdmin() || $this->managesWorkspace($user, $workspace));
    }

    private function managesWorkspace(User $user, ?Workspace $workspace, string $action = 'view'): bool
    {
        return $workspace && $user->hasPermission('workspace.members.'.$action, $workspace);
    }

    private function managesMember(User $user, User $member, string $action = 'view'): bool
    {
        $workspace = request()->attributes->get('workspace');

        return $this->managesWorkspace($user, $workspace, $action) && ! $member->isSuperAdmin() && $member->membershipFor($workspace);
    }
}
