<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Approval of policies, narrated training, removable news sources and invitations. Published policies stay published. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('policies', fn (Blueprint $table) => $table->timestamp('published_at')->nullable());
        DB::table('policies')->update(['published_at' => DB::raw('coalesce(updated_at, created_at, now())')]);

        // A waiting version holds everything that changes when it is approved.
        Schema::table('policy_versions', function (Blueprint $table): void {
            $table->string('status', 20)->default('published');
            $table->string('title', 200)->nullable();
            $table->string('type', 40)->nullable();
            $table->jsonb('audience')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('note', 500)->nullable();
        });
        DB::statement("alter table policy_versions add constraint policy_versions_status_check check (status in ('waiting', 'published', 'declined'))");

        Schema::table('training_modules', function (Blueprint $table): void {
            $table->jsonb('narration')->nullable();
            $table->string('score_category', 20)->nullable();
        });

        Schema::table('update_sources', function (Blueprint $table): void {
            $table->timestamp('removed_at')->nullable();
            $table->jsonb('seen_urls')->nullable();
        });
        Schema::table('news_items', fn (Blueprint $table) => $table->timestamp('hidden_at')->nullable());

        Schema::table('users', fn (Blueprint $table) => $table->timestamp('invited_at')->nullable());
        Schema::create('invitation_tokens', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('These columns hold records people entered. Roll forward instead.');
    }
};
