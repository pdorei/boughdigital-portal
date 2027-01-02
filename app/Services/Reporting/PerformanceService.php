<?php

namespace App\Services\Reporting;

use App\Enums\ArticleStage;
use App\Enums\IntegrationProvider;
use App\Enums\IntegrationStatus;
use App\Enums\KeywordGap;
use App\Models\Client;
use App\Models\ClientMetric;
use App\Models\ClientSync;
use App\Models\KeywordPosition;
use App\Models\TrackedKeyword;
use App\Models\User;
use App\Services\Delivery\PiecePerformance;
use App\Services\Sales\SpreadsheetReader;
use App\Services\Semrush\SemrushClient;
use App\Services\Semrush\SemrushData;
use App\Support\Tenancy\DatabaseContext;
use DateTimeImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Keyword and content performance, from imported files and from the services a
 * client has connected. A figure that was never supplied is null, not zero.
 */
class PerformanceService
{
    /** Followed keywords after which a client has to choose. */
    public const CLIENT_LIMIT = 200;

    /** Imported figure => the column names it is recognised by. */
    private const METRICS = [
        'visits' => ['visits', 'sessions', 'organic sessions', 'traffic', 'users'], 'clicks' => ['clicks'], 'impressions' => ['impressions'], 'enquiries' => ['enquiries', 'conversions', 'key events', 'leads'],
    ];

    /** What everyone who sees a client's results may see of one piece. */
    private const PIECE = ['views', 'clicks', 'impressions', 'sessions', 'enquiries', 'conversions', 'best_position', 'keywords', 'months'];

    public function __construct(private PiecePerformance $pieces) {}

    /** Shared by staff and the client portal; it holds no internal figures. With $forAi only what Claude may see. */
    public function dashboard(Client $client, bool $forAi = false): array
    {
        $keywords = $client->trackedKeywords()->with(['positions' => fn ($q) => $q->where('date', '>=', now()->subYear()->toDateString())->orderBy('date')])->orderBy('keyword')->get();
        $keywords = $forAi ? SemrushData::forAi($keywords) : $keywords;
        $latest = $keywords->map(fn (TrackedKeyword $keyword) => [
            'id' => $keyword->id, 'keyword' => $keyword->keyword, 'volume' => $keyword->volume, 'difficulty' => $keyword->difficulty, 'intent' => $keyword->intent, 'is_brand' => $keyword->is_brand, 'tracked' => $keyword->is_tracked, 'traffic_share' => $keyword->traffic_share === null ? null : (float) $keyword->traffic_share, 'url' => $keyword->url, 'cpc' => $keyword->cpc === null ? null : (float) $keyword->cpc, 'cluster' => $keyword->cluster, 'competitors' => (object) ($keyword->competitor_positions ?? []), 'gap' => KeywordGap::of($keyword, $keyword->positions->last()?->position)?->value,
            'from_semrush' => $keyword->semrush_at !== null || in_array($keyword->positions->last()?->source, SemrushData::SOURCES, true),
            'position' => $keyword->positions->last()?->position, 'measured' => $keyword->positions->isNotEmpty(),
            'change' => $keyword->positions->count() > 1 && $keyword->positions->last()->position && $keyword->positions[$keyword->positions->count() - 2]->position ? $keyword->positions[$keyword->positions->count() - 2]->position - $keyword->positions->last()->position : null,
            // Only the followed keywords have a chart.
            'history' => ($keyword->is_tracked ? $keyword->positions->take(-60) : collect())->map(fn (KeywordPosition $position) => ['date' => $position->date->toDateString(), 'position' => $position->position])->values(),
        ]);
        $ranked = $latest->whereNotNull('position');
        $share = fn ($rows) => $rows->whereNotNull('traffic_share')->isEmpty() ? null : round((float) $rows->sum('traffic_share'), 1);
        $count = fn (int $from, int $to) => $ranked->filter(fn ($row) => $row['position'] >= $from && $row['position'] <= $to)->count();

        return [
            'has_data' => $latest->where('measured', true)->isNotEmpty(),
            'updated_at' => KeywordPosition::query()->whereIn('tracked_keyword_id', $keywords->modelKeys())->max('date'),
            'totals' => ['tracked' => $latest->where('tracked', true)->count(), 'ranked' => $ranked->count(), 'top_10' => $count(1, 10), 'top_3' => $count(1, 3)],
            'bands' => array_map(fn ($band) => ['label' => "$band[0] to $band[1]", 'count' => $count($band[0], $band[1])], [[1, 3], [4, 10], [11, 20], [21, 50], [51, 100]]),
            'intent' => $latest->groupBy(fn ($row) => $row['intent'] ?: 'Not set')->map(fn ($rows, $intent) => ['label' => $intent, 'count' => $rows->count(), 'traffic_share' => $share($rows)])->sortByDesc('count')->values(),
            'topics' => $latest->whereNotNull('cluster')->groupBy('cluster')->map(fn ($rows, $topic) => ['label' => $topic, 'count' => $rows->count(), 'ranked' => $rows->whereNotNull('position')->count(), 'volume' => (int) $rows->sum('volume'), 'traffic_share' => $share($rows)])->sortByDesc('volume')->take(25)->values(),
            'brand' => ['brand' => $latest->where('is_brand', true)->count(), 'other' => $latest->where('is_brand', false)->count()],
            'quick_wins' => $ranked->filter(fn ($row) => ! $row['is_brand'] && $row['position'] >= 4 && $row['position'] <= 20)->sortByDesc('volume')->take(25)->values(),
            'urls' => $ranked->whereNotNull('url')->groupBy('url')->map(fn ($rows, $url) => ['url' => $url, 'keywords' => $rows->count(), 'top_10' => $rows->where('position', '<=', 10)->count(), 'best' => $rows->sortByDesc('volume')->first()['keyword'], 'traffic_share' => $share($rows)])->sortByDesc('keywords')->take(30)->values(),
            'gap' => $this->gap($latest),
            'keywords' => $latest->values(),
            'content' => $this->content($client, $latest),
            'traffic' => $this->months($client),
            'sources' => $this->sources($client),
            'metrics' => $this->daily($client, now()->subYear()->startOfMonth()->toDateString()),
            'pages' => $this->pages($client),
        ];
    }

