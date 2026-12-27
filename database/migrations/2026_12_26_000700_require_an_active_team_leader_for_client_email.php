<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The database already refused to send without the Team Leader's approval.
     * Now that person must also still be one. The check runs with the rights of
     * the table owner, so row-level security cannot hide a row from it.
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function outbox_requires_approval() returns trigger language plpgsql security definer set search_path from current as $$
            begin
                if new.status = 'sent' and not (tg_op = 'UPDATE' and old.status = 'sent') and not exists (
                    select 1 from outbox_approvals a
                    join clients c on c.id = new.client_id and c.team_leader_id = a.approved_by
                    join users u on u.id = a.approved_by and u.is_active
                    join workspace_user m on m.user_id = u.id and m.workspace_id = new.workspace_id and m.is_active and m.role = 'team_leader'
                    join user_client_access g on g.user_id = u.id and g.client_id = c.id
                    where a.outbox_message_id = new.id and a.revoked_at is null
                ) then
                    raise exception 'A client email needs an approval from the responsible team leader before it is sent';
                end if;
                return new;
            end $$;
        SQL);
    }

    public function down(): void
    {
        // The stricter check is safe to keep with older code.
    }
};
