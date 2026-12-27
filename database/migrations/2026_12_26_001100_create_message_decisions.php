<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What a client's message suggests, and what a person decided about it. Nothing existing is changed or removed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbox_messages', function (Blueprint $table): void {
            // The first label is kept when a person corrects the category.
            $table->string('first_category', 30)->nullable();
            $table->unsignedSmallInteger('first_confidence')->nullable();
            $table->string('first_source', 20)->nullable();
            $table->string('suggested_action', 20)->nullable();
            $table->foreignId('suggested_article_id')->nullable()->constrained('articles')->nullOnDelete();
            $table->string('suggestion_reason', 700)->nullable();
            $table->string('suggestion_status', 20)->nullable();
            $table->index(['workspace_id', 'suggestion_status']);
        });
        DB::statement("alter table inbox_messages add constraint inbox_messages_suggestion_check check (suggested_action in ('approve', 'changes', 'clarify') and suggestion_status is not null or suggested_action is null)");
        DB::statement("alter table inbox_messages add constraint inbox_messages_suggestion_status_check check (suggestion_status in ('open', 'decided', 'dismissed'))");

        Schema::create('message_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('inbox_message_id')->constrained()->cascadeOnDelete();
            $table->foreignId('article_id')->nullable()->constrained()->nullOnDelete();
            $table->string('category', 30)->nullable();
            $table->unsignedSmallInteger('confidence')->nullable();
            $table->string('classified_by', 20)->nullable();
            $table->string('suggested_action', 20)->nullable();
            $table->foreignId('suggested_article_id')->nullable()->constrained('articles')->nullOnDelete();
            $table->string('action', 20);
            $table->string('outcome', 20);
            $table->string('from_stage', 30)->nullable();
            $table->string('to_stage', 30)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at');
            $table->timestamps();
            // One message decides about one piece once, however often the button is pressed.
            $table->unique(['inbox_message_id', 'article_id']);
        });
        DB::statement("alter table message_decisions add constraint message_decisions_action_check check (action in ('approve', 'changes', 'clarify', 'dismiss') and outcome in ('confirmed', 'modified', 'clarification', 'dismissed') and (action in ('approve', 'changes')) = (from_stage is not null and to_stage is not null))");
    }

    public function down(): void
    {
        throw new RuntimeException('These records show who decided what. Roll forward instead.');
    }
};
