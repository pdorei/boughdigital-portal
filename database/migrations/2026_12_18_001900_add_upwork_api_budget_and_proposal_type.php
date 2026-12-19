<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Step 5 of the Upwork API plan. Additive only:
 *
 * - upwork_api_usage: one row per business day counting every Upwork HTTP
 *   call (searches, job details, token exchanges and refreshes, account
 *   lookup, connection test, schema check, identity lookup, submissions).
 *   UpworkApiBudget increments it under a row lock before each call.
 * - upwork_proposals.proposal_type: the job type Upwork reported for the job
 *   (contractTerms.contractType), null when job details were not fetched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('upwork_api_usage', function (Blueprint $table) {
            $table->id();
            $table->date('day')->unique();
            $table->unsignedInteger('calls')->default(0);
            $table->unsignedInteger('discovery_calls')->default(0);
            $table->jsonb('by_kind')->nullable();
            $table->timestamps();
        });

        Schema::table('upwork_proposals', function (Blueprint $table) {
            $table->string('proposal_type', 20)->nullable()->after('bid_type');
        });
    }

    public function down(): void
    {
        Schema::table('upwork_proposals', function (Blueprint $table) {
            $table->dropColumn('proposal_type');
        });

        Schema::dropIfExists('upwork_api_usage');
    }
};
