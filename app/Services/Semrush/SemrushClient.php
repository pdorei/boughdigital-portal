<?php

namespace App\Services\Semrush;

use App\Enums\PlatformIntegrationProvider;
use App\Models\PlatformIntegration;
use App\Services\Connectors\OutsideCall;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Retention\ProviderRetention;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Reads figures from the Semrush Analytics API. Answers are semicolon-separated
 * text. Every line costs units, so the monthly limit is checked before a call
 * and the lines received are counted after it. The key is never logged.
 */
class SemrushClient
{
    /** Units per line for the reports used here. */
    private const COST = ['domain_ranks' => 10, 'domain_organic' => 10, 'domain_organic_organic' => 40, 'domain_domains' => 80, 'domain_rank_history' => 10, 'phrase_these' => 10, 'phrase_related' => 40, 'backlinks_overview' => 40];

    /** Projects and Position Tracking: per request, or per keyword for the positions. */
    public const PROJECT_COST = 100;

    private const BRAND_LINES = 100;

    /** Units for one domain in a monthly snapshot; the client itself also gets its branded part. */
    public const SNAPSHOT_COST = self::COST['domain_ranks'] + self::COST['backlinks_overview'];

    public const BRAND_COST = self::COST['domain_organic'] * self::BRAND_LINES;

    /** Days an answer is used again before the same question costs units again. Semrush allows a month at most. */
    private const KEEP_DAYS = ['domain_ranks' => 1, 'domain_organic_organic' => 7, 'domain_domains' => 7, 'phrase_these' => 7, 'phrase_related' => 7, 'backlinks_overview' => 7];

    public const GAP_COST = self::COST['domain_domains'];

    public const POSITION_COST = self::COST['domain_organic'];

    public const IDEA_COST = self::COST['phrase_related'];

    /** Semrush numbers what a searcher wants. */
    private const INTENTS = ['commercial', 'informational', 'navigational', 'transactional'];

    /** Country names people type => Semrush database. */
    private const DATABASES = ['australia' => 'au', 'new zealand' => 'nz', 'ireland' => 'ie', 'united kingdom' => 'uk', 'uk' => 'uk', 'england' => 'uk', 'united states' => 'us', 'usa' => 'us', 'us' => 'us', 'canada' => 'ca', 'singapore' => 'sg', 'india' => 'in', 'south africa' => 'za'];

    public function __construct(private PlatformIntegrationService $integrations) {}

    /** Why no figures may be read now although there is a key, or null. */
    public function blocked(): ?string
    {
        return ProviderRetention::blocked(ProviderRetention::SEMRUSH);
    }

    public function isConfigured(): bool
    {
        return filled(config('portal.semrush.key')) || filled($this->connection()->credentials['api_key'] ?? null);
    }

    public function remaining(): int
    {
        return max(0, (int) ($this->connection()->setting('monthly_units') ?: config('portal.semrush.monthly_units')) - (int) DB::table('service_usage')->where('service', 'semrush')->where('month', now()->startOfMonth()->toDateString())->value('units'));
    }

    public static function knowsCountry(string $country): bool
    {
        return isset(self::DATABASES[mb_strtolower(trim($country))]);
    }

    public static function database(?string $country): string
    {
        return self::DATABASES[mb_strtolower(trim((string) $country))] ?? config('portal.semrush.database');
    }

    /** @return array{traffic: ?int, keywords: ?int} */
    public function overview(string $domain, string $database): array
    {
        $row = $this->report('domain_ranks', ['domain' => self::host($domain), 'database' => $database, 'export_columns' => 'Dn,Or,Ot'], 1)[0] ?? [];

        return ['traffic' => isset($row['Organic Traffic']) ? (int) $row['Organic Traffic'] : null, 'keywords' => isset($row['Organic Keywords']) ? (int) $row['Organic Keywords'] : null];
    }

