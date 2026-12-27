<?php

namespace App\Services\Platform;

use App\Enums\ActivityEvent;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Figures a Super Admin may change without a release. The starting values are in config/portal.php. */
class PortalDefaults
{
    /** config key => [label, lowest, highest] */
    public const FIELDS = [
        'margin_percent' => ['Margin on new client terms (%)', 0, 95],
        'word_tolerance_percent' => ['Allowed difference from the word target (%)', 0, 50],
        'invoice_terms_days' => ['Days until an invoice is due', 0, 120],
        'invoice_draft_day' => ['Day of the month next month\'s invoices are drafted (0 = only by hand)', 0, 28],
        'pay_run_day' => ['Day of the month writers are paid (0 = not set)', 0, 28],
        'survey_months' => ['Months between surveys and review requests', 1, 36],
        'planned_piece_words' => ['Words expected of one planned piece', 100, 10000],
        'writer_words_per_hour' => ['Words a writer finishes in an hour, for free hours', 50, 2000],
        'weak_piece_days' => ['Days online before a piece can count as weak', 1, 365],
        'weak_piece_views' => ['Views below which such a piece counts as weak', 1, 100000],
        'facebook_post_characters' => ['Longest Facebook post (characters)', 100, 63206],
        'quiz_pass_percent' => ['Training pass mark (%)', 1, 100],
        'writer_score_drop' => ['Points a writer\'s average may fall before the Team Leader is told', 1, 50],
        'snapshot_change_percent' => ['Change in a month from which a search figure is marked (%)', 1, 100],
        'mcp_log_days' => ['Days the list of what Claude did is kept', 30, 730],
        'keyword_cadence.weekly_below' => ['Keyword reports are weekly below this retainer (AUD)', 0, 1000000],
        'keyword_cadence.daily_above' => ['Keyword reports are daily above this retainer (AUD)', 0, 1000000],
    ];

    private const KEY = 'portal_defaults';

    public static function get(string $key): int
    {
        $saved = Cache::rememberForever('portal.defaults', fn () => json_decode((string) DB::table('application_settings')->where('key', self::KEY)->value('encrypted_value'), true) ?: []);

        return (int) ($saved[$key] ?? config("portal.$key"));
    }

    /** @return list<array{key: string, label: string, min: int, max: int, value: int, standard: int}> */
    public static function all(): array
    {
        return array_map(fn (string $key, array $field) => ['key' => $key, 'label' => $field[0], 'min' => $field[1], 'max' => $field[2], 'value' => self::get($key), 'standard' => (int) config("portal.$key")], array_keys(self::FIELDS), self::FIELDS);
    }

    /** @param  array<string, int>  $values */
    public function save(User $user, array $values): void
    {
        $changed = array_filter(array_intersect_key($values, self::FIELDS), fn ($value, $key) => (int) $value !== self::get($key), ARRAY_FILTER_USE_BOTH);
        $all = array_combine(array_keys(self::FIELDS), array_map(fn ($key) => (int) ($values[$key] ?? self::get($key)), array_keys(self::FIELDS)));
        // Plain figures, not secrets; the column is shared with settings that are.
        DB::table('application_settings')->updateOrInsert(['key' => self::KEY], ['encrypted_value' => json_encode($all), 'updated_at' => now()]);
        Cache::forget('portal.defaults');
        if ($changed) {
            app(ActivityLogger::class)->log(ActivityEvent::DefaultsUpdated, null, $user, null, $changed);
        }
    }
}
