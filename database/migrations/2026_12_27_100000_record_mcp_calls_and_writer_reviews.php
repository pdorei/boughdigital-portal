<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What Claude asked for through MCP, the steps taken with a writer, and the writer of the month. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_calls', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Not a foreign key: the line stays when the token is revoked.
            $table->unsignedBigInteger('token_id')->nullable();
            $table->string('token_name', 100)->nullable();
            $table->string('tool', 100);
            $table->string('result', 10);
            // Only IDs of records. Text somebody typed is never kept here.
            $table->jsonb('records')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['workspace_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
        DB::statement("alter table mcp_calls add constraint mcp_calls_result_check check (result in ('ok', 'refused', 'failed'))");

        Schema::create('writer_steps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('article_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 30);
            $table->string('subject', 200)->nullable();
            $table->text('message')->nullable();
            // For Team Leaders and Admins only. The writer never sees it.
            $table->text('note')->nullable();
            $table->unsignedSmallInteger('score')->nullable();
            $table->unsignedSmallInteger('previous_score')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['workspace_id', 'user_id']);
        });
        DB::statement("alter table writer_steps add constraint writer_steps_kind_check check (kind in ('note', 'single_article', 'score_drop', 'no_improvement', 'no_work', 'letting_go'))");

        Schema::create('writer_awards', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('month');
            $table->jsonb('figures');
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['workspace_id', 'month']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('These tables hold business records. Roll forward instead.');
    }
};
