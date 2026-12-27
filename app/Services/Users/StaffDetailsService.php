<?php

namespace App\Services\Users;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WriterProfile;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Working details of a staff member in one workspace: location, Slack name, hours and Team Leader.
 * They live in the profile that writers already have. Callers authorize first.
 */
class StaffDetailsService
{
    public const OWN = ['location', 'slack'];

    public const FIELDS = [...self::OWN, 'hours_per_week', 'team_leader_id'];

    /** @return array<string, mixed> validation rules */
    public static function rules(): array
    {
        return [
            'location' => ['sometimes', 'nullable', 'string', 'max:120'], 'slack' => ['sometimes', 'nullable', 'string', 'max:80'],
            'hours_per_week' => ['sometimes', 'nullable', 'integer', 'between:0,168'], 'team_leader_id' => ['sometimes', 'nullable', 'integer'],
        ];
    }

    /** @return list<string> the fields that changed */
    public function save(Workspace $workspace, User $member, array $data): array
    {
        $data = Arr::only($data, self::FIELDS);
        $role = $data ? $member->fresh()->membershipFor($workspace)?->role : null;
        // Clients are not staff, and Super Admins have no membership to describe.
        if (! $role || $role === UserRole::Client) {
            return [];
        }

        return DatabaseContext::forWorkspace($workspace, function () use ($workspace, $member, $data): array {
            $profile = WriterProfile::query()->createOrFirst(['workspace_id' => $workspace->id, 'user_id' => $member->id])->refresh()->fill($data);
            if ($profile->isDirty('team_leader_id') && $profile->team_leader_id) {
                $leader = User::query()->find($profile->team_leader_id);
                if ($leader?->is($member) || $leader?->roleInWorkspace($workspace) !== UserRole::TeamLeader) {
                    throw ValidationException::withMessages(['team_leader_id' => 'Choose an active Team Leader of this workspace.']);
                }
            }
            $changed = array_keys($profile->getDirty());
            $profile->save();

            return $changed;
        });
    }

    /** @return list<array{value: int, label: string}> */
    public static function leaders(Workspace $workspace): array
    {
        return User::query()->activeIn($workspace)->whereHas('memberships', fn ($m) => $m->where('workspace_id', $workspace->id)->where('is_active', true)->where('role', UserRole::TeamLeader))
            ->orderBy('name')->get(['users.id', 'name'])->map(fn (User $user) => ['value' => $user->id, 'label' => $user->name])->all();
    }
}
