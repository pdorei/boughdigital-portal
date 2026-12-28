<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Where the email address of a lead came from, when it was added and by whom. Only adds. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            // A value of App\Enums\EmailSource. Empty while there is no address.
            $table->string('email_source', 20)->nullable();
            $table->string('email_source_note', 200)->nullable();
            $table->timestamp('email_source_at')->nullable();
            $table->foreignId('email_source_by')->nullable()->constrained('users')->nullOnDelete();
        });

        // Nobody wrote it down for these. No email leaves until a person confirms the address.
        DB::statement("update leads set email_source = 'unknown' where email is not null and btrim(email) <> ''");
    }

    public function down(): void
    {
        throw new RuntimeException('This migration holds the origin of addresses. Roll forward instead.');
    }
};
