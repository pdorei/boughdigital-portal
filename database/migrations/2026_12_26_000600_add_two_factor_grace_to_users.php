<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Admins who are here already get time to set up two-factor. Everyone who becomes an Admin later does not. */
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->timestamp('two_factor_grace_from')->nullable());

        DB::table('users')->whereNull('two_factor_confirmed_at')
            ->where(fn ($query) => $query->where('role', 'super_admin')
                ->orWhereExists(fn ($member) => $member->from('workspace_user')->whereColumn('workspace_user.user_id', 'users.id')->where('workspace_user.role', 'admin')))
            ->update(['two_factor_grace_from' => now()]);
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('two_factor_grace_from'));
    }
};
