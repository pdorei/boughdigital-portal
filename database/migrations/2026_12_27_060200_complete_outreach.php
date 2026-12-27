<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Reusable email texts, remembered import columns, the priority of a lead, addresses that need replacing and clients we may name. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('subject', 200);
            $table->text('body');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['workspace_id', 'name']);
        });
        Schema::create('lead_import_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            // Our field => the heading in the file, so the order of the columns does not matter.
            $table->jsonb('columns');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['workspace_id', 'name']);
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->unsignedSmallInteger('priority_score')->nullable();
            // hard: the address does not exist. soft: it came back once and may work later.
            $table->string('email_problem', 10)->nullable();
            $table->timestamp('email_problem_at')->nullable();
            $table->index(['workspace_id', 'priority_score']);
        });
        Schema::table('email_suppressions', fn (Blueprint $table) => $table->string('note', 300)->nullable());
        // Off for everyone: a client is only named in sales emails after an Admin says so.
        Schema::table('clients', fn (Blueprint $table) => $table->boolean('may_be_named')->default(false));
    }

    public function down(): void
    {
        Schema::table('clients', fn (Blueprint $table) => $table->dropColumn('may_be_named'));
        Schema::table('email_suppressions', fn (Blueprint $table) => $table->dropColumn('note'));
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['workspace_id', 'priority_score']);
            $table->dropColumn(['priority_score', 'email_problem', 'email_problem_at']);
        });
        Schema::dropIfExists('lead_import_profiles');
        Schema::dropIfExists('email_templates');
    }
};
