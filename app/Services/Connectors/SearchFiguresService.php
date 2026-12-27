<?php

namespace App\Services\Connectors;

use App\Models\Client;
use App\Models\ClientMetric;
use App\Models\ClientReview;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Daily figures from Google Analytics and Search Console, per client and per page, and reviews from Google Business Profile. */
class SearchFiguresService
{
    private const FIRST_TIME_DAYS = 90;

    /** Google still corrects the last days. */
    private const AGAIN_DAYS = 4;

    private const STARS = ['ONE' => 1, 'TWO' => 2, 'THREE' => 3, 'FOUR' => 4, 'FIVE' => 5];

    public function __construct(private GoogleApi $google) {}

    public function analytics(Client $client, string $property): int
    {
        $property = preg_replace('~^properties/~', '', trim($property));
        if (! ctype_digit($property)) {
            throw new ConnectorException('Enter the numeric property ID from Google Analytics.');
        }
        [$from, $to] = $this->range($client, 'visits');
        // Views were added later. The first time they are read as far back as everything else.
        if (! DB::table('page_metrics')->where('client_id', $client->id)->whereNotNull('views')->exists()) {
            $from = $from->min($to->subDays(self::FIRST_TIME_DAYS - 1));
        }
        $report = fn (array $dimensions, string $count = 'sessions') => $this->google->call($client->workspace_id, 'analytics.readonly', 'POST', "https://analyticsdata.googleapis.com/v1beta/properties/$property:runReport", ['json' => [
            'dateRanges' => [['startDate' => $from->toDateString(), 'endDate' => $to->toDateString()]], 'dimensions' => array_map(fn ($name) => ['name' => $name], $dimensions),
            'metrics' => [['name' => $count], ['name' => 'keyEvents']], 'limit' => 25000,
        ]])['rows'] ?? [];

        $days = [];
        // A day Analytics leaves out had no visits.
        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $days[$day->toDateString()] = ['visits' => 0, 'enquiries' => 0];
        }
        foreach ($report(['date']) as $row) {
            $days[$this->day($row['dimensionValues'][0]['value'])] = ['visits' => (int) $row['metricValues'][0]['value'], 'enquiries' => (int) round((float) $row['metricValues'][1]['value'])];
        }
        $pages = [];
        foreach ($report(['date', 'landingPage']) as $row) {
            if ($page = $this->path($row['dimensionValues'][1]['value'])) {
                $key = $this->day($row['dimensionValues'][0]['value']).' '.$page;
                $pages[$key] ??= ['sessions' => 0, 'conversions' => 0];
                $pages[$key]['sessions'] += (int) $row['metricValues'][0]['value'];
                $pages[$key]['conversions'] += (int) round((float) $row['metricValues'][1]['value']);
            }
        }

        // Landing pages say where a visit began, page paths what was looked at. Which pages somebody saw
        // before an enquiry is not in the Data API, so no part of it is given to other pages.
        $views = [];
        foreach ($report(['date', 'pagePath'], 'screenPageViews') as $row) {
            if ($page = $this->path($row['dimensionValues'][1]['value'])) {
                $key = $this->day($row['dimensionValues'][0]['value']).' '.$page;
                $views[$key] ??= ['views' => 0, 'page_conversions' => 0];
                $views[$key]['views'] += (int) $row['metricValues'][0]['value'];
                $views[$key]['page_conversions'] += (int) round((float) $row['metricValues'][1]['value']);
            }
        }
        $this->save($client, [], $views, ['views', 'page_conversions']);

