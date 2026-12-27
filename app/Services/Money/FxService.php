<?php

namespace App\Services\Money;

use App\Enums\ActivityEvent;
use App\Enums\Currency;
use App\Enums\PlatformIntegrationProvider;
use App\Models\FxRate;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\ServiceConnections;
use App\Services\Connectors\XeroService;
use App\Services\Web\PageUnavailable;
use App\Services\Web\PublicPage;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/** Weekly rates to AUD: entered by hand, from Xero, or from the European Central Bank. The row says which. */
class FxService
{
    /** The reference rates of the last working day, for one euro. Public, without a key. */
    private const ECB = 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml';

    public function __construct(private ActivityLogger $activity, private PublicPage $pages, private XeroService $xero, private ServiceConnections $connections) {}

    /** The rate of the week an invoice is issued in. An older week is never used silently. */
    public function forDate(Currency $currency, CarbonInterface $date): ?array
    {
        $week = Carbon::parse($date->toDateString())->startOfWeek()->toDateString();
        if ($currency === Currency::Aud) {
            return ['rate' => 1.0, 'week' => $week];
        }
        $rate = FxRate::query()->where('currency', $currency->value)->whereDate('week_start', $week)->first();

        return $rate ? ['rate' => (float) $rate->rate_to_aud, 'week' => $week] : null;
    }

    public function save(User $user, string $currency, string $date, float $rate, string $source = 'manual'): FxRate
    {
        abort_unless($user->can('manage-platform-settings'), 403);
        $row = FxRate::query()->updateOrCreate(['week_start' => Carbon::parse($date)->startOfWeek()->toDateString(), 'currency' => $currency], ['rate_to_aud' => $rate, 'source' => $source, 'created_by' => $user->id]);
        $this->activity->log(ActivityEvent::FxRateSaved, null, $user, null, ['currency' => $currency, 'week' => $row->week_start->toDateString(), 'rate' => (string) $row->rate_to_aud]);

        return $row;
    }

    /**
     * Fills in this week's rates that nobody entered yet. A rate that is there is never changed.
     *
     * @param  bool  $bank  ask the European Central Bank for what Xero does not have
     * @return int rates added
     *
     * @throws PageUnavailable
     */
    public function pullWeek(bool $bank = true): int
    {
        $week = now(config('portal.fx.timezone'))->startOfWeek()->toDateString();
        $known = FxRate::query()->whereDate('week_start', $week)->pluck('currency')->all();
        $missing = array_filter(Currency::cases(), fn (Currency $currency) => $currency !== Currency::Aud && ! in_array($currency->value, $known, true));
        if (! $missing) {
            return 0;
        }
        $added = 0;
        foreach ($this->fromXero(CarbonImmutable::parse($week)) as $currency => $rate) {
            if (in_array($currency, array_map(fn (Currency $missed) => $missed->value, $missing), true)) {
                $added += FxRate::query()->createOrFirst(['week_start' => $week, 'currency' => $currency], ['rate_to_aud' => $rate, 'source' => 'xero'])->wasRecentlyCreated ? 1 : 0;
                $missing = array_filter($missing, fn (Currency $missed) => $missed->value !== $currency);
            }
        }
        if (! $missing || ! $bank) {
            return $added;
        }
        preg_match_all('/currency=[\'"]([A-Z]{3})[\'"]\s+rate=[\'"](\d+(?:\.\d+)?)[\'"]/', $this->pages->get(self::ECB)['body'], $found);
        $perEuro = ['EUR' => 1.0, ...array_map(floatval(...), array_combine($found[1], $found[2]))];
        foreach ($missing as $currency) {
            if (($perEuro['AUD'] ?? 0) <= 0 || ($perEuro[$currency->value] ?? 0) <= 0) {
                throw new PageUnavailable("The bank gave no rate for $currency->value.");
            }
            $row = FxRate::query()->createOrFirst(['week_start' => $week, 'currency' => $currency->value], ['rate_to_aud' => round($perEuro['AUD'] / $perEuro[$currency->value], 6), 'source' => 'ecb']);
            $added += $row->wasRecentlyCreated ? 1 : 0;
        }

        return $added;
    }

    /** @return array<string, float> */
    private function fromXero(CarbonImmutable $week): array
    {
        $workspace = $this->connections->owner(PlatformIntegrationProvider::Xero);
        try {
            return $workspace ? $this->xero->rates($workspace, $week) : [];
        } catch (ConnectorException $exception) {
            // The bank can still answer, and the next hour tries again.
            $this->connections->note(PlatformIntegrationProvider::Xero, $exception->getMessage());

            return [];
        }
    }

    public function recent(): array
    {
        return FxRate::query()->orderByDesc('week_start')->limit(48)->get()->groupBy(fn ($rate) => $rate->week_start->toDateString())
            ->map(fn ($rates, $week) => ['week' => $week, 'rates' => $rates->pluck('rate_to_aud', 'currency'), 'source' => $rates->first()->source])->values()->all();
    }
}
