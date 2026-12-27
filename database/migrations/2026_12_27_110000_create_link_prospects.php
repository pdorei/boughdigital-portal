<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Websites that may link to our clients, and the links that were obtained. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('link_prospects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('website', 253);
            $table->string('industry', 120)->nullable();
            // Entered by a person, from the tool they use. Null: not known.
            $table->unsignedSmallInteger('authority')->nullable();
            $table->string('location', 120)->nullable();
            $table->string('contact_name', 160)->nullable();
            $table->string('contact_email', 254)->nullable();
            $table->string('notes', 2000)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['workspace_id', 'website']);
            $table->index(['workspace_id', 'authority']);
        });
        DB::statement('alter table link_prospects add constraint link_prospects_authority_check check (authority between 0 and 100)');

        Schema::create('link_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('link_prospect_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('link_url', 2048);
            $table->string('target_url', 2048)->nullable();
            $table->string('link_type', 60);
            $table->date('obtained_on');
            $table->string('notes', 2000)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['link_prospect_id', 'obtained_on']);
        });
        // An address can be longer than an index entry may be.
        DB::statement('create unique index link_records_url_unique on link_records (client_id, md5(link_url))');
    }

    public function down(): void
    {
        throw new RuntimeException('These tables hold business records. Roll forward instead.');
    }
};
