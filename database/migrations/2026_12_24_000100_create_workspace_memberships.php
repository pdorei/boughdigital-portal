<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ROLES = ['admin', 'team_leader', 'employee', 'writer', 'va'];

    public function up(): void
    {
        Schema::create('workspace_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->enum('role', self::ROLES);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['user_id', 'workspace_id']);
            $table->index(['workspace_id', 'role', 'is_active']);
        });
        Schema::table('users', fn (Blueprint $table) => $table->foreignId('last_workspace_id')->nullable()->constrained('workspaces')->nullOnDelete());
        Schema::table('personal_access_tokens', fn (Blueprint $table) => $table->foreignId('workspace_id')->nullable()->constrained()->cascadeOnDelete());
        $this->backfill();
    }

    public function backfill(): void
    {
        // Keep the legacy authorization boundary stable during the transactional cutover.
        DB::statement('LOCK TABLE users, user_client_access, personal_access_tokens IN SHARE ROW EXCLUSIVE MODE');
        $invalid = DB::table('users')->whereNotIn('role', [...self::ROLES, 'super_admin'])
            ->orWhere(fn ($q) => $q->where('role', 'super_admin')->whereNotNull('workspace_id'))->pluck('id');
        $access = DB::table('user_client_access as a')->join('users as u', 'a.user_id', 'u.id')->join('clients as c', 'a.client_id', 'c.id')
            ->whereNull('u.workspace_id')->orWhereColumn('a.workspace_id', '<>', 'u.workspace_id')->orWhereColumn('a.workspace_id', '<>', 'c.workspace_id')->pluck('a.id');
        if ($invalid->isNotEmpty() || $access->isNotEmpty()) {
            throw new RuntimeException("Review inconsistent users [$invalid] and client access rows [$access] before migrating.");
        }
        $eligible = DB::table('users')->whereNotNull('workspace_id');
        DB::table('workspace_user')->insertUsing(['user_id', 'workspace_id', 'role', 'created_at', 'updated_at'],
            (clone $eligible)->select('id', 'workspace_id', 'role', 'created_at', 'updated_at'));
        if ((clone $eligible)->whereNotExists(fn ($q) => $q->from('workspace_user')->whereColumn('users.id', 'user_id')->whereColumn('users.workspace_id', 'workspace_user.workspace_id')->whereColumn('users.role', 'workspace_user.role'))->exists()) {
            throw new RuntimeException('Workspace assignment verification failed.');
        }
        DB::table('personal_access_tokens')->where('tokenable_type', User::class)
            ->update(['workspace_id' => DB::table('users')->select('workspace_id')->whereColumn('users.id', 'tokenable_id')]);
    }

    public function down(): void
    {
        throw new RuntimeException('Memberships cannot be represented by the legacy schema. Use a forward repair.');
    }
};