    /** @param Collection<int, array> $keywords rows of dashboard() */
    private function content(Client $client, Collection $keywords): Collection
    {
        $articles = $client->articles()->shownToClient()->where('stage', ArticleStage::Published)->latest('published_at')->limit(100)->get(['id', 'client_id', 'title', 'content_type', 'primary_keyword', 'secondary_keywords', 'published_at', 'published_url']);
        $figures = $this->pieces->forPieces($articles);
        $volumes = $keywords->pluck('volume', 'keyword');

        return $articles->map(fn ($article) => [
            'title' => $article->title, 'type' => $article->content_type?->label(), 'published_at' => $article->published_at?->toISOString(), 'url' => $article->published_url,
            'volume' => $volumes[mb_strtolower(trim((string) $article->primary_keyword))] ?? null,
            ...Arr::only($figures[$article->id] ?? [], self::PIECE) + [...array_fill_keys(self::PIECE, null), 'months' => []],
        ]);
    }

    /**
     * The last twelve months. A month without any figure is null, not zero.
     *
     * @return list<array{month: string, visits: ?int, clicks: ?int, enquiries: ?int, estimated_traffic: ?int}>
     */
    private function months(Client $client): array
    {
        $first = now()->startOfMonth()->subMonths(11);
        $rows = $this->daily($client, $first->toDateString())->map(fn ($rows) => $rows->groupBy(fn ($row) => substr($row['date'], 0, 7)));

        return array_map(function (int $back) use ($first, $rows) {
            $month = $first->copy()->addMonths($back)->format('Y-m');
            $sum = fn (string $metric) => isset($rows[$metric][$month]) ? (int) $rows[$metric][$month]->sum('value') : null;

            // An estimate is already a figure for a whole month, so days are not added up.
            return ['month' => $month, 'visits' => $sum('visits'), 'clicks' => $sum('clicks'), 'enquiries' => $sum('enquiries'), 'estimated_traffic' => isset($rows['estimated_traffic'][$month]) ? (int) $rows['estimated_traffic'][$month]->last()['value'] : null];
        }, range(0, 11));
    }

