<?php

namespace App\Services\Security;

use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * PostgreSQL row-level security: the last line behind Laravel's own checks. It
 * covers workspace, client and ownership, and hides money, logins and leads
 * from roles without the permission. Which action a person may take on a row
 * stays in the policies.
 *
 * The owner role creates tables and these policies. The portal signs in to the
 * database as a second role that owns nothing, so the policies apply to it.
 * Switch on, off or inspect with `php artisan portal:rls`. See docs/postgresql-rls.md.
 */
final class RowLevelSecurity
{
    private const MANAGERS = "('system', 'admin')";

    private const STAFF = "('system', 'admin', 'team_leader', 'sales', 'writer', 'va', 'employee')";

    private const ROLE = '(select rls_role())';

    private const USER = '(select rls_user_id())';

    /** Tables without policies, and why. Every table must be here or in rules(). */
    public const EXCLUDED = [
        'users' => 'Sign-in has to find an account before anyone is known. Passwords are hashed and two-factor secrets encrypted.',
        'personal_access_tokens' => 'A token is looked up before its owner is known. Only hashes are stored.',
        'password_reset_tokens' => 'Used before sign-in. Only hashes are stored.', 'invitation_tokens' => 'Used before sign-in. Only hashes are stored.', 'magic_links' => 'Used before sign-in. Only hashes are stored.',
        'sessions' => 'Framework.', 'cache' => 'Framework.', 'cache_locks' => 'Framework.', 'jobs' => 'Framework.', 'job_batches' => 'Framework.', 'failed_jobs' => 'Framework.',
        'migrations' => 'Read-only for the portal role.',
        'service_usage' => 'Counts how much of a paid service was used. No client data.',
        'application_settings' => 'Platform settings read by every request. Secrets are encrypted.',
        'platform_integrations' => 'Platform keys read by services. Credentials are encrypted.',
    ];

    /** Tables the portal role may read but never change. */
    private const READ_ONLY = ['migrations'];

