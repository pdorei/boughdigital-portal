<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The columns and tables the last open 2027 requirements need. Nothing existing is changed or removed. */
return new class extends Migration
{
    /** Tables that did not record who added a row. */
    private const AUTHORED = ['content_calendar_entries', 'content_pillars', 'client_contacts', 'client_competitors', 'client_ai_configs', 'client_integrations', 'task_categories', 'content_types', 'keyword_positions', 'invoice_lines'];

    /** Tables that only named their client. */
    private const CLIENT_ONLY = ['client_contacts', 'client_competitors', 'client_ai_configs', 'client_integrations'];

    public function up(): void
    {
        foreach (self::AUTHORED as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete());
        }
        foreach (self::CLIENT_ONLY as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->foreignId('workspace_id')->nullable()->index()->constrained()->cascadeOnDelete());
            DB::statement("update $name set workspace_id = clients.workspace_id from clients where clients.id = $name.client_id");
            DB::statement("alter table $name alter column workspace_id set not null");
        }

        Schema::table('clients', fn (Blueprint $table) => $table->jsonb('other_domains')->nullable());

        // A lead's conversation follows it when it becomes a client.
        Schema::table('lead_messages', fn (Blueprint $table) => $table->foreignId('client_id')->nullable()->index()->constrained()->nullOnDelete());
        DB::statement('update lead_messages set client_id = leads.client_id from leads where leads.id = lead_messages.lead_id and leads.client_id is not null');

        Schema::create('message_files', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('inbox_message_id')->nullable()->index()->constrained()->cascadeOnDelete();
            $table->foreignId('lead_message_id')->nullable()->index()->constrained()->cascadeOnDelete();
            $table->string('storage_disk', 40);
            $table->string('storage_path', 500);
            $table->string('original_name', 255);
            $table->string('mime_type', 160)->nullable();
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        DB::statement('alter table message_files add constraint message_files_one_message check (num_nonnulls(inbox_message_id, lead_message_id) = 1)');

        Schema::table('inbox_messages', fn (Blueprint $table) => $table->unsignedSmallInteger('tone')->nullable());

        Schema::table('tracked_keywords', function (Blueprint $table): void {
            $table->decimal('cpc', 10, 2)->nullable();
            $table->string('cluster', 120)->nullable();
            $table->string('gap_type', 20)->nullable();
            $table->jsonb('competitor_positions')->nullable();
        });
        DB::statement("alter table tracked_keywords add constraint tracked_keywords_gap_type_check check (gap_type in ('shared', 'missing', 'untapped', 'unique'))");

        // Entries the planner proposed may be replaced by the planner; entries people wrote never are.
        Schema::table('content_calendar_entries', fn (Blueprint $table) => $table->string('source', 12)->default('person'));

        // What the portal used of a paid service in a month, so a limit can stop it.
        Schema::create('service_usage', function (Blueprint $table): void {
            $table->id();
            $table->string('service', 40);
            $table->date('month');
            $table->unsignedBigInteger('units')->default(0);
            $table->timestamps();
            $table->unique(['service', 'month']);
        });

        Schema::table('articles', function (Blueprint $table): void {
            $table->string('brief_doc_url', 2048)->nullable();
            $table->string('draft_doc_url', 2048)->nullable();
            $table->unsignedInteger('expected_volume')->nullable();
        });

        Schema::table('document_types', fn (Blueprint $table) => $table->foreignId('prompt_id')->nullable()->constrained()->nullOnDelete());

        // Which piece a line charges for, so a piece is never drafted on two invoices.
        Schema::table('invoice_lines', fn (Blueprint $table) => $table->foreignId('article_id')->nullable()->index()->constrained()->nullOnDelete());

        Schema::create('cost_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->date('month');
            $table->string('category', 20);
            $table->string('description', 200);
            $table->decimal('amount_aud', 12, 2);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['workspace_id', 'month']);
        });
        DB::statement("alter table cost_entries add constraint cost_entries_values_check check (category in ('tools', 'team', 'other') and amount_aud > 0 and extract(day from month) = 1)");

        foreach (['policies', 'policy_versions'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->string('storage_disk', 40)->nullable();
                $table->string('storage_path', 500)->nullable();
                $table->string('original_name', 255)->nullable();
                $table->string('mime_type', 160)->nullable();
            });
        }

        Schema::table('update_sources', function (Blueprint $table): void {
            $table->timestamp('checked_at')->nullable();
            $table->string('last_error', 300)->nullable();
        });
        Schema::table('news_items', fn (Blueprint $table) => $table->string('summary_by', 10)->nullable());

        Schema::table('lead_proposals', fn (Blueprint $table) => $table->jsonb('website_review')->nullable());

        Schema::table('users', fn (Blueprint $table) => $table->jsonb('notification_copies')->nullable());
    }

    public function down(): void
    {
        throw new RuntimeException('These columns hold records people entered. Roll forward instead.');
    }
};