    /**
     * The keywords a domain ranks for, best known first.
     *
     * @return list<array{keyword: string, position: int, volume: ?int, cpc: ?float, difficulty: ?int, intent: ?string, url: ?string, traffic_share: ?float}>
     */
    public function positions(string $domain, string $database, int $limit = 500): array
    {
        return array_map(fn (array $row) => [...$this->keyword($row), 'position' => (int) ($row['Position'] ?? 0), 'url' => $row['Url'] ?? null, 'traffic_share' => is_numeric($row['Traffic (%)'] ?? null) ? (float) $row['Traffic (%)'] : null],
            $this->report('domain_organic', ['domain' => self::host($domain), 'database' => $database, 'export_columns' => 'Ph,Po,Nq,Cp,Kd,Ur,Tr,In', 'display_sort' => 'tr_desc'], $limit));
    }

    /**
     * Estimated visits and ranking keywords by month, newest first.
     *
     * @return list<array{date: string, traffic: int, keywords: int}>
     */
    public function history(string $domain, string $database, int $months = 12): array
    {
        $rows = $this->report('domain_rank_history', ['domain' => self::host($domain), 'database' => $database, 'export_columns' => 'Or,Ot,Dt', 'display_sort' => 'dt_desc'], $months);

        return array_values(array_filter(array_map(fn (array $row) => preg_match('/^(\d{4})-?(\d{2})-?(\d{2})$/', $row['Date'] ?? '', $day) && is_numeric($row['Organic Traffic'] ?? null) ? ['date' => "$day[1]-$day[2]-$day[3]", 'traffic' => (int) $row['Organic Traffic'], 'keywords' => (int) ($row['Organic Keywords'] ?? 0)] : null, $rows)));
    }

    /**
     * Searches, price, difficulty and intent of up to 100 keywords.
     *
     * @param  list<string>  $keywords
     */
    public function keywords(array $keywords, string $database): array
    {
        $keywords = array_slice(array_map(fn ($keyword) => str_replace(';', ' ', $keyword), $keywords), 0, 100);

        return $keywords ? array_map($this->keyword(...), $this->report('phrase_these', ['phrase' => implode(';', $keywords), 'database' => $database, 'export_columns' => 'Ph,Nq,Cp,Kd,In'], count($keywords))) : [];
    }

    /** What people also search for around a topic, most searched first. */
    public function ideas(string $phrase, string $database, int $limit): array
    {
        return array_map($this->keyword(...), $this->report('phrase_related', ['phrase' => $phrase, 'database' => $database, 'export_columns' => 'Ph,Nq,Cp,Kd,In', 'display_sort' => 'nq_desc'], $limit));
    }

    /** @return array{keyword: string, volume: ?int, cpc: ?float, difficulty: ?int, intent: ?string} */
    private function keyword(array $row): array
    {
        $number = fn (string $column) => is_numeric($row[$column] ?? null) ? $row[$column] + 0 : null;
        // Several intents are separated by commas; the first one leads.
        $intent = explode(',', (string) ($row['Intents'] ?? $row['Intent'] ?? $row['Keyword Intents'] ?? ''))[0];

        return ['keyword' => mb_strtolower(Str::squish($row['Keyword'] ?? '')), 'volume' => $number('Search Volume') === null ? null : (int) $number('Search Volume'), 'cpc' => $number('CPC'),
            'difficulty' => $number('Keyword Difficulty Index') === null ? null : (int) round($number('Keyword Difficulty Index')), 'intent' => ctype_digit($intent) ? (self::INTENTS[(int) $intent] ?? null) : null];
    }

    /** @return list<string> */
    public function competitors(string $domain, string $database, int $limit = 5): array
    {
        return array_column($this->report('domain_organic_organic', ['domain' => self::host($domain), 'database' => $database, 'export_columns' => 'Dn,Cr,Np'], $limit), 'Domain');
    }

    /** How many keywords a competitor ranks for and the domain does not, up to the limit. */
    public function missing(string $domain, string $competitor, string $database, int $limit = 100): int
    {
        return count($this->report('domain_domains', ['domains' => '*|or|'.self::host($competitor).'|-|or|'.self::host($domain), 'database' => $database, 'export_columns' => 'Ph,Nq'], $limit));
    }