    /**
     * table => [who may read a row, who may write it (null: same as reading)].
     *
     * @return array<string, array{0: string, 1?: string|null, 2?: string|null}> read, write, insert
     */
    public static function rules(): array
    {
        $in = fn (string $roles) => self::ROLE.' in '.$roles;
        $space = fn (string $rule) => self::ROLE." = 'super_admin' or (workspace_id = (select rls_workspace_id()) and ($rule))";
        $granted = fn (string $column = 'client_id') => $in(self::MANAGERS)." or $column in (select rls_client_ids())";
        $can = fn (string $permission) => "(select rls_can('$permission'))";
        $staff = $in(self::STAFF);
        $parent = fn (string $column, string $table) => "$column in (select id from $table)";
        $platform = self::ROLE." = 'super_admin'";
        $own = 'user_id = '.self::USER;
        $me = self::USER;

        $clientRows = $space($granted());
        $clientStaff = $space("$staff and ({$granted()})");
        $staffRows = $space($staff);
        $leads = $space($can('sales.leads.view'));
        $upwork = "$platform or (select rls_mode()) = 'platform'";
        $contacts = self::ROLE." = 'super_admin' or (".$in("('system', 'admin', 'team_leader', 'writer', 'va', 'employee')").' and '.$parent('client_id', 'clients').')';
        // A writer reads only their own delivery work; older articles outside delivery stay readable, as in ArticlePolicy.
        $pieces = '('.$granted().') and ('.self::ROLE." <> 'writer' or stage is null or assigned_writer_id = $me)";
        $people = $space($in(self::MANAGERS).' or ('.self::ROLE." = 'team_leader' and ({$granted()}))");
        // A task without a client is also open to who assigned it and to the people added to it.
        $openTask = "client_id in (select rls_client_ids()) or assigned_to = $me or created_by = $me or (client_id is null and (assigned_by = $me or id in (select rls_added_task_ids())))";
        // The discussion asks for more than the task: whoever lost the client still sees a task of their own, never what was said about it.
        $team = $in("('system', 'admin', 'team_leader', 'writer', 'va', 'employee')");
        $discussed = "task_id in (select id from tasks where client_id is null or {$granted()})";
        $said = fn (string $who) => "task_message_id in (select id from task_messages where $who)";

        return [
            // Clients and their work.
            'clients' => [$space($granted('id'))],
            'articles' => [$space($pieces)], 'content_calendar_entries' => [$clientRows], 'content_pillars' => [$clientRows],
            'tracked_keywords' => [$clientRows], 'client_metrics' => [$clientRows], 'page_metrics' => [$clientRows], 'client_syncs' => [$clientRows], 'surveys' => [$clientRows], 'ask_messages' => [$clientRows],
            'keyword_positions' => [$space($parent('tracked_keyword_id', 'tracked_keywords'))],
            'domain_snapshots' => [$clientStaff], 'client_reviews' => [$clientStaff], 'site_crawls' => [$clientStaff], 'link_prospects' => [$staffRows], 'link_records' => [$clientStaff], 'crawl_pages' => [$space("$staff and ".$parent('site_crawl_id', 'site_crawls'))], 'client_releases' => [$clientStaff], 'outbox_messages' => [$clientStaff],
            'outbox_approvals' => [$space("$staff and ".$parent('outbox_message_id', 'outbox_messages'))],
            'tasks' => [$space($in(self::MANAGERS)." or ($staff and ($openTask)) or (".self::ROLE." = 'client' and visible_to_client and client_id in (select rls_client_ids()))")],
            // The staff discussion. Never for Sales or Client accounts. People write in their own name only; adding someone else is done for the workspace, after the checks.
            'task_messages' => [$space("$team and $discussed"), $space($in("('system')")." or ($team and $own and $discussed)")],
            'task_people' => [$space("$team and ($own or $discussed)"), $space($in("('system')")." or ($team and $own)")],
            'task_mentions' => [$space("$team and ".$said('true')), $space($in("('system')")." or ($team and ".$said($own).')')],
            'task_message_files' => [$space("$team and ".$said('true')), $space($in("('system')")." or ($team and ".$said($own).')')],
            // A client also reads back what they sent themselves. Their upload is written for the workspace, after the checks.
            'documents' => [$space("({$granted()}) and ($staff or visible_to_client or from_client)"), $space("({$granted()}) and ($staff or visible_to_client)")],
            // Who may open the task and is responsible for the work sees everyone's hours; others only their own.
            'time_entries' => [$space("$staff and ".$parent('task_id', 'tasks').' and ('.$in("('system', 'admin', 'team_leader')")." or $own)"), $space("$staff and ".$parent('task_id', 'tasks').' and ('.$in(self::MANAGERS)." or $own)")],
            'article_transitions' => [$space($parent('article_id', 'articles'))],
            'article_comments' => [$space($parent('article_id', 'articles')." and ($staff or from_client)")],
            'article_versions' => [$space("$staff and ".$parent('article_id', 'articles'))],
            'article_collaborations' => [$space("$staff and ".$parent('article_id', 'articles'))],
            'brief_versions' => [$space("$staff and ".$parent('article_id', 'articles'))],
            'content_generations' => [$space("$staff and ({$granted()}) and (article_id is null or ".$parent('article_id', 'articles').')')],
            'article_scores' => [$space("$staff and ".$parent('article_id', 'articles'))],
            'client_contacts' => [$people], 'client_competitors' => [$contacts], 'client_ai_configs' => [$contacts], 'client_integrations' => [$contacts],
            'inbox_messages' => [$space($in(self::MANAGERS)." or ($staff and (assigned_to = $me or created_by = $me)) or (".self::ROLE." = 'team_leader' and client_id in (select rls_client_ids())) or (".self::ROLE." = 'client' and created_by = $me)")],

            // Decisions are added and read, never changed.
            'message_decisions' => [$space("$staff and ".$parent('inbox_message_id', 'inbox_messages')), $platform, $space("$staff and ".$parent('inbox_message_id', 'inbox_messages'))],
            'message_files' => [$space("$staff and (".$parent('inbox_message_id', 'inbox_messages').' or '.$parent('lead_message_id', 'lead_messages').' or inbox_message_id in (select inbox_message_id from lead_messages where inbox_message_id is not null))')],

            'content_types' => [$space(self::ROLE.' is not null'), $space($in(self::MANAGERS))],

            // Money and logins.
            'client_commercials' => [$space($can('commercial.terms.view'))],
            'client_access_details' => [$space($can('commercial.access.view')." and ({$granted()})")],
            'invoices' => [$space($can('money.invoices.view'))],
            'invoice_lines' => [$space($can('money.invoices.view'))],
            'cost_entries' => [$space($can('money.revenue.view'))],
            'invoice_settings' => [$space($can('money.invoices.view'))], 'xero_records' => [$space($can('money.revenue.view'))],
            'writer_invoices' => [$space($can('money.writer_invoices.view')." or $own")],
            'writer_invoice_events' => [$space($parent('writer_invoice_id', 'writer_invoices'))],
            'writer_profiles' => [$space($can('people.writers.view')." or $own")],
            // The quality process and its internal notes stay hidden from the writer, also for the database.
            'writer_steps' => [$space($in("('system')").' or '.$can('people.writers.view'))],
            'writer_awards' => [$space($in("('system')").' or '.$can('people.writers.view')." or $own"), $space($can('people.writers.update'))],
            'ai_runs' => [$space($can('reporting.ai_costs.view'))." or (workspace_id is null and (select rls_mode()) = 'platform')"],

            // Sales.
            'leads' => [$leads],
            // The conversation from before someone was a client is part of that client's record.
            'lead_messages' => [$space($can('sales.leads.view')." or ($staff and client_id is not null and ({$granted()}))"), $leads], 'lead_proposals' => [$leads], 'outreach_sends' => [$leads],
            // Approvals are added in one's own name and read, never changed.
            'outreach_approvals' => [$leads, $platform, $space($can('sales.schedule.update')." and approved_by = $me")],
            'email_suppressions' => [$leads], 'email_templates' => [$leads], 'lead_import_profiles' => [$leads],

            // Shared by the staff of a workspace.
            'sales_types' => [$staffRows], 'document_types' => [$staffRows], 'task_categories' => [$staffRows],
            'training_modules' => [$staffRows], 'training_results' => [$staffRows], 'policies' => [$staffRows], 'policy_versions' => [$staffRows], 'policy_reads' => [$staffRows],
            'news_items' => [$staffRows], 'update_sources' => [$staffRows],

            // One person's own rows.
            'user_notifications' => [$space($in("('system')")." or $own")],
            // What Claude did for someone: added with their own call, never changed, removed by the nightly clean-up.
            'mcp_calls' => [$space($in(self::MANAGERS)." or $own"), $space($in("('system')")), $space($own)],

            // Who belongs where. Everyone sees their own; only managers change them.
            'workspace_user' => ["$own or ".$space(self::ROLE.' is not null'), $space($in(self::MANAGERS))],
            'user_client_access' => ["$own or ".$space($staff), $space($in(self::MANAGERS))],
            'workspaces' => ['true', "$platform or (id = (select rls_workspace_id()) and ".$in(self::MANAGERS).')', $platform],

            // History. Anyone may add a line for their own workspace; reading follows client access.
            'activity_log' => [
                $space($in(self::MANAGERS)." or ($staff and client_id in (select rls_client_ids()))"), $platform,
                "workspace_id is null or $platform or rls_member_of(workspace_id)",
            ],

            // Platform configuration: everyone's requests read it, only a Super Admin changes it.
            'role_permissions' => ['true', $platform], 'fx_rates' => ['true', $upwork], 'prompts' => ['true', $upwork], 'prompt_versions' => ['true', $upwork],

            // Upwork stays with Super Admins and its own jobs.
            'retention_runs' => [$upwork], 'upwork_runs' => [$upwork], 'upwork_jobs' => [$upwork], 'upwork_job_decisions' => [$upwork], 'upwork_proposals' => [$upwork],
            'upwork_api_usage' => [$upwork], 'upwork_categories' => [$upwork], 'upwork_samples' => [$upwork],
        ];
    }

