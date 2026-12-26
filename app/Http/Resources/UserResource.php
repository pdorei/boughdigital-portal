<?php

namespace App\Http\Resources;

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
            'role' => $this->isSuperAdmin() ? 'super_admin' : $member?->role->value,
            'avatar_url' => $this->avatar_url,
            'timezone' => $this->timezone,
            'date_format' => $this->date_format,
            'datetime_format' => $this->datetime_format,
            'is_active' => $scope ? (bool) $member?->is_active : $this->is_active,
            'last_login' => $this->last_login?->toISOString(),
            'client_ids' => $member ? $access($member->workspace_id) : [],
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'can' => $this->when($request->user() !== null, function () use ($request, $member, $platform) {
                $actor = $request->user();
                $isSelf = $actor->is($this->resource);

                return [
                    'update' => $actor->can('update', $this->resource),
                    'deactivate' => ! $isSelf && $actor->can('deactivate', $this->resource),
                    'remove_from_workspace' => ! $isSelf && $member !== null && $actor->can('removeFromWorkspace', $this->resource),
                    'delete' => $platform && ! $isSelf && ! $this->isSuperAdmin() && $actor->can('delete', $this->resource),
                    'change_credentials' => $platform && $actor->can('changeCredentials', $this->resource),
                ];
            }),
        ];
    }
}
