<?php

namespace App\Services\Upwork;

use App\Enums\UpworkJobType;
use App\Models\UpworkCategory;
use App\Models\UpworkJob;
use App\Services\Upwork\Client\UpworkJobData;
use Illuminate\Support\Str;

/**
 * The search filters: global ones from Search settings, overridden per
 * category. Used by discovery (which jobs to keep), the hard rules and the
 * bid rules, so the focus-country rule is applied the same way everywhere.
 *
 * - payment_type: both | fixed | hourly
 * - min_fixed_budget, min_hourly_rate (top of the client's range)
 * - experience_levels: entry_level | intermediate | expert (empty = any)
 * - client_countries: empty = any country
 * - focus_countries + focus_any_budget: a fixed-price job from a focus
 *   country is kept below min_fixed_budget, but always goes to review.
 *
 * A value the job does not state (no budget, no level, no country) never
 * excludes it here; the hard rules and the fit check decide.
 */
class UpworkSearchFilters
{
    public const KEYS = ['payment_type', 'min_fixed_budget', 'min_hourly_rate', 'experience_levels', 'client_countries', 'focus_countries', 'focus_any_budget'];

    public const RULE_FILTERS = 'filters';

    public const RULE_FOCUS = 'focus_country';

    public const FOCUS_FLAG = 'Below minimum — focus country';

    /**
     * Global filters with the category's non-null overrides on top.
     *
     * @param  array<string, mixed>  $settings  the full Upwork settings
     * @return array<string, mixed>
     */
    public static function effective(array $settings, ?UpworkCategory $category): array
    {
        $filters = array_intersect_key($settings['search'] ?? [], array_flip(self::KEYS));

        foreach (($category?->filters ?? []) as $key => $value) {
            if (in_array($key, self::KEYS, true) && $value !== null) {
                $filters[$key] = $value;
            }
        }

        return $filters;
    }

    /**
     * Which rule lets the job in (RULE_FILTERS or RULE_FOCUS), or null when
     * the filters exclude it.
     *
     * @param  array<string, mixed>  $filters  from effective()
     */
    public static function match(UpworkJobData $job, array $filters): ?string
    {
        $type = $filters['payment_type'] ?? 'both';
        if (in_array($type, ['fixed', 'hourly'], true) && $job->jobType->value !== $type) {
            return null;
        }

        $levels = array_map('strtolower', $filters['experience_levels'] ?? []);
        if ($levels !== [] && $job->experienceLevel && ! in_array($job->experienceLevel, ['none', ...$levels], true)) {
            return null;
        }

        // Focus countries are always searched, like the old search C.
        if (! self::countryAllowed($job->clientCountry, $filters) && ! self::isFocusCountry($job->clientCountry, $filters)) {
            return null;
        }

        $topRate = $job->hourlyMax ?? $job->hourlyMin;
        if ($job->jobType === UpworkJobType::Hourly && filled($filters['min_hourly_rate'] ?? null) && $topRate !== null && $topRate > 0
            && $topRate < (float) $filters['min_hourly_rate']) {
            return null;
        }

        if ($job->jobType === UpworkJobType::Fixed && filled($filters['min_fixed_budget'] ?? null)
            && $job->fixedBudget !== null && $job->fixedBudget > 0 && $job->fixedBudget < (float) $filters['min_fixed_budget']) {
            return self::isFocusCountry($job->clientCountry, $filters) ? self::RULE_FOCUS : null;
        }

        return self::RULE_FILTERS;
    }

