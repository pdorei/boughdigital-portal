<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps client messages of test mode apart from real ones. Existing rows are
 * not changed, and outbox_requires_approval stays exactly as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outbox_messages', function (Blueprint $table) {
            // When test mode recorded it. sent_at is for messages that really left.
            $table->timestamp('simulated_at')->nullable();
            // When the answer became readable in the client's own portal, which is real in test mode too.
            $table->timestamp('portal_at')->nullable();
        });
        // Given while real sending was on. An earlier approval never lets a message leave.
        Schema::table('outbox_approvals', fn (Blueprint $table) => $table->boolean('live')->default(false));

        // A second check beside the first one, with the same conditions for the Team Leader.
        DB::unprepared(<<<'SQL'
            create or replace function outbox_requires_current_approval() returns trigger language plpgsql security definer set search_path from current as $$
            declare
                leaves boolean := new.status = 'sent' and not (tg_op = 'UPDATE' and old.status = 'sent');
                shown boolean := new.portal_at is not null and not (tg_op = 'UPDATE' and old.portal_at is not null);
            begin
                if (leaves or shown) and not exists (
                    select 1 from outbox_approvals a
                    join clients c on c.id = new.client_id and c.team_leader_id = a.approved_by
                    join users u on u.id = a.approved_by and u.is_active
                    join workspace_user m on m.user_id = u.id and m.workspace_id = new.workspace_id and m.is_active and m.role = 'team_leader'
                    join user_client_access g on g.user_id = u.id and g.client_id = c.id
                    where a.outbox_message_id = new.id and a.revoked_at is null and (a.live or not leaves)
                ) then
                    raise exception 'A client message needs a current approval from the responsible team leader';
                end if;
                return new;
            end $$;
            create trigger outbox_requires_current_approval before insert or update on outbox_messages
                for each row execute function outbox_requires_current_approval();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('drop trigger if exists outbox_requires_current_approval on outbox_messages; drop function if exists outbox_requires_current_approval();');
        Schema::table('outbox_messages', fn (Blueprint $table) => $table->dropColumn(['simulated_at', 'portal_at']));
        Schema::table('outbox_approvals', fn (Blueprint $table) => $table->dropColumn('live'));
    }
};
