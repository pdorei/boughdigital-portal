<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When an outside account last answered, failed or was tested, and a line a month for each client and competitor domain. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_integrations', function (Blueprint $table): void {
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_error_at')->nullable();
            $table->timestamp('last_tested_at')->nullable();
        });
        Schema::table('client_integrations', function (Blueprint $table): void {
            $table->timestamp('last_tested_at')->nullable();
        });
        Schema::create('domain_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('domain', 253);
            $table->boolean('is_client')->default(false);
            // The first day of the month, and the country the figures are for.
            $table->date('month');
            $table->string('database', 10);
            $table->unsignedBigInteger('traffic')->nullable();
            $table->unsignedBigInteger('keywords')->nullable();
            $table->unsignedSmallInteger('authority')->nullable();
            $table->unsignedBigInteger('backlinks')->nullable();
            $table->unsignedBigInteger('referring_domains')->nullable();
            // Part of the estimated visits that comes from searches with the brand name. Only read for the client.
            $table->decimal('branded_share', 5, 2)->nullable();
            $table->timestamps();
            $table->unique(['client_id', 'domain', 'month']);
            $table->index(['workspace_id', 'month', 'domain']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('This table holds history that cannot be read again. Roll forward instead.');
    }
};
