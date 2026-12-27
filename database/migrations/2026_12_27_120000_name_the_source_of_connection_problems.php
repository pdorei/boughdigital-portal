<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which work reported the problem, so that other work with the same service does not clear it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_integrations', fn (Blueprint $table) => $table->string('last_error_from', 40)->nullable());
    }

    public function down(): void
    {
        Schema::table('platform_integrations', fn (Blueprint $table) => $table->dropColumn('last_error_from'));
    }
};