    /**
     * Whether a stored job is a fixed-price job below $minimum that is kept
     * only because its client is in a focus country.
     *
     * @param  array<string, mixed>  $filters  from effective()
     */
    public static function focusBelowMinimum(UpworkJob $job, array $filters, float $minimum): bool
    {
        return $job->job_type === UpworkJobType::Fixed
            && $job->fixed_budget !== null
            && (float) $job->fixed_budget > 0
            && (float) $job->fixed_budget < $minimum
            && self::isFocusCountry($job->client_country, $filters);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public static function isFocusCountry(?string $country, array $filters): bool
    {
        if (! ($filters['focus_any_budget'] ?? false) || blank($country)) {
            return false;
        }

        return in_array(self::normalise($country), array_map(self::normalise(...), $filters['focus_countries'] ?? []), true);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public static function countryAllowed(?string $country, array $filters): bool
    {
        $countries = array_map(self::normalise(...), $filters['client_countries'] ?? []);

        // A job without a country is not excluded by the country list.
        return $countries === [] || blank($country) || in_array(self::normalise($country), $countries, true);
    }

    /**
     * The filters Upwork applies itself (MarketplaceJobPostingsSearchFilter,
     * upwork-graphql-docs.html:73453-73621). Everything else is applied in
     * code by match():
     * - jobType_eq (73501, ContractType HOURLY|FIXED 64235): fixed or hourly only.
     * - experienceLevel_eq (73549, enum 67583): takes one level, so only
     *   when exactly one is chosen.
     * - locations_any (73555): only when the country list is set and no focus
     *   country lies outside it (otherwise focus-country jobs would be lost).
     * Budget and rate ranges (73525, 73531) are not sent: whether hourlyRate_eq
     * matches the top of the range is not documented, and it would not save
     * a call.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public static function serverFilters(array $filters): array
    {
        $server = [];
        $type = $filters['payment_type'] ?? 'both';

        if (in_array($type, ['fixed', 'hourly'], true)) {
            $server['jobType_eq'] = strtoupper($type);
        }

        $levels = array_values(array_unique(array_map('strtolower', $filters['experience_levels'] ?? [])));
        if (count($levels) === 1) {
            $server['experienceLevel_eq'] = match ($levels[0]) {
                'entry_level' => 'ENTRY_LEVEL',
                'intermediate' => 'INTERMEDIATE',
                default => 'EXPERT',
            };
        }

        $countries = array_values(array_filter(array_map('trim', $filters['client_countries'] ?? [])));
        $focus = ($filters['focus_any_budget'] ?? false) ? array_map(self::normalise(...), $filters['focus_countries'] ?? []) : [];
        $outside = array_diff($focus, array_map(self::normalise(...), $countries));

        if ($countries !== [] && $outside === []) {
            $server['locations_any'] = $countries;
        }

        return $server;
    }

    /**
     * Validation rules for a filters array under $prefix. Category overrides
     * are nullable (null = use the global value).
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(string $prefix, bool $overrides = false): array
    {
        $optional = $overrides ? ['sometimes', 'nullable'] : ['sometimes'];

        return [
            $prefix => $overrides ? ['sometimes', 'nullable', 'array'] : ['sometimes', 'array'],
            "{$prefix}.payment_type" => [...$optional, 'in:both,fixed,hourly'],
            "{$prefix}.min_fixed_budget" => [...$optional, 'nullable', 'numeric', 'min:0', 'max:1000000'],
            "{$prefix}.min_hourly_rate" => [...$optional, 'nullable', 'numeric', 'min:0', 'max:1000'],
            "{$prefix}.experience_levels" => [...$optional, 'array'],
            "{$prefix}.experience_levels.*" => ['in:entry_level,intermediate,expert'],
            "{$prefix}.client_countries" => [...$optional, 'array', 'max:50'],
            "{$prefix}.client_countries.*" => ['string', 'min:2', 'max:80', 'distinct:ignore_case'],
            "{$prefix}.focus_countries" => [...$optional, 'array', 'max:50'],
            "{$prefix}.focus_countries.*" => ['string', 'min:2', 'max:80', 'distinct:ignore_case'],
            "{$prefix}.focus_any_budget" => [...$optional, 'boolean'],
        ];
    }

    private static function normalise(?string $country): string
    {
        return Str::lower(trim((string) $country));
    }
}
