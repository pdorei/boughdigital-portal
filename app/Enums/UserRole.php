<?php

namespace App\Enums;

enum UserRole: string
{
    case SuperAdmin = 'super_admin';
    case Admin = 'admin';
    case Sales = 'sales';
    case TeamLeader = 'team_leader';
    case Writer = 'writer';
    case Va = 'va';
    case Client = 'client';

    // Existing assignments only. Retire after a separately approved migration.
    case Employee = 'employee';

    public function label(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Super Admin',
            self::Admin => 'Admin',
            self::Sales => 'Sales',
            self::Client => 'Client',
            self::TeamLeader => 'Team Leader',
            self::Employee => 'Employee',
            self::Writer => 'Writer',
            self::Va => 'VA',
        };
    }

    /**
     * Roles a workspace can assign to its members.
     *
     * @return array<int, self>
     */
    public static function workspaceRoles(): array
    {
        return [self::Admin, self::Sales, self::TeamLeader, self::Writer, self::Va, self::Client];
    }

    /** @return list<self> Roles approved for the internal workspace and its APIs. */
    public static function internalRoles(): array
    {
        return [self::Admin, self::TeamLeader, self::Writer, self::Va, self::Employee];
    }

    /** @return list<self> Roles with approved features. Other roles can still select their workspace. */
    public static function portalRoles(): array
    {
        return [...self::internalRoles(), self::Sales, self::Client];
    }

    public function hasInternalAccess(): bool
    {
        return $this === self::SuperAdmin || in_array($this, self::internalRoles(), true);
    }

    public static function options(bool $workspaceOnly = false, bool $includeLegacy = false): array
    {
        $roles = self::workspaceRoles();
        if (! $workspaceOnly) {
            array_unshift($roles, self::SuperAdmin);
        }
        if ($includeLegacy) {
            $roles[] = self::Employee;
        }

        return array_map(fn (self $role) => ['value' => $role->value, 'label' => $role->label()], $roles);
    }

    public function canManageWorkspace(): bool
    {
        return in_array($this, [self::SuperAdmin, self::Admin], true);
    }

    public function canManageTasks(): bool
    {
        return in_array($this, [self::SuperAdmin, self::Admin, self::TeamLeader], true);
    }

    /** @return list<self> Workspace roles that reach every client without individual grants. */
    public static function allClientRoles(): array
    {
        return array_values(array_filter(self::workspaceRoles(), fn (self $role) => $role->canAccessAllWorkspaceClients()));
    }

    /** Client scope only. The action itself still needs its own permission. */
    public function canAccessAllWorkspaceClients(): bool
    {
        return in_array($this, [self::SuperAdmin, self::Admin], true);
    }
}
