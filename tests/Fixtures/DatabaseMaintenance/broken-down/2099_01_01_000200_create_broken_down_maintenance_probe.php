<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Test-only migration whose down() changes the schema and then fails, to prove
 * a single rollback runs in a transaction and changes nothing on failure.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_broken_probes', function (Blueprint $table) {
            $table->id();
            $table->string('note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('maintenance_broken_probes', function (Blueprint $table) {
            $table->dropColumn('note');
        });

        Schema::drop('maintenance_table_that_does_not_exist');
    }
};