        return $this->save($client, $days, $pages, ['sessions', 'conversions']);
    }

    public function searchConsole(Client $client, string $site): int
    {
        $site = trim($site);
        if (! preg_match('~^(sc-domain:|https?://)~', $site)) {
            throw new ConnectorException('Enter the property as Search Console shows it: a full address, or sc-domain: and the domain.');
        }
        [$from, $to] = $this->range($client, 'clicks');
        $query = fn (array $dimensions) => $this->google->call($client->workspace_id, 'webmasters.readonly', 'POST', 'https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($site).'/searchAnalytics/query', ['json' => [
            'startDate' => $from->toDateString(), 'endDate' => $to->toDateString(), 'dimensions' => $dimensions, 'rowLimit' => 25000,
        ]])['rows'] ?? [];

        $days = [];
        foreach ($query(['date']) as $row) {
            $days[$row['keys'][0]] = ['clicks' => (int) $row['clicks'], 'impressions' => (int) $row['impressions']];
        }
        $pages = [];
        foreach ($query(['date', 'page']) as $row) {
            if ($page = $this->path($row['keys'][1])) {
                $key = "{$row['keys'][0]} $page";
                $old = $pages[$key] ?? ['clicks' => 0, 'impressions' => 0, 'position' => 0, 'keywords' => 0];
                $shown = $old['impressions'] + (int) $row['impressions'];
                $pages[$key] = ['clicks' => $old['clicks'] + (int) $row['clicks'], 'impressions' => $shown, 'position' => $shown ? round(($old['position'] * $old['impressions'] + $row['position'] * $row['impressions']) / $shown, 2) : 0, 'keywords' => 0];
            }
        }
        $words = [];
        foreach ($query(['date', 'page', 'query']) as $row) {
            $key = "{$row['keys'][0]} {$this->path($row['keys'][1])}";
            if (isset($pages[$key])) {
                $words[$key][$row['keys'][2]] = true;
            }
        }
        foreach ($words as $key => $found) {
            $pages[$key]['keywords'] = count($found);
        }

        return $this->save($client, $days, $pages, ['clicks', 'impressions', 'position', 'keywords']);
    }

    /** New reviews. A review somebody changed or removed on Google is updated or left as it was. */
    public function reviews(Client $client, string $location): int
    {
        if (! preg_match('~^accounts/\d+/locations/\d+$~', trim($location))) {
            throw new ConnectorException('Enter the location as accounts/123/locations/456.');
        }
        $saved = 0;
        $page = null;
        for ($round = 0; $round < 10; $round++) {
            $answer = $this->google->call($client->workspace_id, 'business.manage', 'GET', 'https://mybusiness.googleapis.com/v4/'.trim($location).'/reviews', ['query' => array_filter(['pageSize' => 50, 'pageToken' => $page])]);
            foreach ($answer['reviews'] ?? [] as $review) {
                $stars = self::STARS[$review['starRating'] ?? ''] ?? null;
                if ($stars && filled($review['reviewId'] ?? null)) {
                    ClientReview::query()->updateOrCreate(['client_id' => $client->id, 'external_id' => mb_substr($review['reviewId'], 0, 300)], ['workspace_id' => $client->workspace_id, 'stars' => $stars, 'text' => mb_substr((string) ($review['comment'] ?? ''), 0, 5000) ?: null, 'reviewed_on' => CarbonImmutable::parse($review['createTime'])->toDateString(), 'source' => 'google']);
                    $saved++;
                }
            }
            if (! $page = $answer['nextPageToken'] ?? null) {
                break;
            }
        }

        return $saved;
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    private function range(Client $client, string $metric): array
    {
        $yesterday = CarbonImmutable::yesterday();
        $last = ClientMetric::query()->where('client_id', $client->id)->where('source', 'google')->where('metric', $metric)->max('date');
        $from = $last ? CarbonImmutable::parse($last)->subDays(self::AGAIN_DAYS) : $yesterday->subDays(self::FIRST_TIME_DAYS - 1);

        return [$from->min($yesterday), $yesterday];
    }

    private function save(Client $client, array $days, array $pages, array $columns): int
    {
        $stamp = ['workspace_id' => $client->workspace_id, 'client_id' => $client->id, 'created_at' => now(), 'updated_at' => now()];
        $figures = collect($days)->flatMap(fn (array $values, string $date) => array_map(fn ($metric, $value) => [...$stamp, 'date' => $date, 'source' => 'google', 'metric' => $metric, 'value' => $value], array_keys($values), $values));
        $rows = collect($pages)->map(function (array $values, string $key) use ($stamp) {
            [$date, $page] = explode(' ', $key, 2);

            return [...$stamp, 'date' => $date, 'page' => $page, ...$values];
        })->values();
        DB::transaction(function () use ($figures, $rows, $columns): void {
            $figures->chunk(500)->each(fn (Collection $part) => ClientMetric::query()->toBase()->upsert($part->values()->all(), ['client_id', 'date', 'source', 'metric'], ['value', 'updated_at']));
            $rows->chunk(500)->each(fn (Collection $part) => DB::table('page_metrics')->upsert($part->values()->all(), ['client_id', 'date', 'page'], [...$columns, 'updated_at']));
        });

        return $figures->count();
    }

    /** Analytics gives paths and Search Console whole addresses; both are kept as the path. */
    private function path(string $page): ?string
    {
        $path = parse_url($page, PHP_URL_PATH) ?: '/';

        return str_starts_with($path, '/') && ! str_contains($path, ' ') ? mb_substr(mb_scrub($path), 0, 700) : null;
    }

    private function day(string $date): string
    {
        return substr($date, 0, 4).'-'.substr($date, 4, 2).'-'.substr($date, 6, 2);
    }
}
