<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Frozen at cutover. Future capabilities need a reviewed migration.
    private const BASELINE = [
        'client' => ['workspace.directory.view'],
        'admin,team_leader,writer,va' => ['workspace.clients.view', 'workspace.settings.view', 'operations.client_activity.view', 'operations.tasks.view', 'operations.tasks.change_status', 'operations.documents.view', 'operations.documents.download', 'operations.competitors.view', 'operations.ai_config.view', 'operations.integrations.view', 'delivery.pillars.view', 'delivery.calendar.view', 'delivery.articles.view', 'delivery.articles.edit', 'delivery.articles.submit', 'delivery.scores.view'],
        'admin' => ['workspace.clients.create', 'workspace.clients.update', 'workspace.clients.delete', 'workspace.settings.update', 'workspace.activity.view', 'operations.tasks.delete', 'operations.documents.delete', 'operations.competitors.delete', 'operations.ai_config.delete', 'operations.integrations.create', 'operations.integrations.update', 'operations.integrations.delete', 'operations.integrations.disconnect', 'delivery.pillars.delete', 'delivery.calendar.delete', 'delivery.articles.delete'],
        'admin,team_leader' => ['operations.tasks.create', 'operations.tasks.update', 'operations.documents.upload', 'operations.documents.link', 'operations.documents.update', 'operations.competitors.create', 'operations.competitors.update', 'operations.ai_config.update', 'delivery.pillars.create', 'delivery.pillars.update', 'delivery.calendar.create', 'delivery.calendar.update', 'delivery.articles.create', 'delivery.articles.assign', 'delivery.articles.approve', 'delivery.articles.publish', 'delivery.articles.review', 'delivery.scores.record'],
    ];

    public function up(): void
    {
        if (Schema::hasTable('role_permissions')) {
            return;
        }
        Schema::create('role_permissions', function (Blueprint $table) {
            $table->enum('role', ['admin', 'sales', 'team_leader', 'writer', 'va', 'client']);
            $table->enum('permission', array_merge(...array_values(self::BASELINE)));
            $table->timestamps();
            $table->primary(['role', 'permission']);
        });
        $now = now();
        $rows = [];
        foreach (self::BASELINE as $roles => $keys) {
            foreach (explode(',', $roles) as $role) {
                foreach ($keys as $permission) {
                    $rows[] = compact('role', 'permission') + ['created_at' => $now, 'updated_at' => $now];
                }
            }
        }
        DB::table('role_permissions')->insert($rows);
    }

    public function down(): void
    {
        throw new RuntimeException('Keep configured grants intact. Restore a compatible release or roll forward.');
    }
};
