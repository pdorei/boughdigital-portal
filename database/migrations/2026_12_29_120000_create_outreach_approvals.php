<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who approved which exact email to a lead, with the page it links to. Nothing existing is changed: emails that
 * wait without an approval are held by the portal and shown for review.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outreach_approvals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('outreach_send_id')->constrained()->cascadeOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            // Stays when the account is deleted.
            $table->string('approver_name');
            $table->timestamp('approved_at');
            $table->string('subject', 200);
            $table->text('body');
            // The text of the proposal page, when the email links to it.
            $table->jsonb('page')->nullable();
            // Given while real sending was on. An approval of test mode never lets an email leave.
            $table->boolean('live')->default(false);
            $table->timestamps();
        });

        DB::unprepared(<<<'SQL'
            create or replace function outreach_send_approved(send outreach_sends) returns boolean language sql stable security definer set search_path from current as $$
                select coalesce((select w.settings->'sales'->>'review' = 'false' from workspaces w where w.id = send.workspace_id), false) or exists (
                    select 1 from outreach_approvals a
                    join users u on u.id = a.approved_by and u.is_active
                    where a.outreach_send_id = send.id and a.subject = send.subject and a.body = send.body and (a.live or not send.live)
                    and (u.role = 'super_admin' or exists (select 1 from workspace_user m where m.user_id = u.id and m.workspace_id = send.workspace_id and m.is_active))
                    and a.page is not distinct from (select p.content::jsonb from lead_proposals p where p.lead_id = send.lead_id and position('/p/' || p.slug in send.subject || ' ' || send.body) > 0)
                )
            $$;
            create or replace function outreach_requires_approval() returns trigger language plpgsql security definer set search_path from current as $$
            begin
                -- Checked when it starts to leave. After that the page may change, the text of the email may not.
                if new.status in ('sending', 'sent', 'simulated')
                    and (tg_op = 'INSERT' or old.status not in ('sending', 'sent', 'simulated') or new.subject <> old.subject or new.body <> old.body)
                    and not outreach_send_approved(new) then
                    raise exception 'An email to a lead needs an approval of its exact text';
                end if;
                return new;
            end $$;
            create trigger outreach_requires_approval before insert or update on outreach_sends
                for each row execute function outreach_requires_approval();
        SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('These records show who approved what. Roll forward instead.');
    }
};
