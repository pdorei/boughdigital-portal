<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Business details and background of a client, their own uploads, and the planning fields of a calendar entry. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->string('registration_number', 60)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('address', 300)->nullable();
            $table->string('mailing_address', 300)->nullable();
            // Internal notes by subject. Never shown to the client.
            $table->jsonb('background')->nullable();
            $table->boolean('allow_uploads')->default(false);
            // The document folders this client uses. Null: all of them.
            $table->jsonb('folders')->nullable();
        });
        Schema::table('client_access_details', fn (Blueprint $table) => $table->string('account_id', 120)->nullable());
        Schema::table('documents', fn (Blueprint $table) => $table->boolean('from_client')->default(false));

        Schema::table('content_calendar_entries', function (Blueprint $table): void {
            $table->string('persona', 200)->nullable();
            $table->string('funnel_stage', 20)->nullable();
            $table->string('business_goal', 300)->nullable();
            $table->unsignedInteger('search_volume')->nullable();
            $table->unsignedSmallInteger('keyword_difficulty')->nullable();
            $table->unsignedInteger('word_target')->nullable();
            $table->string('meta_title', 200)->nullable();
            $table->string('meta_description', 500)->nullable();
            $table->string('schema_markup', 200)->nullable();
            $table->string('faq', 200)->nullable();
            $table->text('internal_links')->nullable();
            $table->string('optimisation_url', 2048)->nullable();
        });
        DB::statement("alter table content_calendar_entries add constraint content_calendar_entries_planning_check check ((funnel_stage is null or funnel_stage in ('awareness', 'consideration', 'decision', 'retention')) and (keyword_difficulty is null or keyword_difficulty between 0 and 100))");

        $existing = DB::selectOne("select pg_get_constraintdef(oid) as definition from pg_constraint where conname = 'role_permissions_permission_check' and connamespace = current_schema()::regnamespace");
        preg_match_all("/'([a-z_.]+)'/", (string) $existing?->definition, $match);
        $list = implode(', ', array_map(fn (string $key) => DB::getPdo()->quote($key), array_unique([...$match[1], 'portal.documents.upload'])));
        DB::statement('alter table role_permissions drop constraint if exists role_permissions_permission_check');
        DB::statement("alter table role_permissions add constraint role_permissions_permission_check check (permission in ($list))");
        DB::table('role_permissions')->insertOrIgnore([['role' => 'client', 'permission' => 'portal.documents.upload', 'created_at' => now(), 'updated_at' => now()]]);
    }

    public function down(): void
    {
        throw new RuntimeException('These columns hold records people entered. Roll forward instead.');
    }
};