    /** @return list<string> everything needed to switch it on; safe to run again */
    public static function install(string $schema, string $role): array
    {
        [$schema, $role] = [self::name($schema), self::name($role)];
        $sql = [
            "revoke all on schema $schema from public", "revoke create on schema $schema from $role", "grant usage on schema $schema to $role",
            "revoke all on all tables in schema $schema from public, $role",
            ...self::functions($schema, $role),
            "grant usage, select on all sequences in schema $schema to $role",
        ];
        foreach (array_keys(self::EXCLUDED) as $table) {
            $sql[] = 'grant '.(in_array($table, self::READ_ONLY, true) ? 'select' : 'select, insert, update, delete')." on $schema.$table to $role";
        }
        foreach (self::rules() as $table => $rule) {
            [$read, $write, $insert] = [$rule[0], $rule[1] ?? $rule[0], $rule[2] ?? $rule[1] ?? $rule[0]];
            array_push($sql, ...self::dropPolicies($schema, $table));
            $sql[] = "alter table $schema.$table enable row level security";
            $sql[] = "create policy portal_read on $schema.$table for select to $role using ($read)";
            $sql[] = "create policy portal_insert on $schema.$table for insert to $role with check ($insert)";
            $sql[] = "create policy portal_update on $schema.$table for update to $role using ($write) with check ($write)";
            $sql[] = "create policy portal_delete on $schema.$table for delete to $role using ($write)";
            $sql[] = "grant select, insert, update, delete on $schema.$table to $role";
        }

        return $sql;
    }

    /** @return list<string> removes the policies and leaves every row, table and grant as it is */
    public static function uninstall(string $schema): array
    {
        $schema = self::name($schema);
        $sql = [];
        foreach (array_keys(self::rules()) as $table) {
            array_push($sql, ...self::dropPolicies($schema, $table));
            $sql[] = "alter table $schema.$table disable row level security";
        }

        return $sql;
    }

