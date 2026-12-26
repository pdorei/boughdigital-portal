<?php

namespace App\Support\Routing;

use App\Models\User;

class HomePath
{
    /**
     * Null when a non-platform user has no active workspace to land in.
     */
    public static function for(User $user): ?string
    {
        if ($user->isSuperAdmin()) {
            return '/admin/dashboard';
        }

        $available = $user->activeWorkspaces()->get();
        if ($available->count() > 1 && ! $available->contains('id', $user->last_workspace_id)) {
            return '/choose-workspace';
        }
        $workspace = $available->firstWhere('id', $user->last_workspace_id) ?? $available->first();

        return $workspace ? "/{$workspace->slug}/dashboard" : null;
    }
}