    /**
     * Keywords at least one competitor ranks for and the domain does not. The columns with positions are
     * named after the domains, and the first domain has the sign * as Semrush writes it.
     *
     * @param  list<string>  $competitors
     * @return list<array{keyword: string, volume: ?int, cpc: ?float, difficulty: ?int, positions: array<string, ?int>}>
     */
    public function gap(string $domain, array $competitors, string $database, int $limit): array
    {
        $domains = [...array_map(fn ($competitor, $index) => ($index ? '+' : '*').'|or|'.self::host($competitor), $competitors, array_keys($competitors)), '-|or|'.self::host($domain)];
        $columns = implode(',', ['Ph', ...array_map(fn ($index) => "P$index", array_keys($competitors)), 'Nq', 'Cp', 'Kd']);
        $rows = [];
        foreach ($this->report('domain_domains', ['domains' => implode('|', $domains), 'database' => $database, 'export_columns' => $columns, 'display_sort' => 'nq_desc'], $limit) as $row) {
            $number = fn (string $column) => is_numeric($row[$column] ?? null) ? $row[$column] + 0 : null;
            $positions = [];
            foreach ($competitors as $competitor) {
                $place = (int) ($row[self::host($competitor)] ?? 0);
                $positions[self::host($competitor)] = $place >= 1 && $place <= 100 ? $place : null;
            }
            $keyword = mb_strtolower(Str::squish($row['Keyword'] ?? ''));
            if ($keyword !== '' && array_filter($positions)) {
                $rows[] = ['keyword' => $keyword, 'volume' => $number('Search Volume') === null ? null : (int) $number('Search Volume'), 'cpc' => $number('CPC'), 'difficulty' => $number('Keyword Difficulty Index') === null ? null : (int) $number('Keyword Difficulty Index'), 'positions' => $positions];
            }
        }

        return $rows;
    }

    /**
     * Authority, links and linking domains of a whole domain.
     *
     * @return array{authority: ?int, backlinks: ?int, referring_domains: ?int}
     */
    public function backlinks(string $domain): array
    {
        $row = $this->report('backlinks_overview', ['target' => self::host($domain), 'target_type' => 'root_domain', 'export_columns' => 'ascore,total,domains_num'], 1)[0] ?? [];
        $number = fn (string $column) => is_numeric($row[$column] ?? null) ? (int) $row[$column] : null;

        return ['authority' => $number('ascore'), 'backlinks' => $number('total'), 'referring_domains' => $number('domains_num')];
    }

    /** The part of the estimated visits, in percent, that comes from searches with the domain's own brand. Counts its strongest keywords. */
    public function brandedShare(string $domain, string $database): float
    {
        $rows = $this->report('domain_organic', ['domain' => self::host($domain), 'database' => $database, 'export_columns' => 'Ph,Tr', 'display_filter' => '+|Br|Eq|3', 'display_sort' => 'tr_desc'], self::BRAND_LINES);

        return min(100, round(array_sum(array_map(fn (array $row) => (float) ($row['Traffic (%)'] ?? 0), $rows)), 2));
    }

    /** API units left on the account. This question is free. */
    public function balance(): int
    {
        $text = str_replace([',', ' '], '', trim($this->request('https://www.semrush.com/users/countapiunits.html', [])->body()));

        return ctype_digit($text) ? (int) $text : throw $this->unreadable();
    }

    /**
     * The Position Tracking campaigns of a project.
     *
     * @return list<array{id: string, url: string, engine: string, device: string, keywords: int}>
     */
    public function campaigns(string $project): array
    {
        $this->open();
        $this->afford(self::PROJECT_COST);
        $answer = $this->request('https://api.semrush.com/management/v1/projects/'.rawurlencode($project).'/tracking/campaigns', [])->json();
        $this->count(self::PROJECT_COST);
        if (! is_array($answer['campaigns'] ?? null)) {
            throw $this->unreadable();
        }

        return array_values(array_map(fn (array $row) => [
            'id' => (string) $row['id'], 'url' => (string) ($row['url'] ?? ''), 'engine' => (string) ($row['engine'] ?? ''), 'device' => (string) ($row['device'] ?? ''), 'keywords' => (int) ($row['keywords_count'] ?? 0),
        ], array_filter($answer['campaigns'], fn ($row) => is_array($row) && filled($row['id'] ?? null))));
    }

