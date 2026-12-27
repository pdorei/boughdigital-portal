<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Where records of the portal live in Google, Xero, WhatsApp and WordPress. Nothing existing is changed or removed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbox_messages', function (Blueprint $table): void {
            $table->string('thread_id', 191)->nullable();
            $table->string('mail_id', 500)->nullable();
            $table->string('subject', 300)->nullable();
        });
        Schema::table('outbox_messages', fn (Blueprint $table) => $table->string('channel', 20)->default('email'));
        Schema::table('leads', function (Blueprint $table): void {
            $table->string('thread_id', 191)->nullable();
            $table->string('place_id', 300)->nullable()->index();
        });
        Schema::table('clients', fn (Blueprint $table) => $table->string('google_folder_id', 191)->nullable());
        Schema::table('articles', function (Blueprint $table): void {
            $table->unsignedBigInteger('wordpress_id')->nullable();
            $table->string('wordpress_url', 2048)->nullable();
        });
        Schema::table('invoices', fn (Blueprint $table) => $table->string('xero_status', 30)->nullable());
        Schema::table('writer_invoices', function (Blueprint $table): void {
            $table->string('xero_id', 100)->nullable();
            $table->string('xero_status', 30)->nullable();
        });
        Schema::table('client_reviews', function (Blueprint $table): void {
            $table->string('external_id', 300)->nullable();
            $table->unique(['client_id', 'external_id']);
        });
        Schema::create('page_metrics', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('page', 700);
            $table->unsignedInteger('clicks')->nullable();
            $table->unsignedInteger('impressions')->nullable();
            $table->decimal('position', 6, 2)->nullable();
            $table->unsignedInteger('keywords')->nullable();
            $table->unsignedInteger('sessions')->nullable();
            $table->unsignedInteger('conversions')->nullable();
            $table->timestamps();
            $table->unique(['client_id', 'date', 'page']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('These columns connect records to outside services. Roll forward instead.');
    }
};
