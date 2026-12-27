<?php

namespace App\Services\Upwork;

use App\Enums\ActivityEvent;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Upwork automation settings, stored in application_settings under "upwork"
 * (encrypted, like the storage settings). Saving merges into what is stored,
 * so keys the form does not know about are kept.
 */
class UpworkSettingsService
{
    private const KEY = 'upwork';

    public function __construct(private ActivityLogger $activity, private UpworkPrompts $prompts) {}

    /**
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        return [...$this->base(), 'prompts' => $this->prompts->templates()];
    }

    /**
     * Everything except the prompts, which are versioned in the prompts table.
     *
     * @return array<string, mixed>
     */
    private function base(): array
    {
        // Prompt texts saved here before they had versions stay stored, but are no longer used.
        $stored = Arr::except($this->stored(), 'prompts');

        // Settings saved before categories existed carry searches A/B/C; the
        // new "search" section is derived from them until it is saved once.
        if (! isset($stored['search']) && is_array($stored['searches'] ?? null)) {
            $stored['search'] = $this->searchFromLegacy($stored['searches']);
        }

        return $this->merge($this->defaults(), $stored);
    }

    /**
     * Maps the retired searches A (fixed, budget minimum), B (hourly, rate
     * minimum) and C (focus countries, any budget) onto the global filters.
     *
     * @param  array<string, array<string, mixed>>  $searches
     * @return array<string, mixed>
     */
    private function searchFromLegacy(array $searches): array
    {
        $a = $searches['a'] ?? [];
        $b = $searches['b'] ?? [];
        $c = $searches['c'] ?? [];
        $levels = array_values(array_unique([...($a['experience_levels'] ?? []), ...($b['experience_levels'] ?? []), ...($c['experience_levels'] ?? [])]));
        $aOn = (bool) ($a['enabled'] ?? false);
        $bOn = (bool) ($b['enabled'] ?? false);

        return array_filter([
            'payment_type' => $aOn && ! $bOn ? 'fixed' : ($bOn && ! $aOn ? 'hourly' : 'both'),
            'min_fixed_budget' => $a['fixed_budget_min'] ?? null,
            'min_hourly_rate' => $b['hourly_rate_min'] ?? null,
            'experience_levels' => $levels ?: null,
            'focus_countries' => ($c['client_countries'] ?? null) ?: null,
            'focus_any_budget' => (bool) ($c['enabled'] ?? false),
        ], fn ($value) => $value !== null);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return data_get(str_starts_with($key, 'prompts') ? $this->settings() : $this->base(), $key, $default);
    }

    /**
     * @param  array<string, mixed>  $data  validated input
     * @return array<string, mixed>
     */
    public function update(array $data, User $user): array
    {
        $before = $this->settings();

        DB::transaction(function () use ($data, $user): void {
            $this->write($this->merge($this->stored(), Arr::except($data, 'prompts')));
            $this->prompts->save($data['prompts'] ?? [], $user);
        });

        $after = $this->settings();
        $changed = collect(array_keys($data))
            ->filter(fn (string $section) => ($before[$section] ?? null) != ($after[$section] ?? null))
            ->values()
            ->all();

        if ($changed !== []) {
            // Section names only: prompt text is not copied into the activity log.
            $this->activity->log(ActivityEvent::UpworkSettingsUpdated, null, $user, null, ['sections' => $changed]);
        }

        return $after;
    }

    /**
     * Replaces one stored section as a whole (no merge, no activity entry:
     * the caller logs its own event). Other sections are kept.
     *
     * @param  array<string, mixed>  $value
     */
    public function replaceSection(string $section, array $value): void
    {
        $stored = $this->stored();
        $stored[$section] = $value;

        $this->write($stored);
    }

    /**
     * Updates the manually entered Connects balance (e.g. after a proposal is sent).
     */
    public function adjustConnectsBalance(int $spent): void
    {
        $balance = $this->get('bidding.connects_balance');

        if ($balance === null || $spent <= 0) {
            return;
        }

        $stored = $this->stored();
        data_set($stored, 'bidding.connects_balance', max(0, (int) $balance - $spent));
        $this->write($stored);
    }

    /**
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        $levels = ['intermediate', 'expert'];

        return [
            'automation_enabled' => false,
            'run_interval_minutes' => 60,
            // Apply (createJobProposal) is off until a person switches it on.
            'apply' => ['enabled' => false],
            // Keywords live on the categories (Upwork > Categories). These
            // global filters apply to every category unless it overrides them.
            'search' => [
                'payment_type' => 'both',
                'min_fixed_budget' => 1000,
                'min_hourly_rate' => 25,
                'experience_levels' => $levels,
                'client_countries' => [],
                'focus_countries' => ['Australia'],
                // Relaxes only the fixed-price minimum for focus countries; such
                // jobs always go to review (never auto-accepted).
                'focus_any_budget' => true,
            ],
            // The hourly floor is search.min_hourly_rate (or the category's
            // own): one value for the search filter, hard rules and bids.
            'fit' => [
                'min_fixed_budget' => 1000,
                'max_proposals' => 50,
                'max_job_age_minutes' => 90,
                // Skip when the client's rating is under min_client_rating AND
                // they have at least min_client_reviews reviews.
                'client_rating_rule' => true,
                'min_client_rating' => 4.0,
                'min_client_reviews' => 5,
                'auto_accept_score' => 75,
                'review_score' => 40,
            ],
            'bidding' => [
                'hourly_bid_standard' => 25,
                'hourly_bid_premium' => 30,
                'daily_connects_cap' => 100,
                'connects_balance' => null,
                'connects_balance_floor' => 50,
                'send_delay_min_minutes' => 30,
                'send_delay_max_minutes' => 90,
                'proposal_expiry_minutes' => 180,
            ],
            // Upwork > Profile: what the proposal prompts know about me.
            // won_proposals: up to 5 of {title, category (slug or null), text}.
            'profile' => [
                'summary' => '',
                'won_proposals' => [],
            ],
            // Upwork > Leads: the workspace whose lead list gets every proposal
            // once it is sent. Off until a person chooses one.
            'leads' => ['workspace_id' => null],
        ];
    }

    /**
     * Associative arrays merge key by key; lists (keywords, countries, levels)
     * are replaced as a whole so removing an item works.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function merge(array $base, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            if (is_array($value) && ! array_is_list($value) && is_array($base[$key] ?? null) && ! array_is_list($base[$key])) {
                $base[$key] = $this->merge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        if (! Schema::hasTable('application_settings')) {
            return [];
        }

        $encrypted = DB::table('application_settings')->where('key', self::KEY)->value('encrypted_value');

        return $encrypted ? json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR) : [];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function write(array $settings): void
    {
        $exists = DB::table('application_settings')->where('key', self::KEY)->exists();
        $value = ['encrypted_value' => Crypt::encryptString(json_encode($settings, JSON_THROW_ON_ERROR)), 'updated_at' => now()];

        $exists
            ? DB::table('application_settings')->where('key', self::KEY)->update($value)
            : DB::table('application_settings')->insert([...$value, 'key' => self::KEY, 'created_at' => now()]);
    }
}
