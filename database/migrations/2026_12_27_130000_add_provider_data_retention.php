<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Records when data of Semrush and Upwork was received, and every time expired data was counted or removed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tracked_keywords', function (Blueprint $table) {
            // Which figures came from Semrush and on what day each was received; semrush_at is the oldest of them.
            $table->jsonb('semrush_fields')->nullable();
            $table->timestamp('semrush_at')->nullable()->index();
            $table->boolean('from_semrush')->default(false);
        });
        Schema::table('leads', function (Blueprint $table) {
            // The names of the figures that came from Semrush.
            $table->jsonb('semrush_fields')->nullable();
            $table->timestamp('semrush_at')->nullable()->index();
        });
        Schema::table('upwork_proposals', fn (Blueprint $table) => $table->timestamp('upwork_read_at')->nullable());
        Schema::create('retention_runs', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20);
            $table->string('mode', 10);
            $table->unsignedInteger('hours');
            $table->jsonb('counts')->nullable();
            $table->unsignedInteger('total')->default(0);
            $table->string('error', 300)->nullable();
            // Null when the schedule did it.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['provider', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retention_runs');
        Schema::table('upwork_proposals', fn (Blueprint $table) => $table->dropColumn('upwork_read_at'));
        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn(['semrush_fields', 'semrush_at']));
        Schema::table('tracked_keywords', fn (Blueprint $table) => $table->dropColumn(['semrush_fields', 'semrush_at', 'from_semrush']));
    }
};
