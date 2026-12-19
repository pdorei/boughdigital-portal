<?php

namespace App\Http\Requests\Users;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Edits a user from /admin user management (Super Admin) or from a
 * workspace's Team API. Only /admin can give or remove the Super Admin role.
 * A Super Admin has no workspace (any workspace_id sent with the role is
 * ignored); changing a Super Admin to another role needs a workspace in the
 * same request.
 */
class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        $member = $this->member();

        if (! $this->user()->can('update', $member)) {
            return false;
        }

        if ($this->fromAdmin()) {
            return $this->user()->isSuperAdmin();
        }

        $role = UserRole::tryFrom((string) $this->input('role', $member->role->value));

        // The workspace Team API never grants or removes Super Admin.
        if ($role === UserRole::SuperAdmin || $member->isSuperAdmin()) {
            return false;
        }

        return $role !== null && $this->user()->can('assignRole', [User::class, $role, $this->targetWorkspace()]);
    }

    public function rules(): array
    {
        $member = $this->member();
        $lockedCredentials = ! $this->user()->can('changeCredentials', $member);
        $platformRole = $this->newRole() === UserRole::SuperAdmin;
        // Leaving the platform role (or having no workspace) means a workspace must be chosen now.
        $needsWorkspace = ! $platformRole && ($member->isSuperAdmin() || $member->workspace_id === null);

        return [
            'workspace_id' => $this->fromAdmin()
                ? [Rule::excludeIf($platformRole), $needsWorkspace ? 'required' : 'sometimes', 'integer', Rule::exists('workspaces', 'id')]
                : ['prohibited'],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => [Rule::prohibitedIf($lockedCredentials && $this->input('email', $member->email) !== $member->email), 'sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($member)],
            'password' => [Rule::prohibitedIf($lockedCredentials), 'nullable', 'string', 'min:10'],
            'role' => ['sometimes', 'required', $this->fromAdmin() ? Rule::enum(UserRole::class) : Rule::in(array_map(fn (UserRole $role) => $role->value, UserRole::workspaceRoles()))],
            'avatar_url' => ['nullable', 'url', 'max:2048'],
            'is_active' => ['sometimes', 'boolean'],
            'client_ids' => [Rule::excludeIf($platformRole), 'array'],
            'client_ids.*' => ['integer', Rule::exists('clients', 'id')->where('workspace_id', $this->targetWorkspace()?->id)],
        ];
    }

    public function messages(): array
    {
        return [
            'workspace_id.required' => 'Choose a workspace for this role.',
        ];
    }

    public function member(): User
    {
        return $this->route('user');
    }

    public function targetWorkspace(): ?Workspace
    {
        if (! $this->fromAdmin()) {
            return $this->attributes->get('workspace');
        }

        if ($this->newRole() === UserRole::SuperAdmin) {
            return null;
        }

        $workspaceId = $this->has('workspace_id') ? $this->integer('workspace_id') : $this->member()->workspace_id;

        return Workspace::query()->find($workspaceId);
    }

    /**
     * /admin user management, as opposed to a workspace's Team API.
     */
    public function fromAdmin(): bool
    {
        return $this->routeIs('admin.api.users.*');
    }

    private function newRole(): ?UserRole
    {
        return UserRole::tryFrom((string) $this->input('role', $this->member()->role->value));
    }
}
