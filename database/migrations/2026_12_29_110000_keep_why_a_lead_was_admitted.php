<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An Admin can admit a lead that a check stopped. This keeps which check, the reason, who and when. Only adds. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', fn (Blueprint $table) => $table->jsonb('check_override')->nullable());
    }

    public function down(): void
    {
        throw new RuntimeException('This migration holds decisions of Admins. Roll forward instead.');
    }
};
