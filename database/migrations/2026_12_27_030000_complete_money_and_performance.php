<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Invoice details, invoices and bills read from Xero, the keyword database and keywords chosen by clients. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tracked_keywords', function (Blueprint $table): void {
            // False: known from Semrush, but nobody chose to follow it. Everything entered so far was chosen.
            $table->boolean('is_tracked')->default(true);
            $table->decimal('traffic_share', 6, 2)->nullable();
        });
        Schema::table('invoices', function (Blueprint $table): void {
            $table->string('bill_to', 500)->nullable();
            // The sender's details as they were when the invoice was issued.
            $table->jsonb('issuer')->nullable();
        });
        Schema::create('invoice_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('business_name', 200)->nullable();
            $table->string('business_number', 60)->nullable();
            $table->string('address', 300)->nullable();
            $table->string('bank_details', 600)->nullable();
            $table->string('payment_note', 600)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('xero_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('xero_id', 100);
            $table->string('kind', 10);
            $table->string('number', 100)->nullable();
            $table->string('contact', 300)->nullable();
            $table->date('date');
            $table->string('currency', 3);
            $table->decimal('subtotal', 14, 2);
            $table->decimal('amount_aud', 14, 2);
            // True: the portal counts this itself, as its own invoice or as writer pay.
            $table->boolean('in_portal')->default(false);
            $table->timestamps();
            $table->unique(['workspace_id', 'xero_id']);
            $table->index(['workspace_id', 'kind', 'date']);
        });
        DB::statement("alter table xero_records add constraint xero_records_kind_check check (kind in ('income', 'cost'))");
        Schema::create('client_syncs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('source', 20);
            $table->timestamp('synced_at')->nullable();
            $table->string('error', 300)->nullable();
            $table->timestamps();
            $table->unique(['client_id', 'source']);
        });

        $existing = DB::selectOne("select pg_get_constraintdef(oid) as definition from pg_constraint where conname = 'role_permissions_permission_check' and connamespace = current_schema()::regnamespace");
        preg_match_all("/'([a-z_.]+)'/", (string) $existing?->definition, $match);
        $list = implode(', ', array_map(fn (string $key) => DB::getPdo()->quote($key), array_unique([...$match[1], 'portal.keywords.update'])));
        DB::statement('alter table role_permissions drop constraint if exists role_permissions_permission_check');
        DB::statement("alter table role_permissions add constraint role_permissions_permission_check check (permission in ($list))");
        DB::table('role_permissions')->insertOrIgnore([['role' => 'client', 'permission' => 'portal.keywords.update', 'created_at' => now(), 'updated_at' => now()]]);
    }

    public function down(): void
    {
        throw new RuntimeException('These tables hold business records. Roll forward instead.');
    }
};
