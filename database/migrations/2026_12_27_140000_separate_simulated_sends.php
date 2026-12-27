<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Keeps emails of test mode apart from real ones. Existing rows are not changed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outreach_sends', function (Blueprint $table) {
            // Written or checked while real sending was on. Only these may really leave, so an unknown origin is held.
            $table->boolean('live')->default(false);
            // When test mode recorded it. sent_at is for real emails only.
            $table->timestamp('simulated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('outreach_sends', fn (Blueprint $table) => $table->dropColumn(['live', 'simulated_at']));
    }
};
