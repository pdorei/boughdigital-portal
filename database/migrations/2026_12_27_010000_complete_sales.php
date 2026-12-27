<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Contact forms, follow-ups without a click (off by default) and one line in the thread per incoming message. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('contact_form_url', 500)->nullable();
            $table->timestamp('meeting_at')->nullable();
            // Someone can keep one lead out of the automatic follow-ups.
            $table->boolean('follow_ups')->default(true);
        });
        // The lead finder kept the address of the contact page among the extra fields.
        DB::statement("update leads set contact_form_url = left(extra->>'Contact page', 500), extra = nullif(extra - 'Contact page', '{}'::jsonb) where jsonb_exists(extra, 'Contact page')");
        DB::statement("update leads set contact_form_url = left(p.website_review->>'contact_url', 500) from lead_proposals p where p.lead_id = leads.id and leads.contact_form_url is null and leads.email is null and p.website_review->>'contact_url' is not null");

        // Written and planned by the portal itself, under the switch of the workspace.
        Schema::table('outreach_sends', fn (Blueprint $table) => $table->boolean('automatic')->default(false));
        Schema::table('lead_proposals', fn (Blueprint $table) => $table->boolean('automatic')->default(false));
        // Set null, so the thread of the lead stays when the inbox message is removed.
        Schema::table('lead_messages', fn (Blueprint $table) => $table->foreignId('inbox_message_id')->nullable()->unique()->constrained()->nullOnDelete());
        // Only where the text belongs to exactly one message on both sides.
        DB::statement(<<<'SQL'
            update lead_messages set inbox_message_id = found.inbox_id from (
                select min(m.id) as message_id, min(i.id) as inbox_id from lead_messages m join inbox_messages i on i.lead_id = m.lead_id and i.body = m.body
                where m.direction = 'in' group by m.lead_id, m.body having count(*) = 1
            ) found where lead_messages.id = found.message_id
            SQL);
    }

    public function down(): void
    {
        Schema::table('lead_messages', fn (Blueprint $table) => $table->dropConstrainedForeignId('inbox_message_id'));
        Schema::table('lead_proposals', fn (Blueprint $table) => $table->dropColumn('automatic'));
        Schema::table('outreach_sends', fn (Blueprint $table) => $table->dropColumn('automatic'));
        DB::statement("update leads set extra = coalesce(extra, '{}'::jsonb) || jsonb_build_object('Contact page', contact_form_url) where contact_form_url is not null");
        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn(['contact_form_url', 'meeting_at', 'follow_ups']));
    }
};
