<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The staff discussion on a task, who takes part in it, and the notices about it. Only adds tables, columns and
 * indexes: no existing row is changed. Status, assignee and date changes stay in activity_log.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Who gave the task to its assignee. Empty on older tasks, where the creator counts as the assigner.
        Schema::table('tasks', fn (Blueprint $table) => $table->foreignId('assigned_by')->nullable()->index()->constrained('users')->nullOnDelete());

        // The task a notice is about, so it disappears from the bell when someone loses access to that task.
        Schema::table('user_notifications', fn (Blueprint $table) => $table->foreignId('task_id')->nullable()->index()->constrained()->cascadeOnDelete());

        Schema::create('task_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // A task with a discussion cannot be deleted, also not past the portal's own check.
            $table->foreignId('task_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // Stays when the account is deleted.
            $table->string('author_name');
            $table->text('body')->nullable();
            // Made by the page for one message, so sending it twice saves it once.
            $table->uuid('client_key')->nullable();
            $table->string('source', 20)->default('portal');
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
            $table->unique(['task_id', 'user_id', 'client_key']);
            $table->index(['task_id', 'id']);
        });

        Schema::create('task_people', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            // Empty: not added, for example the assignee. The row then only keeps what they read and whether they muted it.
            $table->timestamp('added_at')->nullable();
            $table->timestamp('muted_at')->nullable();
            $table->unsignedBigInteger('last_read_id')->default(0);
            $table->timestamps();
            $table->unique(['task_id', 'user_id']);
            $table->index(['user_id', 'workspace_id']);
        });

        Schema::create('task_mentions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('task_message_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['task_message_id', 'user_id']);
            $table->index(['user_id', 'workspace_id']);
        });

        Schema::create('task_message_files', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('task_message_id')->index()->constrained()->cascadeOnDelete();
            $table->string('storage_disk', 40);
            $table->string('storage_path', 500);
            $table->string('original_name', 255);
            $table->string('mime_type', 160)->nullable();
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('These tables hold what people wrote. Roll forward instead.');
    }
};
