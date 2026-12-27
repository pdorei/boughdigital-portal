<?php

namespace App\Http\Resources;

use App\Enums\UserRole;
use App\Services\Auth\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $scope = $request->attributes->get('workspace');
        $platform = ! $scope && $request->user()?->isSuperAdmin();
        abort_unless($platform || $scope, 403);
        $memberships = $this->resource->relationLoaded('memberships') ? $this->resource->memberships :
            $this->memberships()->when($scope, fn ($q) => $q->where('workspace_id', $scope->id))->with('workspace')->get();
        if ($scope) {
            $memberships = $memberships->where('workspace_id', $scope->id);
        }
        $member = $memberships->count() === 1 ? $memberships->first() : null;
        $clients = $this->resource->relationLoaded('clientAccess') ? $this->resource->clientAccess :
            $this->clientAccess()->when($scope, fn ($q) => $q->where('user_client_access.workspace_id', $scope->id))->get();
        $access = fn ($id) => $clients->where('workspace_id', $id)->where('pivot.workspace_id', $id)->pluck('id')->values();

        return [
            'id' => $this->id,
            'workspace_id' => $member?->workspace_id,
            'workspace' => $member?->workspace->only(['id', 'name', 'slug']),
            'is_platform_user' => $this->isSuperAdmin(),
            'workspaces' => $this->when($platform, fn () => $memberships->map(fn ($m) => $m->workspace->only(['id', 'name', 'slug']))->values()),
            'workspace_label' => $this->isSuperAdmin() ? 'Platform' : $memberships->pluck('workspace.name')->join(', '),
            'memberships' => $this->when($platform, fn () => $memberships->map(fn ($m) => [
                'workspace_id' => $m->workspace_id, 'name' => $m->workspace->name, 'logo_url' => $m->workspace->logo_url, 'role' => $m->role->value,
                'is_active' => $m->is_active, 'client_ids' => $access($m->workspace_id),
            ])->values()),
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            // Working details belong to one workspace.
            'details' => $this->when($scope !== null, fn () => $this->details($scope->id)),
            'role' => $this->isSuperAdmin() ? 'super_admin' : $member?->role->value,
            'avatar_url' => $this->avatar_url,
            'timezone' => $this->timezone,
            'date_format' => $this->date_format,
            'datetime_format' => $this->datetime_format,
            'is_active' => $scope ? (bool) $member?->is_active : $this->is_active,
            'two_factor' => $this->when($platform, fn () => ['enabled' => $this->two_factor_confirmed_at !== null, 'required' => app(TwoFactorService::class)->isRequiredFor($this->resource)]),
            'invited_at' => $this->invited_at?->toISOString(),
            'last_login' => $this->last_login?->toISOString(),
            'client_ids' => $member ? $access($member->workspace_id) : [],
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'can' => $this->when($request->user() !== null, function () use ($request, $member, $memberships, $platform) {
                $actor = $request->user();
                $isSelf = $actor->is($this->resource);

                return [
                    'update' => $actor->can('update', $this->resource),
                    'deactivate' => ! $isSelf && $actor->can('deactivate', $this->resource),
                    'remove_from_workspace' => ! $isSelf && $member !== null && $actor->can('removeFromWorkspace', $this->resource),
                    'invite' => ! $isSelf && $this->is_active && ! $this->last_login && ($this->isSuperAdmin() || $memberships->contains(fn ($m) => $m->is_active && $m->role !== UserRole::Client)) && $actor->can($platform ? 'changeCredentials' : 'update', $this->resource),
                    'delete' => $platform && ! $isSelf && ! $this->isSuperAdmin() && $actor->can('delete', $this->resource),
                    'reset_two_factor' => $platform && ! $isSelf && $this->two_factor_confirmed_at !== null && $actor->can('changeCredentials', $this->resource),
                    'change_credentials' => $platform && $actor->can('changeCredentials', $this->resource),
                ];
            }),
        ];
    }

    private function details(int $workspaceId): array
    {
        $profile = ($this->resource->relationLoaded('staffProfiles') ? $this->staffProfiles : $this->staffProfiles()->where('workspace_id', $workspaceId)->with('teamLeader:id,name')->get())->firstWhere('workspace_id', $workspaceId);

        return ['location' => $profile?->location, 'slack' => $profile?->slack, 'hours_per_week' => $profile?->hours_per_week, 'team_leader_id' => $profile?->team_leader_id, 'team_leader' => $profile?->teamLeader?->name];
    }
}
