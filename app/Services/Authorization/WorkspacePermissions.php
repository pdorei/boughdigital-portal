<?php

namespace App\Services\Authorization;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;

final class WorkspacePermissions
{
    // Frozen independently of configurable VA grants.
    private const LEGACY = ['workspace.clients.view', 'workspace.settings.view', 'operations.client_activity.view', 'operations.tasks.view', 'operations.tasks.change_status', 'operations.documents.view', 'operations.documents.download', 'operations.competitors.view', 'operations.ai_config.view', 'operations.integrations.view', 'delivery.pillars.view', 'delivery.calendar.view', 'delivery.articles.view', 'delivery.articles.edit', 'delivery.articles.submit', 'delivery.scores.view'];

    public static function allows(User $user, Workspace|int $workspace, string $key): bool
    {
        $role = $user->roleInWorkspace($workspace);
        if (! $role || ! isset(PermissionRegistry::all()[$key])) {
            return false;
        }
        if ($role === UserRole::SuperAdmin) {
            return $workspace instanceof Workspace ? (bool) $workspace->is_active : Workspace::whereKey($workspace)->where('is_active', true)->exists();
        }

        return self::granted($role, $key);
    }

    public static function abilities(User $user, Workspace|int $workspace): array
    {
        $role = $user->roleInWorkspace($workspace);
        if (! $role) {
            return [];
        }
        $grants = DB::table('role_permissions')->where('role', $role->value)->pluck('permission')->all();
        $abilities = [];
        foreach (PermissionRegistry::all() as $key => $item) {
            $abilities[$key] = $role === UserRole::SuperAdmin || self::granted($role, $key, $grants);
        }

        return $abilities;
    }

    public static function granted(UserRole $role, string $key, ?array $grants = null): bool
    {
        if ($role === UserRole::Employee) {
            return in_array($key, self::LEGACY, true);
        }
        $registry = PermissionRegistry::all();
        $required = [];
        while ($key) {
            $item = $registry[$key] ?? null;
            if (! $item || ! in_array($role->value, $item['defaults'], true)) {
                return false;
            }
            if ($item['configurable']) {
                $required[] = $key;
            }
            $key = $item['requires'];
        }
        if ($grants !== null) {
            return ! array_diff($required, $grants);
        }

        return ! $required || DB::table('role_permissions')->where('role', $role->value)->whereIn('permission', $required)->count() === count($required);
    }
}
