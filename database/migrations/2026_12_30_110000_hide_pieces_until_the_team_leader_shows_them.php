<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** A piece stays hidden from the client until their Team Leader shows it. What clients see today stays visible. */
return new class extends Migration
{
    public function up(): void
    {
        // The first default marks every existing piece as visible; new ones start hidden.
        DB::statement('alter table articles add column visible_to_client boolean not null default true');
        DB::statement('alter table articles alter column visible_to_client set default false');
    }

    public function down(): void
    {
        throw new RuntimeException('This records what a client may see. Roll forward instead.');
    }
};
