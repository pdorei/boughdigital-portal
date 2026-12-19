<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Test-only migration that creates a table and then fails, to prove PostgreSQL
 * undoes the partial schema change and no migrations row is written.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_failing_probes', function (Blueprint $table) {
            $table->id();
        });

        throw new RuntimeException('Deliberate failure in the failing maintenance probe.');
    }

    public function down(): void
    {
        Schema::dropIfExists('maintenance_failing_probes');
    }
};
