<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A reminder about an invoice needs a Super Admin first and then the client's
 * Team Leader, for the same text. Only adds: the other checks stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outbox_messages', function (Blueprint $table) {
            $table->foreignId('invoice_id')->nullable()->constrained()->nullOnDelete();
            // 7, 14 or 21 days overdue. Empty for one that somebody asked for in between.
            $table->unsignedSmallInteger('reminder_step')->nullable();
            // The first approval. The one of the Team Leader stays in outbox_approvals.
            $table->foreignId('owner_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('owner_approved_at')->nullable();
            $table->string('owner_approved_hash', 64)->nullable();
            $table->boolean('owner_approved_live')->default(false);
        });

        // Reminders that exist already get their invoice and step from their key. Nothing else in them changes.
        DB::statement(<<<'SQL'
            update outbox_messages m set invoice_id = i.id, reminder_step = nullif(substring(m.source_key from '^invoice:[0-9]+:([0-9]{1,3})$'), '')::smallint
            from invoices i
            where m.source = 'invoice_reminder' and m.source_key ~ '^invoice:[0-9]+:' and i.id = substring(m.source_key from '^invoice:([0-9]+):')::bigint and i.workspace_id = m.workspace_id
        SQL);
        DB::statement('create unique index outbox_messages_reminder_once on outbox_messages (invoice_id, reminder_step) where reminder_step is not null');
        DB::statement('create index outbox_messages_invoice_id_index on outbox_messages (invoice_id) where invoice_id is not null');

        DB::unprepared(<<<'SQL'
            create or replace function outbox_reminder_needs_both() returns trigger language plpgsql security definer set search_path from current as $$
            begin
                if new.source <> 'invoice_reminder' then
                    return new;
                end if;
                if tg_op = 'UPDATE' and old.status = 'sent' then
                    if new.status <> 'sent' then
                        raise exception 'A reminder that was sent cannot be sent again';
                    end if;
                    return new;
                end if;
                if new.status = 'sent' and not exists (
                    select 1 from users u
                    join outbox_approvals a on a.outbox_message_id = new.id and a.revoked_at is null and a.live and a.content_hash = new.owner_approved_hash
                    join invoices i on i.id = new.invoice_id and i.workspace_id = new.workspace_id and i.status = 'issued'
                    where u.id = new.owner_approved_by and u.is_active and u.role = 'super_admin' and new.owner_approved_live
                ) then
                    raise exception 'A reminder needs a Super Admin and the Team Leader for the same text, and an unpaid invoice';
                end if;
                return new;
            end $$;
            create trigger outbox_reminder_needs_both before insert or update on outbox_messages
                for each row execute function outbox_reminder_needs_both();
        SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('This migration holds approvals. Roll forward instead.');
    }
};
