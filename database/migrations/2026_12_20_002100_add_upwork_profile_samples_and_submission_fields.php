<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Upwork proposal quality and safe sending. Additive only:
 *
 * - upwork_samples: the freelancer's work samples (Upwork > Profile). A
 *   sample has a link or a private file (platform/upwork/samples/), tags
 *   matched against a category's sample_tags, and a client-safe flag: only
 *   client-safe samples are offered to Claude or shown for attaching.
 * - upwork_jobs.contract_type: the job type Upwork confirmed in the job
 *   details (hourly or fixed). Null when details did not confirm it; job_type
 *   may still hold the type guessed from search.
 * - upwork_proposals.approved_content_hash: a hash of the bid, cover letter
 *   and answers when it was approved. Send to Upwork only uses that exact
 *   content; any edit returns the proposal to Pending.
 * - upwork_proposals.sample_ids: the samples offered to Claude for this draft.
 *
 * The new proposal status "submission_unknown" needs no schema change (the
 * status column is a string). submission_checked_at / submission_checked_by,
 * kept unused from the retired Claude-task flow, now record who checked
 * Upwork after an unknown outcome.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('upwork_samples', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('format', 40);
            $table->jsonb('tags')->nullable();
            $table->string('url', 2048)->nullable();
            $table->string('file_disk', 40)->nullable();
            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();
            $table->string('file_mime', 150)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->string('result', 300)->nullable();
            $table->boolean('client_safe')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('client_safe');
        });

        Schema::table('upwork_jobs', function (Blueprint $table) {
            $table->string('contract_type', 20)->nullable()->after('job_type');
        });

        Schema::table('upwork_proposals', function (Blueprint $table) {
            $table->string('approved_content_hash', 64)->nullable()->after('approved_at');
            $table->jsonb('sample_ids')->nullable()->after('screening_answers');
        });
    }

    public function down(): void
    {
        Schema::table('upwork_proposals', function (Blueprint $table) {
            $table->dropColumn(['approved_content_hash', 'sample_ids']);
        });

        Schema::table('upwork_jobs', function (Blueprint $table) {
            $table->dropColumn('contract_type');
        });

        Schema::dropIfExists('upwork_samples');
    }
};
