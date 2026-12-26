<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // PostgreSQL implements the schema builder's enum as a named CHECK.
        // Replace it atomically, retaining every legacy value and assignment.
        DB::statement(<<<'SQL'
            ALTER TABLE workspace_user
                DROP CONSTRAINT workspace_user_role_check,
                ADD CONSTRAINT workspace_user_role_check
                CHECK (role IN ('admin', 'sales', 'team_leader', 'writer', 'va', 'client', 'employee'))
            SQL);
    }

    public function down(): void
    {
        // PostgreSQL rejects this statement if a new role is in use.
        DB::statement(<<<'SQL'
            ALTER TABLE workspace_user
                DROP CONSTRAINT workspace_user_role_check,
                ADD CONSTRAINT workspace_user_role_check
                CHECK (role IN ('admin', 'team_leader', 'employee', 'writer', 'va'))
            SQL);
    }
};
