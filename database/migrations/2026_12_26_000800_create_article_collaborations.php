<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The shared editing state of a piece, so people who lose their connection
     * can merge their typing later. The text itself stays in articles.
     */
    public function up(): void
    {
        Schema::create('article_collaborations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('article_id')->unique()->constrained()->cascadeOnDelete();
            $table->text('state');
            $table->unsignedInteger('revision');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('article_collaborations');
    }
};
