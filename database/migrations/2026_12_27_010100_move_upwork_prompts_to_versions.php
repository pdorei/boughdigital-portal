<?php

use App\Services\Ai\DefaultPrompts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * The three Upwork prompts get versions like every other prompt. A text
 * somebody changed becomes the current version; the default is kept before it.
 * The old copy in the Upwork settings is left where it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        $encrypted = DB::table('application_settings')->where('key', 'upwork')->value('encrypted_value');
        $texts = $encrypted ? (json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR)['prompts'] ?? []) : [];

        foreach (['fit_check', 'cover_letter', 'screening_answers'] as $name) {
            $key = "upwork.$name";
            $default = DefaultPrompts::all()[$key];
            $text = $texts[$name] ?? null;

            // Prompts that were never changed are created when they are first used.
            if (! is_string($text) || trim($text) === '' || trim($text) === $default['template'] || DB::table('prompts')->where('key', $key)->exists()) {
                continue;
            }

            $now = ['created_at' => now(), 'updated_at' => now()];
            $prompt = DB::table('prompts')->insertGetId(['key' => $key, 'name' => $default['name'], 'description' => $default['description'], ...$now]);
            $version = ['prompt_id' => $prompt, 'system' => $default['system'], ...$now];
            DB::table('prompt_versions')->insert([...$version, 'version' => 1, 'template' => $default['template'], 'is_default' => true]);
            $current = DB::table('prompt_versions')->insertGetId([...$version, 'version' => 2, 'template' => $text, 'is_default' => false]);
            DB::table('prompts')->where('id', $prompt)->update(['current_version_id' => $current]);
        }
    }

    /** The versions stay: they may have been edited or used since. */
    public function down(): void {}
};
