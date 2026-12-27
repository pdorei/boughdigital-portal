<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Invoices, exchange rates, writer pay, performance figures, surveys and Ask Bough. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        // Rates are the same for every workspace, so this is platform reference data.
        Schema::create('fx_rates', function (Blueprint $table) {
            $table->id();
            $table->date('week_start');
            $table->string('currency', 3);
            $table->decimal('rate_to_aud', 12, 6);
            $table->string('source', 20);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['week_start', 'currency']);
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->restrictOnDelete();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->string('number', 40);
            $table->date('issue_date');
            $table->date('due_date');
            $table->string('currency', 3);
            $table->boolean('gst')->default(false);
            $table->decimal('subtotal', 12, 2);
            $table->decimal('gst_amount', 12, 2);
            $table->decimal('total', 12, 2);
            // Fixed when the invoice is issued. Later rates never change it.
            $table->decimal('rate_to_aud', 12, 6)->nullable();
            $table->date('rate_week')->nullable();
            $table->string('status', 20)->default('draft');
            $table->date('paid_at')->nullable();
            $table->string('xero_id', 100)->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['workspace_id', 'number']);
            $table->index(['workspace_id', 'status', 'due_date']);
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->string('description', 300);
            $table->decimal('quantity', 10, 2)->default(1);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('amount', 12, 2);
            $table->timestamps();
        });

        Schema::create('writer_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->date('month');
            $table->decimal('calculated_amount', 12, 2);
            $table->jsonb('breakdown');
            $table->decimal('uploaded_amount', 12, 2);
            $table->string('storage_disk', 40);
            $table->string('storage_path', 500);
            $table->string('original_name', 255);
            $table->string('status', 20);
            $table->timestamps();
            $table->unique(['workspace_id', 'user_id', 'month']);
        });

        Schema::create('writer_invoice_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('writer_invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 30);
            $table->text('note')->nullable();
            $table->timestamps();
        });

        Schema::create('client_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('source', 20);
            $table->string('metric', 40);
            $table->decimal('value', 16, 2);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['client_id', 'date', 'source', 'metric']);
        });

        Schema::create('tracked_keywords', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('keyword', 200);
            $table->unsignedInteger('volume')->nullable();
            $table->unsignedSmallInteger('difficulty')->nullable();
            $table->string('intent', 30)->nullable();
            $table->boolean('is_brand')->default(false);
            $table->string('url', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['client_id', 'keyword']);
        });

        Schema::create('keyword_positions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tracked_keyword_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedSmallInteger('position')->nullable();
            $table->string('source', 20);
            $table->timestamps();
            $table->unique(['tracked_keyword_id', 'date']);
        });

        Schema::create('surveys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('nps')->nullable();
            $table->jsonb('answers')->nullable();
            $table->text('comment')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['client_id', 'completed_at']);
        });

        Schema::create('client_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('stars');
            $table->text('text')->nullable();
            $table->date('reviewed_on');
            $table->string('source', 20)->default('google');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('ask_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('question');
            $table->text('answer');
            $table->jsonb('sources')->nullable();
            $table->string('answered_by', 20);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('This migration holds business data. Roll forward instead.');
    }
};
