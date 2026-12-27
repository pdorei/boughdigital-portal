<?php

namespace App\Http\Requests\Users;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Users\StaffDetailsService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->fromAdmin()) {
            return $this->user()->isSuperAdmin();
        }
        if ($this->input('role') === 'super_admin') {
            return false;
        }
        $member = $this->route('user');

        return $member ? ! $member->isSuperAdmin() && $this->user()->can('update', $member)
            : $this->user()->can('create', [User::class, $this->attributes->get('workspace')]);
    }

    public function rules(): array
    {
        $admin = $this->fromAdmin();
        $member = $this->route('user');
        $teamEdit = ! $admin && $member;
        $platform = $admin && $this->input('role') === 'super_admin';
        $multiple = $admin && $this->has('memberships');
        $workspaceId = $admin ? ($this->integer('workspace_id') ?: $member?->memberships()->value('workspace_id')) : $this->attributes->get('workspace')->id;
        // Updates may echo a legacy role. UserService verifies the exact pair under lock.
        $workspaceRole = Rule::enum(UserRole::class)->only($member
            ? [...UserRole::workspaceRoles(), UserRole::Employee]
            : UserRole::workspaceRoles());
        $accountRole = Rule::enum(UserRole::class)->when(! $member, fn ($rule) => $rule->except(UserRole::Employee));
        $rules = [
            'workspace_id' => ! $admin ? ['missing'] : [Rule::excludeIf($platform), $multiple ? 'missing' : (! $member || ($member->isSuperAdmin() && $this->has('role')) ? 'required' : 'sometimes'), 'integer', 'exists:workspaces,id'],
            'name' => [$member ? 'sometimes' : 'bail', $admin ? 'required' : 'nullable', 'string', 'max:255'],
            'email' => [$member ? 'sometimes' : 'required', 'email', 'max:255', ...($admin ? [Rule::unique('users', 'email')->ignore($member?->id)] : []), ...($teamEdit ? [Rule::in([$member->email])] : [])],
            'password' => $teamEdit ? ['prohibited'] : ['nullable', 'string', 'min:10'],
            'avatar_url' => $teamEdit ? ['prohibited'] : ['nullable', 'url', 'max:2048'],
            'phone' => $teamEdit ? ['prohibited'] : ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^[0-9+()\-. ]+$/'],
            ...$admin ? array_fill_keys(StaffDetailsService::FIELDS, ['prohibited']) : StaffDetailsService::rules(),
            'role' => [$multiple && ! $platform ? 'missing' : ($member || $multiple ? 'sometimes' : 'required'), $admin ? $accountRole : $workspaceRole],
            'is_active' => ['sometimes', 'boolean'],
            'client_ids' => [Rule::excludeIf($platform), $multiple ? 'missing' : 'array'],
            'client_ids.*' => ['integer', Rule::exists('clients', 'id')->where('workspace_id', $workspaceId)],
            'memberships' => $admin ? [$platform ? 'prohibited' : 'array', 'list'] : ['missing'],
        ];
        if ($multiple) {
            $rules += [
                'memberships.*' => ['array:workspace_id,role,is_active,client_ids'],
                'memberships.*.workspace_id' => ['required', 'integer', 'distinct', 'exists:workspaces,id'],
                'memberships.*.role' => ['required', $workspaceRole],
                'memberships.*.is_active' => ['required', 'boolean'],
                'memberships.*.client_ids' => ['array'],
                'memberships.*.client_ids.*' => ['integer'],
            ];
        }

        return $rules;
    }

    public function messages(): array
    {
        return ['workspace_id.required' => 'Choose a workspace for this role.', 'phone.regex' => 'Use only digits, spaces, + ( ) - and dots.'];
    }

    public function fromAdmin(): bool
    {
        return $this->routeIs('admin.api.users.*');
    }
}
