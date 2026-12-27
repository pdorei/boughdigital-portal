<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds the Portal 2027 permissions and their default grants. Existing rows are
 * never changed or removed, so grants customised by a Super Admin are kept.
 *
 * Keys with no role ('') exist but are granted to nobody by default.
 */
return new class extends Migration
{
    // Frozen at cutover, like the original baseline.
    private const GRANTS = [
        'admin,sales' => [
            'sales.leads.view',
            'sales.leads.create',
            'sales.leads.update',
            'sales.leads.import',
            'sales.leads.convert',
            'sales.types.view',
            'sales.proposals.view',
            'sales.proposals.create',
            'sales.proposals.update',
            'sales.schedule.view',
            'sales.schedule.update',
            'sales.finder.view',
            'sales.finder.run',
        ],
        'admin' => [
            'sales.leads.delete',
            'sales.types.manage',
            'commercial.terms.view',
            'commercial.terms.update',
            'commercial.access.reveal',
            'commercial.access.update',
            'people.writers.update',
            'people.training.manage',
            'people.policies.manage',
            'money.invoices.view',
            'money.invoices.create',
            'money.invoices.update',
            'money.invoices.remind',
            'money.writer_invoices.view',
            'money.writer_invoices.review',
            'money.payments.view',
            'money.revenue.view',
            'reporting.agency.view',
            'reporting.satisfaction.update',
            'reporting.ai_costs.view',
        ],
        'admin,sales,team_leader' => [
            'inbox.messages.view',
            'inbox.messages.create',
            'inbox.messages.reply',
            'inbox.messages.reassign',
        ],
        'admin,team_leader' => [
            'inbox.outbox.view',
            'inbox.outbox.create',
            'commercial.offers.view',
            'commercial.access.view',
            'delivery.workflow.manage',
            'delivery.action_plans.view',
            'people.writers.view',
            'people.updates.manage',
            'reporting.performance.view',
            'reporting.performance.update',
            'reporting.satisfaction.view',
            'reporting.surveys.view',
            'reporting.surveys.send',
        ],
        'team_leader' => [
            'inbox.outbox.approve',
        ],
        'admin,team_leader,writer,va' => [
            'delivery.workflow.view',
            'delivery.comments.view',
            'delivery.comments.create',
        ],
        'admin,team_leader,va' => [
            'delivery.uploads.view',
            'delivery.uploads.record',
        ],
        'writer' => [
            'people.profile.view',
            'people.profile.update',
            'money.own_pay.view',
            'money.own_pay.submit',
        ],
        'admin,sales,team_leader,writer,va' => [
            'people.training.view',
            'people.policies.view',
            'people.updates.view',
        ],
        '' => [
            'money.payments.approve',
        ],
        'client' => [
            'portal.overview.view',
            'portal.content.view',
            'portal.content.approve',
            'portal.action_plan.view',
            'portal.requests.view',
            'portal.requests.create',
            'portal.ask.view',
            'portal.surveys.view',
            'portal.surveys.respond',
            'portal.reports.view',
        ],
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            $existing = DB::selectOne("select pg_get_constraintdef(oid) as definition from pg_constraint where conname = 'role_permissions_permission_check' and connamespace = current_schema()::regnamespace");
            preg_match_all("/'([a-z_.]+)'/", (string) $existing?->definition, $match);
            $keys = array_unique([...$match[1], ...array_merge(...array_values(self::GRANTS))]);
            $list = implode(', ', array_map(fn (string $key) => DB::getPdo()->quote($key), $keys));

            DB::statement('alter table role_permissions drop constraint if exists role_permissions_permission_check');
            DB::statement("alter table role_permissions add constraint role_permissions_permission_check check (permission in ($list))");

            $rows = [];
            foreach (self::GRANTS as $roles => $permissions) {
                foreach (array_filter(explode(',', $roles)) as $role) {
                    foreach ($permissions as $permission) {
                        $rows[] = compact('role', 'permission') + ['created_at' => now(), 'updated_at' => now()];
                    }
                }
            }
            DB::table('role_permissions')->insertOrIgnore($rows);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Keep configured grants intact. Restore a compatible release or roll forward.');
    }
};
