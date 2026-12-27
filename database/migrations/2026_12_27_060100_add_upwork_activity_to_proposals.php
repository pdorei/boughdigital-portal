<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What Upwork reported about a sent proposal. Ids, states and times only: message text is never stored. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('upwork_proposals', function (Blueprint $table): void {
            $table->string('upwork_state', 40)->nullable();
            $table->string('upwork_room_id', 120)->nullable();
            $table->string('upwork_contract_id', 120)->nullable();
            $table->string('upwork_contract_state', 40)->nullable();
            $table->timestampTz('client_replied_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('upwork_proposals', fn (Blueprint $table) => $table->dropColumn(['upwork_state', 'upwork_room_id', 'upwork_contract_id', 'upwork_contract_state', 'client_replied_at']));
    }
};
