<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** A person makes the task of a request, and a Team Leader shows planned content. What clients see today stays visible. */
return new class extends Migration
{
    public function up(): void
    {
        // The first default marks every existing entry as visible; new ones start hidden.
        DB::statement('alter table content_calendar_entries add column visible_to_client boolean not null default true');
        DB::statement('alter table content_calendar_entries alter column visible_to_client set default false');

        DB::statement('alter table client_releases drop constraint client_releases_check');
        DB::statement("alter table client_releases add constraint client_releases_check check (type in ('survey', 'document', 'task', 'calendar') and status in ('waiting', 'released', 'declined', 'withdrawn') and (status <> 'released' or decided_at is not null))");

        DB::statement('alter table inbox_messages drop constraint inbox_messages_suggestion_check');
        DB::statement("alter table inbox_messages add constraint inbox_messages_suggestion_check check (suggested_action in ('approve', 'changes', 'clarify', 'task') and suggestion_status is not null or suggested_action is null)");

        DB::statement('alter table message_decisions drop constraint message_decisions_action_check');
        DB::statement("alter table message_decisions add constraint message_decisions_action_check check (action in ('approve', 'changes', 'clarify', 'dismiss', 'task') and outcome in ('confirmed', 'modified', 'clarification', 'dismissed') and (action in ('approve', 'changes')) = (from_stage is not null and to_stage is not null))");
    }

    public function down(): void
    {
        throw new RuntimeException('These records show what a client may see. Roll forward instead.');
    }
};
