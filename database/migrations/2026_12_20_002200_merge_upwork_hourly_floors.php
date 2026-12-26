<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One hourly floor. There were two: search.min_hourly_rate (search filter,
 * default $25) and fit.min_hourly_rate (hard rule and bid rule, default $20).
 * Every job passes the search filter first, so the floor in effect was the
 * higher of the two. That value is kept as search.min_hourly_rate and the
 * fit value is removed. Nothing changes when neither was stored.
 *
 * The settings are stored encrypted (application_settings, key "upwork").
 * Other keys are left exactly as they are.
 */
return new class extends Migration
{
    private const KEY = 'upwork';

    private const SEARCH_DEFAULT = 25;

    private const FIT_DEFAULT = 20;

    public function up(): void
    {
        $settings = $this->read();

        if ($settings === null || ! array_key_exists('min_hourly_rate', $settings['fit'] ?? [])) {
            return;
        }

        $fit = $settings['fit']['min_hourly_rate'];
        $search = array_key_exists('min_hourly_rate', $settings['search'] ?? [])
            ? $settings['search']['min_hourly_rate']
            : self::SEARCH_DEFAULT;

        // A search floor of null means "no minimum"; the rule floor then was the only one.
        $floor = $search === null ? $fit : max((float) $search, (float) ($fit ?? self::FIT_DEFAULT));

        $settings['search'] = [...($settings['search'] ?? []), 'min_hourly_rate' => $floor];
        unset($settings['fit']['min_hourly_rate']);

        $this->write($settings);
    }

    public function down(): void
    {
        // The removed value cannot be told apart from the search floor any more;
        // the old code falls back to its default ($20), which is never stricter.
    }

    /**
     * @return array<string, mixed>|null
     */
    private function read(): ?array
    {
        if (! Schema::hasTable('application_settings')) {
            return null;
        }

        $encrypted = DB::table('application_settings')->where('key', self::KEY)->value('encrypted_value');

        return $encrypted ? json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR) : null;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function write(array $settings): void
    {
        DB::table('application_settings')->where('key', self::KEY)->update([
            'encrypted_value' => Crypt::encryptString(json_encode($settings, JSON_THROW_ON_ERROR)),
            'updated_at' => now(),
        ]);
    }
};
