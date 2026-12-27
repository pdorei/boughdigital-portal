<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A workspace's own content types and its changes to the standard ones. Standard types need no row. */
    public function up(): void
    {
        Schema::create('content_types', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('key', 40);
            $table->string('name', 80);
            $table->text('brief')->nullable();
            $table->text('steps')->nullable();
            $table->string('delivered_as', 200)->nullable();
            $table->text('quality_check')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['workspace_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_types');
    }
};
