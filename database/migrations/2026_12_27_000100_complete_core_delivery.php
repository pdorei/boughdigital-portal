<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Brief history, work Claude does in the background, scores with their exact prompt, and tracking from publication. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brief_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('article_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('prompt_version_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('version');
            $table->string('source', 10)->default('person');
            $table->jsonb('brief');
            $table->timestamps();
            $table->unique(['article_id', 'version']);
        });

        Schema::create('content_generations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('article_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('prompt_version_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 10);
            $table->string('status', 10)->default('queued');
            $table->boolean('replace')->default(false);
            $table->unsignedInteger('base_revision')->nullable();
            $table->jsonb('input')->nullable();
            $table->jsonb('result')->nullable();
            $table->string('message', 500)->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['client_id', 'kind', 'id']);
        });
        DB::statement("alter table content_generations add constraint content_generations_kind_check check (kind in ('brief', 'draft', 'plan'))");
        DB::statement("alter table content_generations add constraint content_generations_status_check check (status in ('queued', 'running', 'done', 'failed'))");
        // The same thing is never written twice at once.
        DB::statement("create unique index content_generations_open_article on content_generations (article_id, kind) where status in ('queued', 'running') and article_id is not null");
        DB::statement("create unique index content_generations_open_plan on content_generations (client_id, kind) where status in ('queued', 'running') and article_id is null");

        Schema::table('article_scores', function (Blueprint $table): void {
            $table->foreignId('prompt_version_id')->nullable()->constrained()->nullOnDelete();
            $table->jsonb('details')->nullable();
        });
        Schema::table('articles', function (Blueprint $table): void {
            $table->string('delivery_method', 30)->nullable();
            $table->timestamp('tracking_started_at')->nullable();
        });
        Schema::table('content_calendar_entries', function (Blueprint $table): void {
            $table->text('angle')->nullable();
            $table->string('topic', 120)->nullable();
        });
        // Only the portal's own starting text may be replaced by a newer one. A version somebody saved never is.
        Schema::table('prompt_versions', function (Blueprint $table): void {
            $table->boolean('is_default')->default(false);
        });
        DB::statement("update prompt_versions set is_default = true where created_by is null and not exists (select 1 from activity_log a where a.action = 'prompt.updated' and a.details->>'name' = (select name from prompts p where p.id = prompt_versions.prompt_id) and (a.details->>'version')::int = prompt_versions.version)");
    }

    public function down(): void
    {
        Schema::table('prompt_versions', fn (Blueprint $table) => $table->dropColumn('is_default'));
        Schema::table('content_calendar_entries', fn (Blueprint $table) => $table->dropColumn(['angle', 'topic']));
        Schema::table('articles', fn (Blueprint $table) => $table->dropColumn(['delivery_method', 'tracking_started_at']));
        Schema::table('article_scores', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('prompt_version_id');
            $table->dropColumn('details');
        });
        Schema::dropIfExists('content_generations');
        Schema::dropIfExists('brief_versions');
    }
};