    /** @return Collection<string, Collection<int, array{date: string, value: float}>> by metric */
    public function daily(Client $client, string $from): Collection
    {
        return $client->metrics()->where('date', '>=', $from)->orderBy('date')->get(['date', 'source', 'metric', 'value'])
            // A day can be both imported and read from Google. It counts once, and Google's own figure is used.
            ->sortBy(fn ($row) => $row->date->toDateString().($row->source === 'import' ? 0 : 1))->groupBy('metric')->map(fn ($rows) => $rows->keyBy(fn ($row) => $row->date->toDateString())->map(fn ($row, $date) => ['date' => $date, 'value' => (float) $row->value])->values());
    }

    /**
     * Where the figures come from and when each source last answered. A problem is named here in general words;
     * the reason stays with the connection, for staff.
     *
     * @return list<array{key: string, label: string, state: string, at: ?string}>
     */
    private function sources(Client $client): array
    {
        // A client account may not read connections itself.
        return DatabaseContext::forWorkspace($client->workspace_id, function () use ($client) {
            $links = $client->integrations()->whereIn('provider', [IntegrationProvider::GoogleAnalytics, IntegrationProvider::GoogleSearchConsole])->get()->keyBy(fn ($link) => $link->provider->value);
            $semrush = ClientSync::query()->whereBelongsTo($client)->where('source', 'semrush')->first();
            $rows = array_map(fn (IntegrationProvider $provider) => ['key' => $provider->value, 'label' => $provider->label(), 'state' => match ($links[$provider->value]->status ?? null) {
                IntegrationStatus::Connected => 'connected', IntegrationStatus::Error => 'error', default => 'missing',
            }, 'at' => ($links[$provider->value] ?? null)?->last_used_at?->toISOString()], [IntegrationProvider::GoogleAnalytics, IntegrationProvider::GoogleSearchConsole]);

            return [...$rows, ['key' => 'semrush', 'label' => 'Semrush', 'state' => match (true) {
                ! app(SemrushClient::class)->isConfigured() => 'missing', $semrush?->error !== null => 'error', default => 'connected',
            }, 'at' => $semrush?->synced_at?->toISOString()]];
        });
    }

    /** The pages people found and visited in the last 28 days with figures. */
    private function pages(Client $client): Collection
    {
        $last = DB::table('page_metrics')->where('client_id', $client->id)->max('date');

        return $last ? DB::table('page_metrics')->where('client_id', $client->id)->where('date', '>', Carbon::parse($last)->subDays(28)->toDateString())->groupBy('page')
            ->selectRaw('page, sum(clicks)::int as clicks, sum(impressions)::int as impressions, round(sum(position * impressions) / nullif(sum(impressions), 0), 1)::float as position, max(keywords) as keywords, sum(sessions)::int as sessions, sum(conversions)::int as conversions')
            ->orderByRaw('sum(clicks) desc nulls last')->orderByRaw('sum(sessions) desc nulls last')->limit(50)->get() : collect();
    }

