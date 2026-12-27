<?php

namespace App\Services\Upwork;

use App\Enums\PlatformIntegrationProvider;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Upwork\Client\UpworkBudgetExceededException;
use App\Services\Upwork\Client\UpworkRateLimitedException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The daily Upwork API budget. Every Upwork HTTP request reserves one call
 * here before it is sent, so a request that fails still counts:
 *
 *   search, details          discovery (stops at discovery_daily_calls, 450)
 *   token                    OAuth code exchange and token refresh
 *   account                  account name lookup after connecting
 *   connection_test          "Test connection"
 *   permission_check         "Check permissions"
 *   schema_check             the schema-check lock
 *   identity                 the freelancer identity used by Apply
 *   connects                 the Connects balance shown before a proposal is sent
 *   submit                   Apply (createJobProposal)
 *   rooms, stories, outcomes, contracts
 *                            reading after a proposal was sent (at most
 *                            activity_daily_calls, 60). They count towards the
 *                            450 as well, so the last 50 stay for people.
 *
 * All kinds share daily_calls (500). The day is the business day in
 * config('upwork.timezone'). The counter row is locked while it is checked and
 * incremented, so parallel workers never overspend.
 *
 * After a rate limit, cooldown() blocks every call for a while: nothing is
 * retried, and the next scheduled or manual run waits.
 */
class UpworkApiBudget
{
    public const DISCOVERY_KINDS = ['search', 'details'];

    public const KINDS = ['search', 'details', 'token', 'account', 'connection_test', 'permission_check', 'schema_check', 'identity', 'connects', 'submit', ...self::ACTIVITY_KINDS];

    public const ACTIVITY_KINDS = ['rooms', 'stories', 'outcomes', 'contracts'];

    public function __construct(private PlatformIntegrationService $integrations) {}

    /**
     * Reserves one call of $kind, or throws without counting anything.
     *
     * @throws UpworkRateLimitedException while cooling down after a rate limit
     * @throws UpworkBudgetExceededException when the daily (or discovery) budget is used up
     */
    public function reserve(string $kind): void
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException("Unknown Upwork API call kind [{$kind}].");
        }

        if ($until = $this->coolingDownUntil()) {
            throw new UpworkRateLimitedException('Upwork rate limit: no calls are made until '.$until->setTimezone(config('upwork.timezone'))->format('H:i').' ('.config('upwork.timezone').').');
        }

        $day = $this->today();
        $activity = in_array($kind, self::ACTIVITY_KINDS, true);
        $discovery = $activity || in_array($kind, self::DISCOVERY_KINDS, true);

        DB::transaction(function () use ($day, $kind, $discovery, $activity): void {
            DB::table('upwork_api_usage')->insertOrIgnore([
                'day' => $day, 'calls' => 0, 'discovery_calls' => 0, 'by_kind' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);

            $row = DB::table('upwork_api_usage')->where('day', $day)->lockForUpdate()->first();

            if ((int) $row->calls >= $this->dailyLimit()) {
                throw new UpworkBudgetExceededException("The daily Upwork API budget ({$this->dailyLimit()} calls) is used up. Calls resume tomorrow.");
            }

            if ($discovery && (int) $row->discovery_calls >= $this->discoveryLimit()) {
                throw new UpworkBudgetExceededException("Searching and reading stopped at {$this->discoveryLimit()} Upwork API calls today; the rest of the daily budget is kept for other calls.");
            }

            $byKind = json_decode((string) ($row->by_kind ?? '{}'), true) ?: [];
            if ($activity && $this->activityCalls($byKind) >= $this->activityLimit()) {
                throw new UpworkBudgetExceededException("Reading from Upwork stopped at {$this->activityLimit()} calls today. It continues tomorrow.");
            }
            $byKind[$kind] = (int) ($byKind[$kind] ?? 0) + 1;

            DB::table('upwork_api_usage')->where('day', $day)->update([
                'calls' => (int) $row->calls + 1,
                'discovery_calls' => (int) $row->discovery_calls + ($discovery ? 1 : 0),
                'by_kind' => json_encode($byKind, JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
        });
    }

    /**
     * Whether one more call of $kind fits in today's budget (no cooldown check).
     */
    public function allows(string $kind): bool
    {
        return $this->remaining($kind) > 0;
    }

    public function remaining(string $kind): int
    {
        $usage = $this->usage();
        $remaining = $this->dailyLimit() - $usage['calls'];

        if (in_array($kind, [...self::DISCOVERY_KINDS, ...self::ACTIVITY_KINDS], true)) {
            $remaining = min($remaining, $this->discoveryLimit() - $usage['discovery_calls']);
        }

        if (in_array($kind, self::ACTIVITY_KINDS, true)) {
            $remaining = min($remaining, $this->activityLimit() - $this->activityCalls($usage['by_kind']));
        }

        return max(0, $remaining);
    }

    /**
     * @return array{calls: int, discovery_calls: int, by_kind: array<string, int>}
     */
    public function usage(): array
    {
        $row = DB::table('upwork_api_usage')->where('day', $this->today())->first();

        return [
            'calls' => (int) ($row->calls ?? 0),
            'discovery_calls' => (int) ($row->discovery_calls ?? 0),
            'by_kind' => $row ? (json_decode((string) ($row->by_kind ?? '{}'), true) ?: []) : [],
        ];
    }

    /**
     * Starts the cooldown after Upwork answered with a rate limit.
     */
    public function cooldown(): void
    {
        $this->integrations->putUpworkSetting(
            'rate_limited_until',
            now()->addMinutes((int) config('upwork.rate_limit_cooldown_minutes', 60))->toISOString(),
        );
    }

    public function coolingDownUntil(): ?CarbonImmutable
    {
        $until = $this->integrations->get(PlatformIntegrationProvider::Upwork)->setting('rate_limited_until');

        if (! $until) {
            return null;
        }

        $until = CarbonImmutable::parse($until);

        return $until->isFuture() ? $until : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $usage = $this->usage();

        return [
            'calls_today' => $usage['calls'],
            'discovery_calls_today' => $usage['discovery_calls'],
            'by_kind' => $usage['by_kind'],
            'daily_limit' => $this->dailyLimit(),
            'discovery_limit' => $this->discoveryLimit(),
            'cooling_down_until' => $this->coolingDownUntil()?->toISOString(),
        ];
    }

    public function dailyLimit(): int
    {
        return (int) config('upwork.budget.daily_calls', 500);
    }

    public function discoveryLimit(): int
    {
        return min($this->dailyLimit(), (int) config('upwork.budget.discovery_daily_calls', 450));
    }

    public function activityLimit(): int
    {
        return (int) config('upwork.budget.activity_daily_calls', 60);
    }

    /** @param  array<string, int>  $byKind */
    private function activityCalls(array $byKind): int
    {
        return (int) array_sum(array_intersect_key($byKind, array_flip(self::ACTIVITY_KINDS)));
    }

    private function today(): string
    {
        return now(config('upwork.timezone'))->toDateString();
    }
}