    /**
     * Keywords of a campaign with their position on each day. Null means not in the top 100; a day without a readable value is left out.
     *
     * @return list<array{keyword: string, volume: ?int, cpc: ?float, difficulty: null, intent: ?string, url: ?string, days: array<string, ?int>}>
     */
    public function trackedPositions(string $campaign, CarbonInterface $from, CarbonInterface $to, int $limit): array
    {
        $this->open();
        $this->afford(self::PROJECT_COST * $limit);
        $answer = $this->request('https://api.semrush.com/reports/v1/projects/'.rawurlencode($campaign).'/tracking/', [
            'action' => 'report', 'type' => 'tracking_position_organic', 'date_begin' => $from->format('Ymd'), 'date_end' => $to->format('Ymd'), 'display_limit' => $limit, 'display_sort' => 'nq_desc',
        ])->json();
        if (! is_array($answer) || ! is_array($answer['data'] ?? null)) {
            throw $this->unreadable();
        }
        $rows = array_values(array_filter($answer['data'], fn ($row) => is_array($row) && filled($row['Ph'] ?? null) && is_array($row['Dt'] ?? null)));
        if ($answer['data'] !== [] && $rows === []) {
            throw $this->unreadable();
        }
        // The price is given "per keyword", so every line counts as one.
        $this->count(self::PROJECT_COST * max(1, count($rows)));

        return array_map(function (array $row): array {
            $days = [];
            foreach ($row['Dt'] as $day => $places) {
                // No address was asked for, so there is one: that of the campaign.
                $place = is_array($places) ? reset($places) : null;
                if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', (string) $day, $part) && ($place === '-' || is_numeric($place))) {
                    $days["$part[1]-$part[2]-$part[3]"] = is_numeric($place) && $place >= 1 && $place <= 100 ? (int) $place : null;
                }
            }
            ksort($days);
            $pages = is_array($row['Lu'] ?? null) ? $row['Lu'] : [];
            ksort($pages);
            $last = end($pages);
            $page = is_array($last) ? reset($last) : null;
            $intent = is_array($row['In'] ?? null) ? reset($row['In']) : null;

            return ['keyword' => mb_strtolower(Str::squish((string) $row['Ph'])), 'volume' => is_numeric($row['Nq'] ?? null) ? (int) $row['Nq'] : null, 'cpc' => is_numeric($row['Cp'] ?? null) ? (float) $row['Cp'] : null, 'difficulty' => null,
                'intent' => ['c' => 'commercial', 'i' => 'informational', 'n' => 'navigational', 't' => 'transactional'][$intent] ?? null, 'url' => filter_var($page, FILTER_VALIDATE_URL) ?: null, 'days' => $days];
        }, $rows);
    }

    /**
     * @return list<array<string, string>>
     *
     * @throws SemrushException
     */
    private function report(string $type, array $parameters, int $limit): array
    {
        $this->key();
        $this->open();
        $kept = 'semrush:'.hash('sha256', json_encode([$type, $parameters, $limit]));
        if (isset(self::KEEP_DAYS[$type]) && is_array($rows = Cache::get($kept))) {
            return $rows;
        }
        $this->afford(self::COST[$type] * $limit);
        $links = $type === 'backlinks_overview';
        $text = trim($this->request($links ? 'https://api.semrush.com/analytics/v1/' : 'https://api.semrush.com/', ['type' => $type, ...($links ? [] : ['display_limit' => $limit]), ...$parameters])->body());
        if (preg_match('/^ERROR 50\b/', $text)) {
            return [];
        }
        $lines = array_values(array_filter(preg_split('/\R/', $text), fn ($line) => $line !== ''));
        $headers = str_getcsv(array_shift($lines) ?? '', ';', '"', '');
        // A web page instead of figures, or nothing at all.
        if (str_starts_with($text, '<') || count($headers) < 2 || count($headers) !== count(array_unique($headers))) {
            throw $this->unreadable();
        }
        $rows = array_map(fn ($line) => array_combine($headers, array_slice(array_pad(str_getcsv($line, ';', '"', ''), count($headers), ''), 0, count($headers))), $lines);
        $this->count(self::COST[$type] * count($rows));
        if ($rows && isset(self::KEEP_DAYS[$type])) {
            Cache::put($kept, $rows, min(now()->addDays(self::KEEP_DAYS[$type]), now()->addHours(ProviderRetention::settings(ProviderRetention::SEMRUSH)['hours'])));
        }

        return $rows;
    }

    /** Figures are read only while expired ones are really removed. */
    private function open(): void
    {
        if ($reason = $this->blocked()) {
            throw new SemrushException($reason, SemrushException::RETENTION);
        }
    }

    private function afford(int $units): void
    {
        $this->key();
        if ($this->remaining() < $units) {
            throw new SemrushException('The monthly Semrush limit is used up.', SemrushException::OWN_LIMIT);
        }
    }

    /** The key from Connections, or else the one in the server settings. */
    private function key(): string
    {
        return ($this->connection()->credentials['api_key'] ?? null) ?: (config('portal.semrush.key') ?: throw new SemrushException('Semrush is not connected.', SemrushException::MISSING));
    }

    private function connection(): PlatformIntegration
    {
        return $this->integrations->get(PlatformIntegrationProvider::Semrush);
    }

    private function unreadable(): SemrushException
    {
        return new SemrushException('Semrush gave an answer the portal cannot read. Nothing was saved.', SemrushException::INVALID);
    }

    private function failed(SemrushException $exception): SemrushException
    {
        $this->integrations->answered(PlatformIntegrationProvider::Semrush, $exception->getMessage());

        return $exception;
    }

    /** Busy or silent is tried again a few times. "Nothing found" is an answer. */
    private function request(string $url, array $query): Response
    {
        $key = $this->key();
        try {
            $response = OutsideCall::send(fn () => Http::timeout(30)->connectTimeout(10)->get($url, ['key' => $key, ...$query]), reads: true);
        } catch (ConnectionException) {
            // The original message holds the address, and with it the key.
            throw $this->failed(new SemrushException('Semrush could not be reached. Try again later.', SemrushException::TEMPORARY));
        }
        $code = preg_match('/^ERROR (\d+)/', ltrim($response->body()), $match) ? (int) $match[1] : ($response->failed() ? (int) ($response->json('code') ?: $response->status()) : 0);
        if ($code !== 0 && $code !== 50) {
            $problem = $this->problem($code);
            // One refused question says nothing about the connection.
            throw $problem->reason === SemrushException::REFUSED ? $problem : $this->failed($problem);
        }
        $this->integrations->answered(PlatformIntegrationProvider::Semrush, null);

        return $response;
    }

    /** The numbers are from the error lists of the Analytics API and the Projects API. */
    private function problem(int $code): SemrushException
    {
        return match (true) {
            in_array($code, [70, 110, 120, 121, 122, 401, 402], true) => new SemrushException('Semrush does not accept the API key. Enter the right key under Connections.', SemrushException::KEY),
            in_array($code, [130, 133, 135], true) => new SemrushException("The Semrush subscription does not allow this (error $code). It needs a plan with API access, and the Business plan for Position Tracking.", SemrushException::PLAN),
            in_array($code, [132, 403], true) => new SemrushException('The Semrush account has no API units left, or not enough. Add units at Semrush.', SemrushException::UNITS),
            in_array($code, [131, 134], true) => new SemrushException('The Semrush account reached its request limit. Try again later, or ask Semrush for a higher one.', SemrushException::BUSY),
            in_array($code, [429, 445, 446, 447], true) => new SemrushException('Semrush gets too many requests at the moment. Try again later.', SemrushException::BUSY),
            $code >= 500 && $code <= 504 => new SemrushException('Semrush has a problem at the moment. Try again later.', SemrushException::TEMPORARY),
            $code === 512 => new SemrushException('Semrush does not know this project. Check the project ID.'),
            default => new SemrushException("Semrush refused the request (error $code)."),
        };
    }

    private function count(int $units): void
    {
        DB::table('service_usage')->upsert([['service' => 'semrush', 'month' => now()->startOfMonth()->toDateString(), 'units' => $units, 'created_at' => now(), 'updated_at' => now()]], ['service', 'month'], ['units' => DB::raw('service_usage.units + excluded.units'), 'updated_at' => now()]);
    }

    public static function host(string $domain): string
    {
        return preg_replace('/^www\./', '', mb_strtolower((string) (parse_url(str_contains($domain, '://') ? $domain : "https://$domain", PHP_URL_HOST) ?: $domain)));
    }
}
