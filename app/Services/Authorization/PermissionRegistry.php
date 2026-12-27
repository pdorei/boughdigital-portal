<?php

namespace App\Services\Authorization;

use App\Enums\UserRole;
use Illuminate\Support\Str;

final class PermissionRegistry
{
    private const STAFF = ['admin', 'team_leader', 'writer', 'va'];

    private const LEADS = ['admin', 'team_leader'];

    private const ADMIN = ['admin'];

    // Only implemented actions. Eligibility is capped at the approved baseline.
    public static function all(): array
    {
        static $registry;
        if ($registry !== null) {
            return $registry;
        }
        $items = [];
        $add = function (string $prefix, string $subject, array $actions, string $description, ?string $parent = null, bool $fixed = false) use (&$items) {
            foreach ($actions as $action => $roles) {
                $key = "$prefix.$action";
                $requires = $action === 'view' || ! isset($actions['view']) ? $parent : "$prefix.view";
                $items[$key] = [
                    'key' => $key, 'module' => Str::before($prefix, '.') === 'workspace' ? 'Workspace Administration' : ucfirst(Str::before($prefix, '.')),
                    'label' => Str::ucfirst(str_replace('_', ' ', $action)).' '.$subject,
                    'description' => $description, 'scope' => 'workspace', 'configurable' => ! $fixed,
                    'defaults' => $roles, 'requires' => $requires,
                    // Roles a Super Admin may grant this to. Wider than the defaults only for opt-in permissions.
                    'eligible' => [...$roles, ...(Portal2027Grants::OPTIONAL[$key] ?? [])],
                ];
            }
        };
        $manage = ['view' => self::STAFF, 'create' => self::LEADS, 'update' => self::LEADS, 'delete' => self::ADMIN];
        $admin = ['view' => self::STAFF, 'create' => self::ADMIN, 'update' => self::ADMIN, 'delete' => self::ADMIN];
        $client = 'workspace.clients.view';
        $add('workspace.directory', 'client directory', ['view' => ['client']], 'Only explicitly shared names and websites. Disabling this leaves Clients with an empty workspace page.');
        $add('workspace.clients', 'clients', $admin, 'Client access limits still apply. Records with history retain deletion safeguards.');
        $add('workspace.members', 'members', ['view' => self::ADMIN, 'add' => self::ADMIN, 'update' => self::ADMIN, 'deactivate' => self::ADMIN, 'remove' => self::ADMIN], 'Protected team administration and client grants. Cannot change global accounts.', null, true);
        $add('workspace.settings', 'workspace settings', ['view' => self::STAFF, 'update' => self::ADMIN], 'Workspace time zone and display formats only.');
        $add('workspace.activity', 'workspace activity', ['view' => self::ADMIN], 'Workspace-wide audit history.');
        $add('operations.client_activity', 'client activity', ['view' => self::STAFF], 'History for accessible clients.', $client);
        $add('operations.tasks', 'tasks', $manage + ['change_status' => self::STAFF], 'Only visible work. Contributors may change status on assigned tasks.');
        $add('operations.documents', 'documents', ['view' => self::STAFF, 'upload' => self::LEADS, 'link' => self::LEADS, 'download' => self::STAFF, 'update' => self::LEADS, 'delete' => self::ADMIN], 'Client files and links. Download controls access to uploaded files.', $client);
        $add('operations.competitors', 'competitors', $manage, 'Competitor records and logos for accessible clients.', $client);
        $add('operations.ai_config', 'AI configuration', ['view' => self::STAFF, 'update' => self::LEADS, 'delete' => self::ADMIN], 'Client-specific AI configuration.', $client);
        $add('operations.integrations', 'client integrations', $admin + ['disconnect' => self::ADMIN], 'Provider connections. Existing credentials are never displayed.', $client);
        $add('delivery.pillars', 'content pillars', $manage, 'Editorial topics for accessible clients.', $client);
        $add('delivery.calendar', 'calendar entries', $manage, 'Editorial planning for accessible clients.', $client);
        $add('delivery.articles', 'articles', ['view' => self::STAFF, 'create' => self::LEADS, 'edit' => self::STAFF, 'assign' => self::LEADS, 'submit' => self::STAFF, 'approve' => self::LEADS, 'publish' => self::LEADS, 'review' => self::LEADS, 'delete' => self::ADMIN], 'Contributors can edit assigned drafts and submit for review. Publication records status only.', $client);
        $add('delivery.scores', 'article scores', ['view' => self::STAFF, 'record' => self::LEADS], 'Score history and human or supplied AI results for accessible articles.', 'delivery.articles.view');

        foreach (Portal2027Grants::groups() as $prefix => $group) {
            $add($prefix, $group['subject'], $group['actions'], $group['description'], $group['parent']);
        }

        return $registry = $items;
    }

    /** Every permission the role may hold, including opt-in ones that are off by default. */
    public static function keys(UserRole $role, bool $configurableOnly = false): array
    {
        return array_keys(array_filter(self::all(), fn ($p) => in_array($role->value, $p['eligible'], true) && (! $configurableOnly || $p['configurable'])));
    }

    /** The configurable permissions a role receives by default and after a reset. */
    public static function defaultKeys(UserRole $role): array
    {
        return array_keys(array_filter(self::all(), fn ($p) => $p['configurable'] && in_array($role->value, $p['defaults'], true)));
    }
}
