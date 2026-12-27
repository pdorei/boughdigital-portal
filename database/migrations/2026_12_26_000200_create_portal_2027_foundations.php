<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Accounts, client commercials, AI prompts and runs, notifications. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 40)->nullable();
            $table->string('google_id')->nullable()->unique();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->unsignedBigInteger('two_factor_last_step')->nullable();
        });

        Schema::create('magic_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->string('requested_ip', 45)->nullable();
            $table->timestamps();
        });

        Schema::create('sales_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['workspace_id', 'name']);
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->string('country', 80)->nullable();
            $table->string('industry', 120)->nullable();
            $table->foreignId('sales_type_id')->nullable()->constrained()->nullOnDelete();
            $table->date('start_date')->nullable();
            $table->date('ended_at')->nullable();
            $table->foreignId('team_leader_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('lead_writer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('delivery_method', 40)->nullable();
            $table->unsignedInteger('monthly_word_allowance')->nullable();
            $table->boolean('show_writer_names')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        });

        // Kept apart from clients so that no client query can return a price or margin by accident.
        Schema::create('client_commercials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('billing_model', 30);
            $table->string('currency', 3);
            $table->decimal('retainer_fee', 12, 2)->nullable();
            $table->decimal('piece_price', 12, 2)->nullable();
            $table->decimal('word_price', 12, 4)->nullable();
            $table->decimal('margin_percent', 5, 2)->default(35);
            $table->decimal('enquiry_value', 12, 2)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('client_access_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('service', 120);
            $table->string('status', 20);
            $table->text('login')->nullable();
            $table->text('secret')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['client_id', 'service']);
        });

        Schema::create('document_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('method', 200)->nullable();
            $table->boolean('is_required')->default(true);
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['workspace_id', 'name']);
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->foreignId('document_type_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('visible_to_client')->default(false);
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->string('task_type', 60)->nullable();
            $table->boolean('visible_to_client')->default(false);
        });

        // Prompts are platform-wide: a Super Admin writes and verifies them.
        Schema::create('prompts', function (Blueprint $table) {
            $table->id();
            $table->string('key', 80)->unique();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('prompt_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('prompt_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('model', 80)->nullable();
            $table->text('system');
            $table->text('template');
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['prompt_id', 'version']);
        });

        Schema::create('ai_runs', function (Blueprint $table) {
            $table->id();
            // Null for platform work such as Upwork, which belongs to no workspace.
            $table->foreignId('workspace_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('prompt_version_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('purpose', 80);
            $table->string('job', 120)->nullable();
            $table->string('model', 80)->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('cost_usd', 12, 6)->default(0);
            $table->string('status', 20);
            $table->string('error', 300)->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'client_id', 'created_at']);
        });

        Schema::create('user_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('event', 60);
            $table->string('text', 500);
            $table->string('path', 300)->nullable();
            // One notification per user and event occurrence, however often a job retries.
            $table->string('dedupe_key', 191);
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'dedupe_key']);
            $table->index(['user_id', 'workspace_id', 'read_at']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('This migration holds business data. Roll forward instead.');
    }
};
