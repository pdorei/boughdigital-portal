<?php

namespace App\Services\Reporting;

use App\Models\ClientMetric;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Visits per calendar week from the figures we have, whether they came by day or by week. */
class TrafficService
{
    /** The change that is worth telling people about, in percent. */
    public const NOTABLE = 20;

    /**
     * The last complete week with figures against the week before it.
     *
     * @param  iterable<int>  $clientIds
     * @return Collection<int, array{week_end: string, visits: int, change: int}> by client
     */
    public function weekly(iterable $clientIds, CarbonImmutable $today): Collection
    {
        $monday = $today->startOfWeek();

        return ClientMetric::query()->whereIn('client_id', collect($clientIds))->where('metric', 'visits')->where('date', '>=', $monday->subWeeks(9)->toDateString())->where('date', '<', $monday->toDateString())->get()
            ->groupBy('client_id')->map(function (Collection $rows) {
                // A service and an import can both hold a day; one source is used, the one with the latest figures.
                $rows = $rows->where('source', $rows->sortByDesc('date')->first()->source);
                $weeks = $rows->groupBy(fn (ClientMetric $row) => $row->date->startOfWeek()->toDateString());
                $last = $weeks->keys()->max();
                [$now, $before] = [$weeks[$last], $weeks[CarbonImmutable::parse($last)->subWeek()->toDateString()] ?? collect()];
                // A week with fewer days than the other says nothing about a change.
                if ($now->count() !== $before->count() || ! $before->sum('value')) {
                    return null;
                }

                return ['week_end' => CarbonImmutable::parse($last)->endOfWeek()->toDateString(), 'visits' => (int) $now->sum('value'), 'change' => (int) round(($now->sum('value') - $before->sum('value')) * 100 / $before->sum('value'))];
            })->filter();
    }

    /** Percent change of the last 28 days with figures against the 28 before them; null without both. */
    public function trend(int $clientId): ?int
    {
        $rows = ClientMetric::query()->where('client_id', $clientId)->where('metric', 'visits')->where('date', '>=', now()->subDays(90)->toDateString())->orderBy('date')->get();
        if ($rows->isEmpty()) {
            return null;
        }
        $rows = $rows->where('source', $rows->last()->source);
        $end = CarbonImmutable::parse($rows->last()->date);
        $sum = fn (CarbonImmutable $from, CarbonImmutable $to) => $rows->filter(fn (ClientMetric $row) => $row->date->gt($from) && $row->date->lte($to));
        [$now, $before] = [$sum($end->subDays(28), $end), $sum($end->subDays(56), $end->subDays(28))];

        return $now->count() === $before->count() && $before->sum('value') > 0 ? (int) round(($now->sum('value') - $before->sum('value')) * 100 / $before->sum('value')) : null;
    }
}