    /** @return list<string> problems; empty when the portal really is limited by the policies */
    public static function problems(Connection $connection): array
    {
        $role = $connection->selectOne('select current_user as name, r.rolsuper, r.rolbypassrls from pg_roles r where r.rolname = current_user');
        $tables = collect($connection->select("select c.relname as name, c.relrowsecurity as enabled, c.relforcerowsecurity as forced, pg_has_role(current_user, c.relowner, 'usage') as owned,
            (select count(*) from pg_policy p where p.polrelid = c.oid) as policies from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = current_schema() and c.relkind in ('r', 'p')"))->keyBy('name');
        $problems = [];
        if ($role->rolsuper || $role->rolbypassrls) {
            $problems[] = "The database role $role->name ignores row-level security.";
        }
        $rules = self::rules();
        foreach ($tables as $name => $table) {
            if (! isset($rules[$name]) && ! isset(self::EXCLUDED[$name])) {
                $problems[] = "Table $name has no rule. Add it to RowLevelSecurity.";
            } elseif (isset($rules[$name]) && (! $table->enabled || $table->policies < 4)) {
                $problems[] = "Table $name is not protected.";
            } elseif (isset($rules[$name]) && $table->owned && ! $table->forced) {
                $problems[] = "The role $role->name owns table $name, so its policies do not apply.";
            }
        }

        return $problems;
    }

    /**
     * These read memberships as the owner, so a policy can ask about them
     * without asking itself. They answer only about the current context.
     *
     * @return list<string>
     */
    private static function functions(string $schema, string $role): array
    {
        $path = "set search_path = $schema, pg_temp";
        $define = fn (string $name, string $returns, string $body, bool $definer = true) => "create or replace function $schema.$name returns $returns language sql stable ".($definer ? 'security definer ' : '')."$path as \$\$ $body \$\$";
        $functions = [
            'rls_mode()' => ['text', "select coalesce(current_setting('app.mode', true), '')", false],
            'rls_user_id()' => ['bigint', "select nullif(current_setting('app.user_id', true), '')::bigint", false],
            'rls_workspace_id()' => ['bigint', "select nullif(current_setting('app.workspace_id', true), '')::bigint", false],
            'rls_role()' => ['text', "select case rls_mode()
                when 'workspace' then case when rls_workspace_id() is not null then 'system' end
                when 'user' then coalesce(
                    (select 'super_admin' from users u where u.id = rls_user_id() and u.is_active and u.role = 'super_admin'),
                    (select m.role from workspace_user m join users u on u.id = m.user_id join workspaces w on w.id = m.workspace_id
                        where m.user_id = rls_user_id() and m.workspace_id = rls_workspace_id() and m.is_active and u.is_active and w.is_active))
                end"],
            'rls_client_ids()' => ['setof bigint', "select a.client_id from user_client_access a join clients c on c.id = a.client_id and c.workspace_id = a.workspace_id
                where a.user_id = rls_user_id() and a.workspace_id = rls_workspace_id() and rls_role() in ('team_leader', 'writer', 'va', 'client', 'employee')"],
            'rls_added_task_ids()' => ['setof bigint', "select p.task_id from task_people p where p.user_id = rls_user_id() and p.workspace_id = rls_workspace_id() and p.added_at is not null and rls_role() in ('admin', 'team_leader', 'writer', 'va', 'employee')"],
            'rls_can(permission text)' => ['boolean', "select rls_role() in ('system', 'super_admin') or exists (select 1 from role_permissions p where p.role = rls_role() and p.permission = rls_can.permission)"],
            'rls_member_of(workspace bigint)' => ['boolean', "select (rls_mode() = 'workspace' and workspace = rls_workspace_id())
                or exists (select 1 from workspace_user m where m.user_id = rls_user_id() and m.workspace_id = rls_member_of.workspace)"],
            // The only question a visitor without an account may ask: which workspace a shared page belongs to.
            'rls_proposal_workspace(page text)' => ['bigint', 'select p.workspace_id from lead_proposals p where p.slug = rls_proposal_workspace.page and p.is_public'],
        ];
        $sql = [];
        foreach ($functions as $name => $function) {
            $sql[] = $define($name, $function[0], $function[1], $function[2] ?? true);
            $signature = preg_replace('/\w+ (text|bigint)/', '$1', $name);
            $sql[] = "revoke all on function $schema.$signature from public";
            $sql[] = "grant execute on function $schema.$signature to $role";
        }

        return $sql;
    }

    /** @return list<string> */
    private static function dropPolicies(string $schema, string $table): array
    {
        return array_map(fn (string $policy) => "drop policy if exists portal_$policy on $schema.$table", ['read', 'insert', 'update', 'delete']);
    }

    private static function name(string $value): string
    {
        return preg_match('/^[a-z_][a-z0-9_]*$/', $value) ? $value : throw new InvalidArgumentException('Unexpected database name.');
    }
}
