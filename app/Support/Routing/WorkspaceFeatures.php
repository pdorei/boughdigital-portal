<?php

namespace App\Support\Routing;

use App\Models\User;
use App\Models\Workspace;

/** The permission that opens each Portal 2027 page. The data behind a page is authorized again by its service. */
final class WorkspaceFeatures
{
    /** Staff pages. Any one of the listed permissions opens the page. */
    public const STAFF = [
        'sales' => ['sales.leads.view'],
        'inbox' => ['inbox.messages.view', 'inbox.outbox.view'],
        'action-plans' => ['delivery.action_plans.view'],
        'calendar' => ['delivery.calendar.update'],
        'pieces' => ['delivery.articles.view'],
        'my-work' => ['people.profile.view'],
        'links' => ['operations.competitors.view'],
        'content-types' => ['delivery.workflow.manage'],
        'uploads' => ['delivery.uploads.view'],
        'performance' => ['reporting.performance.view'],
        'reviews' => ['reporting.surveys.view'],
        'writers' => ['people.writers.view'],
        'training' => ['people.training.view', 'people.policies.view'],
        'updates' => ['people.updates.view'],
        'accounting' => ['money.invoices.view', 'money.writer_invoices.view'],
        'my-pay' => ['money.own_pay.view'],
    ];

    /** Client portal pages. */
    public const CLIENT = [
        'content-plan' => ['portal.content.view'],
        'action-plan' => ['portal.action_plan.view'],
        'requests' => ['portal.requests.view'],
        'ask' => ['portal.ask.view'],
        'survey' => ['portal.surveys.view'],
        'client-reports' => ['portal.reports.view'],
    ];

    public static function canOpen(User $user, Workspace $workspace, string $page): bool
    {
        return array_any(self::STAFF[$page] ?? self::CLIENT[$page] ?? [], fn (string $permission) => $user->hasPermission($permission, $workspace));
    }
}
