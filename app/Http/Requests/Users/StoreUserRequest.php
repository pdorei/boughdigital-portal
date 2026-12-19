<?php

namespace App\Http\Requests\Users;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Creates a user from /admin user management (Super Admin) or from a
 * workspace's Team API. Super Admin is a platform role: it can only be given
 * from /admin, and a Super Admin has no workspace (any workspace_id sent with
 * it is ignored). Every other role needs a workspace.
 */
class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        $role = UserRole::tryFrom((string) $this->input('role'));

        if ($this->fromAdmin()) {
            return $this->user()->isSuperAdmin();
        }

        // The workspace Team API never grants Super Admin, whoever asks.
        if ($role === UserRole::SuperAdmin) {
            return false;
        }

        return $role !== null && $this->user()->can('assignRole', [User::class, $role, $this->targetWorkspace()]);
    }

    public function rules(): array
    {
        $platformRole = $this->input('role') === UserRole::SuperAdmin->value;

        return [
            'workspace_id' => $this->fromAdmin()
                ? [Rule::excludeIf($platformRole), 'required', 'integer', Rule::exists('workspaces', 'id')]
                : ['prohibited'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['nullable', 'string', 'min:10'],
            'role' => ['required', $this->fromAdmin() ? Rule::enum(UserRole::class) : Rule::in(array_map(fn (UserRole $role) => $role->value, UserRole::workspaceRoles()))],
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

    /**
     * The workspace the new user joins: the URL's workspace on the Team API,
     * the chosen one in /admin (none for a Super Admin).
     */
    public function targetWorkspace(): ?Workspace
    {
        if (! $this->fromAdmin()) {
            return $this->attributes->get('workspace');
        }

        if ($this->input('role') === UserRole::SuperAdmin->value) {
            return null;
        }

        return Workspace::query()->find($this->integer('workspace_id'));
    }

    /**
     * /admin user management, as opposed to a workspace's Team API.
     */
    public function fromAdmin(): bool
    {
        return $this->routeIs('admin.api.users.*');
    }
}
