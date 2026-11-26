<?php

use App\Services\Database\DatabaseMaintenanceService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Test-only migration (registered by tests, never in database/migrations).
 * Records which PostgreSQL session ran it and whether that session held the
 * maintenance advisory lock, so tests can prove they are the same session.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_probes', function (Blueprint $table) {
            $table->id();
            $table->string('note')->nullable();
        });

        DB::select("select set_config('maintenance.probe_pid', pg_backend_pid()::text, false)");
        DB::select(
            "select set_config('maintenance.probe_locked', (select exists(select 1 from pg_locks where pid = pg_backend_pid() and locktype = 'advisory' and classid = 0 and objid = ? and objsubid = 1 and granted))::text, false)",
            [DatabaseMaintenanceService::LOCK_KEY],
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('maintenance_probes');
    }
};
