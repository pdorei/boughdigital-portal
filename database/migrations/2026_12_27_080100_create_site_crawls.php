<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Uploaded website crawls, and content strategies written in the background. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_crawls', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            // Null: the client's own website.
            $table->foreignId('client_competitor_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('file_name', 200);
            $table->date('crawled_on');
            $table->string('status', 20)->default('queued');
            $table->string('message', 500)->nullable();
            // The upload, until it has been read.
            $table->string('storage_disk', 40)->nullable();
            $table->string('storage_path', 500)->nullable();
            $table->string('site', 255)->nullable();
            $table->unsignedInteger('pages')->default(0);
            $table->jsonb('totals')->nullable();
            $table->jsonb('issues')->nullable();
            $table->jsonb('tasks')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['client_id', 'client_competitor_id', 'crawled_on']);
        });
        DB::statement("alter table site_crawls add constraint site_crawls_status_check check (status in ('queued', 'running', 'done', 'failed'))");

        Schema::create('crawl_pages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_crawl_id')->constrained()->cascadeOnDelete();
            $table->string('url', 2048);
            $table->unsignedSmallInteger('status_code')->nullable();
            // A page that was found, is HTML and may be indexed. Text rules only look at these.
            $table->boolean('is_checked')->default(false);
            $table->string('title', 500)->nullable();
            $table->string('description', 1000)->nullable();
            $table->string('content_hash', 64)->nullable();
            $table->unsignedInteger('words')->nullable();
            $table->jsonb('issues')->default('[]');
            $table->index(['site_crawl_id', 'is_checked']);
        });
        // An address can be longer than an index entry may be.
        DB::statement('create unique index crawl_pages_url_unique on crawl_pages (site_crawl_id, md5(url))');
        DB::statement('create index crawl_pages_issues_index on crawl_pages using gin (issues)');

        DB::statement('alter table content_generations drop constraint content_generations_kind_check');
        DB::statement("alter table content_generations add constraint content_generations_kind_check check (kind in ('brief', 'draft', 'plan', 'strategy'))");
    }

    public function down(): void
    {
        throw new RuntimeException('These tables hold business records. Roll forward instead.');
    }
};
