<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Notes on access details, prices per content type, own instructions per document type and files sent by WhatsApp. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_access_details', fn (Blueprint $table) => $table->text('notes')->nullable());
        // Content type => {"piece_price": ..., "word_price": ...}. Without an entry the general price counts.
        Schema::table('client_commercials', fn (Blueprint $table) => $table->jsonb('type_prices')->nullable());
        Schema::table('document_types', fn (Blueprint $table) => $table->text('instructions')->nullable());
        // The file at WhatsApp and whether it is stored here yet. The stored file itself is in message_files.
        Schema::table('inbox_messages', fn (Blueprint $table) => $table->jsonb('media')->nullable());
    }

    public function down(): void
    {
        Schema::table('inbox_messages', fn (Blueprint $table) => $table->dropColumn('media'));
        Schema::table('document_types', fn (Blueprint $table) => $table->dropColumn('instructions'));
        Schema::table('client_commercials', fn (Blueprint $table) => $table->dropColumn('type_prices'));
        Schema::table('client_access_details', fn (Blueprint $table) => $table->dropColumn('notes'));
    }
};
