<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Leads, proposal pages, outreach schedule, inbox and the approved outbox. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sales_type_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->string('company', 200);
            $table->string('website', 255)->nullable();
            // Normalised host, or the company name when there is no website. Prevents duplicates.
            $table->string('identity', 255);
            $table->string('country', 80)->nullable();
            $table->string('city', 120)->nullable();
            $table->string('industry', 120)->nullable();
            $table->string('contact_name', 160)->nullable();
            $table->string('email', 255)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('status', 30)->default('queued');
            $table->decimal('monthly_value', 12, 2)->nullable();
            $table->unsignedInteger('organic_traffic')->nullable();
            $table->unsignedInteger('organic_keywords')->nullable();
            $table->unsignedInteger('keyword_gap')->nullable();
            $table->text('notes')->nullable();
            $table->jsonb('extra')->nullable();
            $table->timestamp('last_contact_at')->nullable();
            $table->timestamp('won_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['workspace_id', 'identity']);
            $table->index(['workspace_id', 'status']);
        });

        Schema::create('lead_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->string('direction', 10);
            $table->string('channel', 20);
            $table->text('body');
            // How it left the portal: simulated, mail, external (sent elsewhere) or received.
            $table->string('delivery', 20);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('lead_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('slug', 120)->unique();
            $table->string('stage', 40);
            $table->string('stage_note', 300)->nullable();
            $table->jsonb('content')->nullable();
            $table->jsonb('semrush_snapshot')->nullable();
            $table->boolean('is_public')->default(false);
            $table->unsignedInteger('views')->default(0);
            $table->timestamp('first_viewed_at')->nullable();
            $table->timestamp('last_viewed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['workspace_id', 'stage']);
        });

        Schema::create('outreach_sends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('step')->default(1);
            $table->string('subject', 200);
            $table->text('body');
            $table->timestamp('scheduled_at')->nullable();
            $table->date('send_date')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('status', 20)->default('queued');
            $table->string('delivery', 20)->nullable();
            $table->string('failure', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            // One email per lead and step, whatever the queue retries.
            $table->unique(['lead_id', 'step']);
            $table->index(['workspace_id', 'status', 'scheduled_at']);
        });

        Schema::create('email_suppressions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('email', 255);
            $table->string('reason', 40);
            $table->timestamps();
            $table->unique(['workspace_id', 'email']);
        });

        Schema::create('inbox_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('article_id')->nullable()->constrained()->nullOnDelete();
            $table->string('channel', 20);
            $table->string('external_id', 191)->nullable();
            $table->string('from_name', 200);
            $table->string('from_address', 255)->nullable();
            $table->text('body');
            $table->string('category', 30)->nullable();
            $table->unsignedSmallInteger('confidence')->nullable();
            $table->string('triage_source', 20)->nullable();
            $table->boolean('needs_review')->default(true);
            $table->string('routing_note', 300)->nullable();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->text('draft_reply')->nullable();
            $table->string('status', 20)->default('open');
            $table->timestamp('received_at');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['workspace_id', 'channel', 'external_id']);
            $table->index(['workspace_id', 'assigned_to', 'status']);
        });

        Schema::create('outbox_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->foreignId('inbox_message_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('article_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source', 30);
            $table->string('source_key', 191)->nullable();
            $table->string('to', 255);
            $table->string('subject', 200);
            $table->text('body');
            $table->jsonb('document_ids')->nullable();
            $table->string('status', 20)->default('waiting');
            $table->string('held_reason', 300)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('delivery', 20)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            // The same automatic email (a report, a reminder) is drafted once.
            $table->unique(['workspace_id', 'source_key']);
            $table->index(['workspace_id', 'status']);
        });

        Schema::create('outbox_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('outbox_message_id')->constrained()->cascadeOnDelete();
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            // Approval covers exactly this recipient, subject, text and attachments.
            $table->string('content_hash', 64);
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason', 200)->nullable();
            $table->timestamps();
        });

        // The database itself refuses to mark a client email sent without a live approval.
        DB::unprepared(<<<'SQL'
            create or replace function outbox_requires_approval() returns trigger language plpgsql as $$
            begin
                if new.status = 'sent' and not exists (
                    select 1 from outbox_approvals a
                    join clients c on c.id = new.client_id
                    where a.outbox_message_id = new.id and a.revoked_at is null
                      and (tg_op = 'UPDATE' and old.status = 'sent' or a.approved_by = c.team_leader_id)
                ) then
                    raise exception 'A client email needs an approval from the responsible team leader before it is sent';
                end if;
                return new;
            end $$;
            create trigger outbox_requires_approval before insert or update on outbox_messages
                for each row execute function outbox_requires_approval();
        SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('This migration holds business data. Roll forward instead.');
    }
};
