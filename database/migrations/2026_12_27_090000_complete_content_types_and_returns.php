<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Rules per content type, what one piece cost and what its page measured, and posts for social media. */
    public function up(): void
    {
        Schema::table('content_types', function (Blueprint $table): void {
            $table->text('description')->nullable();
            $table->jsonb('rules')->nullable();
        });
        // Empty for pieces from before: they keep working as they did.
        Schema::table('articles', function (Blueprint $table): void {
            $table->jsonb('type_rules')->nullable();
            $table->jsonb('review_checks')->nullable();
        });
        Schema::table('ai_runs', function (Blueprint $table): void {
            $table->foreignId('article_id')->nullable()->index()->constrained()->nullOnDelete();
        });
        Schema::table('cost_entries', function (Blueprint $table): void {
            $table->foreignId('client_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->foreignId('article_id')->nullable()->index()->constrained()->nullOnDelete();
        });
        // Views of the page, and enquiries sent from the page itself. Null until Analytics gave them.
        Schema::table('page_metrics', function (Blueprint $table): void {
            $table->unsignedInteger('views')->nullable();
            $table->unsignedInteger('page_conversions')->nullable();
        });
        $this->kinds("'brief', 'draft', 'plan', 'posts', 'strategy'");
    }

    public function down(): void
    {
        DB::table('content_generations')->where('kind', 'posts')->delete();
        $this->kinds("'brief', 'draft', 'plan'");
        Schema::table('page_metrics', fn (Blueprint $table) => $table->dropColumn(['views', 'page_conversions']));
        Schema::table('cost_entries', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('article_id');
            $table->dropConstrainedForeignId('client_id');
        });
        Schema::table('ai_runs', fn (Blueprint $table) => $table->dropConstrainedForeignId('article_id'));
        Schema::table('articles', fn (Blueprint $table) => $table->dropColumn(['type_rules', 'review_checks']));
        Schema::table('content_types', fn (Blueprint $table) => $table->dropColumn(['description', 'rules']));
    }

    private function kinds(string $list): void
    {
        DB::statement('alter table content_generations drop constraint content_generations_kind_check');
        DB::statement("alter table content_generations add constraint content_generations_kind_check check (kind in ($list))");
    }
};