    /**
     * Columns: keyword, position, volume, difficulty, cpc, intent, url, brand, cluster, gap type. A column named
     * after a domain holds that competitor's position. The same date can be imported again. An export of Semrush is
     * marked as such, because its figures may not be kept as long as the client's own.
     */
    public function import(Client $client, User $user, UploadedFile $file, string $date, bool $semrush = false): array
    {
        $this->authorize($client, $user);
        $rows = SpreadsheetReader::rows($file->getRealPath(), $file->getClientOriginalExtension());
        $headers = array_map(fn ($header) => Str::squish(mb_strtolower($header)), array_shift($rows) ?? []);
        $column = fn (string ...$names) => array_find_key($headers, fn ($header) => in_array($header, $names, true));
        $map = ['keyword' => $column('keyword', 'query'), 'position' => $column('position', 'rank'), 'volume' => $column('volume', 'search volume'), 'difficulty' => $column('difficulty', 'kd', 'keyword difficulty'), 'intent' => $column('intent', 'intents'), 'url' => $column('url', 'page', 'landing page'), 'brand' => $column('brand'), 'cpc' => $column('cpc', 'cpc (usd)'), 'cluster' => $column('cluster', 'topic', 'group'), 'gap' => $column('gap type', 'gap')];
        $competitors = array_filter($headers, fn ($header) => preg_match('/^([a-z0-9-]+\.)+[a-z]{2,}$/', $header) === 1);
        if ($map['keyword'] === null) {
            throw ValidationException::withMessages(['file' => 'The file needs a column named Keyword.']);
        }

        return DB::transaction(function () use ($client, $user, $rows, $map, $competitors, $date, $semrush) {
            $saved = $skipped = 0;
            foreach ($rows as $row) {
                $value = fn (string $field) => $map[$field] === null ? null : (($row[$map[$field]] ?? '') === '' ? null : $row[$map[$field]]);
                $keyword = mb_substr(Str::squish(mb_strtolower((string) $value('keyword'))), 0, 200);
                $position = $value('position');
                if ($keyword === '' || ($position !== null && (! ctype_digit($position) || (int) $position < 1 || (int) $position > 100))) {
                    $skipped++;

                    continue;
                }
                $number = fn (string $field, int $max) => is_numeric($value($field)) ? max(0, min($max, (int) $value($field))) : null;
                $tracked = TrackedKeyword::query()->firstOrNew(['client_id' => $client->id, 'keyword' => $keyword], ['workspace_id' => $client->workspace_id, 'created_by' => $user->id]);
                $positions = [];
                foreach ($competitors as $index => $domain) {
                    $place = trim((string) ($row[$index] ?? ''));
                    $positions[$domain] = ctype_digit($place) && (int) $place >= 1 && (int) $place <= 100 ? (int) $place : null;
                }
                $figures = array_filter([
                    'cpc' => is_numeric($value('cpc')) ? min(99999, max(0, round((float) $value('cpc'), 2))) : null, 'cluster' => $value('cluster') ? mb_substr($value('cluster'), 0, 120) : null,
                    'gap_type' => KeywordGap::tryFrom(mb_strtolower((string) $value('gap')))?->value, 'competitor_positions' => $positions ? [...$tracked->competitor_positions ?? [], ...$positions] : null,
                    'volume' => $number('volume', 2_000_000_000), 'difficulty' => $number('difficulty', 100), 'intent' => $value('intent') ? mb_substr($value('intent'), 0, 30) : null, 'url' => filter_var($value('url'), FILTER_VALIDATE_URL) ?: null, 'is_brand' => $map['brand'] === null ? null : in_array(mb_strtolower((string) $value('brand')), ['1', 'yes', 'true', 'y'], true)], fn ($v) => $v !== null);
                $tracked->fill($figures);
                $fields = [...array_keys($figures), ...array_map(fn (string $domain) => "at:$domain", array_keys($positions))];
                if ($semrush && ! $tracked->exists) {
                    $tracked->fill(['from_semrush' => true, 'is_tracked' => false]);
                }
                ($semrush ? SemrushData::received($tracked, [...array_diff($fields, ['cluster', 'is_brand', 'competitor_positions']), ...$tracked->from_semrush ? ['keyword'] : []]) : SemrushData::own($tracked, $fields))->save();
                if ($map['position'] !== null) {
                    KeywordPosition::query()->updateOrCreate(['tracked_keyword_id' => $tracked->id, 'date' => Carbon::parse($date)->toDateString()], ['workspace_id' => $client->workspace_id, 'position' => $position === null ? null : (int) $position, 'source' => $semrush ? SemrushData::FILE : 'import']);
                }
                $saved++;
            }

            return compact('saved', 'skipped');
        });
    }

    /** @param Collection<int, array> $keywords rows of dashboard() */
    private function gap(Collection $keywords): array
    {
        $known = $keywords->whereNotNull('gap');

        return [
            'totals' => array_map(fn (KeywordGap $gap) => ['key' => $gap->value, 'label' => $gap->label(), 'hint' => $gap->hint(), 'count' => $known->where('gap', $gap->value)->count(), 'volume' => (int) $known->where('gap', $gap->value)->sum('volume')], KeywordGap::cases()),
            'rows' => $known->sortByDesc(fn ($row) => $row['volume'] ?? 0)->take(500)->map(fn ($row) => Arr::only($row, ['id', 'keyword', 'position', 'volume', 'difficulty', 'cpc', 'intent', 'cluster', 'gap', 'competitors']))->values(),
            'competitors' => $keywords->flatMap(fn ($row) => array_keys((array) $row['competitors']))->unique()->sort()->values(),
            'clusters' => $known->whereIn('gap', ['missing', 'untapped'])->whereNotNull('cluster')->groupBy('cluster')->map(fn ($rows, $cluster) => ['label' => $cluster, 'count' => $rows->count(), 'volume' => (int) $rows->sum('volume')])->sortByDesc('volume')->take(25)->values(),
        ];
    }

