<?php

namespace App\Services\Authorization;

use App\Enums\ActivityEvent;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RolePermissionService
{
    public function __construct(private ActivityLogger $logger) {}

    public function read(User $actor, UserRole $role): array
    {
        abort_unless($actor->can('manage-roles'), 403);
        abort_unless(in_array($role, UserRole::workspaceRoles(), true), 404);
        $catalogue = PermissionRegistry::all();
        $eligible = PermissionRegistry::keys($role, true);
        $selected = DB::table('role_permissions')->where('role', $role->value)->whereIn('permission', $eligible)->orderBy('permission')->pluck('permission')->all();
        $history = ActivityLog::whereNull('workspace_id')->whereIn('action', [ActivityEvent::PermissionsChanged->value, ActivityEvent::PermissionsReset->value])
            ->where('details->role', $role->value)->with('user:id,name')->latest('id')->limit(10)->get()
            ->map(fn ($log) => ['actor' => $log->user?->name, 'time' => $log->created_at, 'action' => $log->action, 'added' => array_values(array_diff($log->details['after'], $log->details['before'])), 'removed' => array_values(array_diff($log->details['before'], $log->details['after']))]);

        return [
            'roles' => UserRole::options(true), 'role' => $role->value,
            'items' => array_values(array_intersect_key($catalogue, array_flip(PermissionRegistry::keys($role)))),
            'selected' => $selected, 'history' => $history,
            'revision' => hash('sha256', json_encode([$role, $catalogue, $selected], JSON_THROW_ON_ERROR)),
        ];
    }

    public function save(User $actor, UserRole $role, string $revision, ?array $permissions): array
    {
        return DB::transaction(function () use ($actor, $role, $revision, $permissions) {
            DB::select('select pg_advisory_xact_lock(48173, hashtext(?))', [$role->value]);
            $current = $this->read($actor, $role);
            abort_unless(hash_equals($current['revision'], $revision), 409, 'Permissions changed. Reload before saving.');
            $defaults = PermissionRegistry::keys($role, true);
            $next = $permissions ?? $defaults;
            if (array_diff($next, $defaults) || count($next) !== count(array_unique($next))) {
                throw ValidationException::withMessages(['permissions' => 'Select only eligible workspace permissions.']);
            }
            foreach ($next as $key) {
                $parent = PermissionRegistry::all()[$key]['requires'];
                if ($parent && ! in_array($parent, $next, true)) {
                    throw ValidationException::withMessages(['permissions' => "$key requires $parent."]);
                }
            }
            $before = $current['selected'];
            DB::table('role_permissions')->where('role', $role->value)->whereIn('permission', array_diff($before, $next))->delete();
            foreach (array_diff($next, $before) as $key) {
                DB::table('role_permissions')->insert(['role' => $role->value, 'permission' => $key, 'created_at' => now(), 'updated_at' => now()]);
            }
            $this->logger->log($permissions === null ? ActivityEvent::PermissionsReset : ActivityEvent::PermissionsChanged, null, $actor, null, ['role' => $role->value, 'before' => $before, 'after' => $next]);

            return $this->read($actor, $role);
        });
    }
}
