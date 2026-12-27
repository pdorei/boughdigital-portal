<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What may be shown to a client, and which Team Leader released it. What clients see today stays visible. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_releases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            // A document or task. A survey is only created once it is released.
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('label', 300);
            $table->string('status', 20)->default('waiting');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('note', 1000)->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'status']);
        });
        DB::statement("alter table client_releases add constraint client_releases_check check (type in ('survey', 'document', 'task') and status in ('waiting', 'released', 'declined', 'withdrawn') and (status <> 'released' or decided_at is not null))");
        DB::statement("create unique index client_releases_waiting_unique on client_releases (client_id, type, coalesce(subject_id, 0)) where status = 'waiting'");
    }

    public function down(): void
    {
        throw new RuntimeException('These records show who released what to a client. Roll forward instead.');
    }
};