    /**
     * Figures by date, for example visits from an Analytics export. Columns: a date, then one column per figure.
     *
     * @return array{saved: int, skipped: int}
     */
    public function importMetrics(Client $client, User $user, UploadedFile $file): array
    {
        $this->authorize($client, $user);
        $rows = SpreadsheetReader::rows($file->getRealPath(), $file->getClientOriginalExtension());
        $headers = array_map(fn ($header) => Str::squish(mb_strtolower($header)), array_shift($rows) ?? []);
        $date = array_find_key($headers, fn ($header) => in_array($header, ['date', 'day', 'week'], true));
        $names = array_filter(array_map(fn ($header) => array_find_key(self::METRICS, fn ($words) => in_array($header, $words, true)), $headers));
        if ($date === null || ! $names) {
            throw ValidationException::withMessages(['file' => 'The file needs a Date column and at least one of: Visits, Clicks, Impressions, Enquiries.']);
        }

        return DB::transaction(function () use ($client, $user, $rows, $date, $names) {
            $saved = $skipped = 0;
            foreach ($rows as $row) {
                $day = $this->day((string) ($row[$date] ?? ''));
                foreach ($names as $index => $metric) {
                    $value = str_replace(',', '', (string) ($row[$index] ?? ''));
                    if (! $day || ! is_numeric($value) || $value < 0) {
                        $skipped++;

                        continue;
                    }
                    ClientMetric::query()->updateOrCreate(['client_id' => $client->id, 'date' => $day, 'source' => 'import', 'metric' => $metric], ['workspace_id' => $client->workspace_id, 'value' => $value, 'created_by' => $user->id]);
                    $saved++;
                }
            }

            return compact('saved', 'skipped');
        });
    }

    private function day(string $value): ?string
    {
        foreach (['Y-m-d', 'Ymd', 'd/m/Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat("!$format", trim($value));
            if ($date && $date->format($format) === trim($value) && $date <= now()->addDay()) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    public function track(Client $client, User $user, array $data): TrackedKeyword
    {
        $this->authorize($client, $user);

        $keyword = TrackedKeyword::query()->createOrFirst(['client_id' => $client->id, 'keyword' => Str::squish(mb_strtolower($data['keyword']))], ['workspace_id' => $client->workspace_id, 'created_by' => $user->id, ...Arr::only($data, ['volume', 'intent', 'is_brand'])]);
        if (! $keyword->wasRecentlyCreated) {
            SemrushData::own($keyword, [])->fill(['is_tracked' => true])->save();
        }

        return $keyword;
    }

    /** Follow a known keyword or stop following it. Its history stays. */
    public function follow(Client $client, User $user, int $id, bool $follow): void
    {
        $this->authorize($client, $user);
        $client->trackedKeywords()->findOrFail($id)->update(['is_tracked' => $follow]);
    }

    /** Clients choose for themselves which keywords they follow, up to a sensible number. */
    public function chooseAsClient(Client $client, User $user, ?int $id, ?string $keyword, bool $follow): void
    {
        abort_unless($user->hasPermission('portal.keywords.update', $client->workspace_id) && $user->grantedClients($client->workspace_id)->whereKey($client->id)->exists(), 403);
        $word = Str::squish(mb_strtolower((string) $keyword));
        $row = $id ? $client->trackedKeywords()->findOrFail($id) : $client->trackedKeywords()->firstOrNew(['keyword' => $word], ['workspace_id' => $client->workspace_id, 'created_by' => $user->id]);
        if ($follow && ! ($row->exists && $row->is_tracked) && $client->trackedKeywords()->where('is_tracked', true)->count() >= self::CLIENT_LIMIT) {
            throw ValidationException::withMessages(['keyword' => 'You already follow '.self::CLIENT_LIMIT.' keywords. Stop following one first.']);
        }
        $row->fill(['is_tracked' => $follow])->save();
    }

    public function untrack(Client $client, User $user, int $id): void
    {
        $this->authorize($client, $user);
        $client->trackedKeywords()->findOrFail($id)->delete();
    }

    private function authorize(Client $client, User $user): void
    {
        abort_unless($user->hasPermission('reporting.performance.update', $client->workspace_id) && $user->can('view', $client), 403);
    }
}
