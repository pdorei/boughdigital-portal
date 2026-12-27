<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Delivery workflow, editor history, writers, training, policies and updates. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            // Null: an article managed with the simple status only. Set once it enters delivery.
            $table->string('stage', 30)->nullable()->index();
            $table->string('content_type', 40)->nullable();
            $table->unsignedInteger('word_target')->nullable();
            $table->date('due_date')->nullable();
            $table->jsonb('brief')->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->decimal('writer_rate', 10, 4)->nullable();
            $table->string('writer_rate_type', 20)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('client_approved_at')->nullable();
            $table->foreignId('client_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('delivered_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('article_transitions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('article_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('from_stage', 30)->nullable();
            $table->string('to_stage', 30);
            $table->text('note')->nullable();
            $table->timestamps();
        });

        Schema::create('article_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('article_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('revision');
            $table->string('reason', 30);
            $table->string('title', 255);
            $table->text('body')->nullable();
            $table->unsignedInteger('word_count')->default(0);
            $table->timestamps();
            $table->unique(['article_id', 'revision']);
        });

        Schema::create('article_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('article_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->string('anchor', 500)->nullable();
            // Client comments come from the portal; internal ones are never sent there.
            $table->boolean('from_client')->default(false);
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('article_scores', function (Blueprint $table) {
            $table->string('tier', 10)->nullable();
            $table->unsignedInteger('article_revision')->nullable();
        });

        Schema::create('writer_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('team_leader_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('word_rate', 10, 4)->nullable();
            $table->unsignedSmallInteger('hours_per_week')->nullable();
            $table->string('location', 120)->nullable();
            $table->string('slack', 80)->nullable();
            $table->string('favourite_drink', 120)->nullable();
            // "group|item" => 1..10
            $table->jsonb('preferences')->nullable();
            $table->jsonb('onboarding')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['workspace_id', 'user_id']);
        });

        Schema::create('training_modules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('format', 30);
            $table->text('body')->nullable();
            $table->string('video_url', 500)->nullable();
            $table->jsonb('slides')->nullable();
            $table->jsonb('quiz')->nullable();
            $table->boolean('is_published')->default(false);
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('training_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('training_module_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('progress')->default(0);
            $table->unsignedSmallInteger('best_score')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['training_module_id', 'user_id']);
        });

        Schema::create('policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('type', 40);
            $table->jsonb('audience');
            $table->unsignedInteger('version')->default(1);
            $table->text('body');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('policy_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('policy_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->text('body');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['policy_id', 'version']);
        });

        Schema::create('policy_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('policy_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->timestamps();
            $table->unique(['policy_id', 'user_id', 'version']);
        });

        Schema::create('update_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('url', 500);
            $table->string('type', 20);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['workspace_id', 'url']);
        });

        Schema::create('news_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('update_source_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 300);
            $table->string('url', 500);
            $table->text('summary')->nullable();
            $table->jsonb('tags')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['workspace_id', 'url']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('This migration holds business data. Roll forward instead.');
    }
};
