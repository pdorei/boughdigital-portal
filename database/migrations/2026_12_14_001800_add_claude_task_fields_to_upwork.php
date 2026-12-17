<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Upwork work moves to Claude scheduled tasks. Additive only: runs record the
 * Claude session they fired and the tool calls they received; proposals record
 * a hashed single-use submit token and what the apply task reported.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('upwork_runs', function (Blueprint $table) {
            $table->timestamp('fired_at')->nullable()->after('started_at');
            $table->string('claude_session_id')->nullable()->after('fired_at');
            $table->string('claude_session_url', 2048)->nullable()->after('claude_session_id');
            $table->text('summary')->nullable()->after('jobs_new');
            $table->jsonb('call_log')->nullable()->after('errors');
        });

        Schema::table('upwork_proposals', function (Blueprint $table) {
            // SHA-256 of the token; the token itself is only sent to the apply task.
            $table->string('submit_token_hash', 64)->nullable()->after('rejection_reason');
            $table->timestamp('submit_token_expires_at')->nullable()->after('submit_token_hash');
            $table->timestamp('submit_token_used_at')->nullable()->after('submit_token_expires_at');
            $table->timestamp('submission_started_at')->nullable()->after('submit_token_used_at');
            $table->string('claude_session_id')->nullable()->after('submission_started_at');
            $table->string('claude_session_url', 2048)->nullable()->after('claude_session_id');
            $table->string('upwork_proposal_id')->nullable()->after('claude_session_url');
            $table->decimal('preview_bid', 12, 2)->nullable()->after('upwork_proposal_id');
            $table->unsignedInteger('preview_connects')->nullable()->after('preview_bid');
            $table->text('submission_error')->nullable()->after('preview_connects');
            $table->timestamp('submission_checked_at')->nullable()->after('submission_error');
            $table->foreignId('submission_checked_by')->nullable()->after('submission_checked_at')->constrained('users')->nullOnDelete();
            $table->jsonb('call_log')->nullable()->after('submission_checked_by');
        });
    }

    public function down(): void
    {
        Schema::table('upwork_proposals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('submission_checked_by');
            $table->dropColumn([
                'submit_token_hash', 'submit_token_expires_at', 'submit_token_used_at', 'submission_started_at',
                'claude_session_id', 'claude_session_url', 'upwork_proposal_id', 'preview_bid', 'preview_connects',
                'submission_error', 'submission_checked_at', 'call_log',
            ]);
        });

        Schema::table('upwork_runs', function (Blueprint $table) {
            $table->dropColumn(['fired_at', 'claude_session_id', 'claude_session_url', 'summary', 'call_log']);
        });
    }
};
