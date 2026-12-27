<?php

namespace App\Services\Delivery;

use App\Models\Article;
use App\Models\TrackedKeyword;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a published piece brings in: its page's figures and its keywords. A figure that was never measured is null.
 * Enquiries are key events of visits that started on the page, conversions are key events on the page itself. One
 * enquiry can be in both, so they are never added up. It holds no money, so writers and clients may see it.
 */
class PiecePerformance
{
    /**
     * @param  Collection<int, Article>  $articles
     * @return array<int, array{views: ?int, clicks: ?int, impressions: ?int, sessions: ?int, enquiries: ?int, conversions: ?int, months: list<array<string, mixed>>, best_position: ?int, keywords: ?int, top_10: ?int, last_28_days: array{clicks: ?int, sessions: ?int}, updated_at: ?string, since: ?string}>
     */
    public function forPieces(Collection $articles): array
    {
        $live = $articles->filter(fn (Article $article) => filled($article->published_url) && $article->published_at);
        if ($live->isEmpty()) {
            return [];
        }
        $figures = $this->figures($live);
        $keywords = $this->keywords($live);

        return $live->mapWithKeys(function (Article $article) use ($figures, $keywords) {
            $page = $figures[$article->id] ?? null;
            $words = array_unique(array_map(fn ($word) => mb_strtolower(trim((string) $word)), array_filter([$article->primary_keyword, ...$article->secondary_keywords ?? []])));
            $mine = ($keywords[$article->client_id] ?? collect())->filter(fn (TrackedKeyword $keyword) => in_array($keyword->keyword, $words, true) || ($keyword->url && self::path($keyword->url) === self::path($article->published_url)));
            $positions = $mine->map(fn (TrackedKeyword $keyword) => $keyword->positions->last()?->position)->filter();
            $measured = $mine->contains(fn (TrackedKeyword $keyword) => $keyword->positions->isNotEmpty());

            return [$article->id => [
                'views' => $page?->views, 'conversions' => $page?->page_conversions, 'months' => $page->months ?? [],
                'clicks' => $page?->clicks, 'impressions' => $page?->impressions, 'sessions' => $page?->sessions, 'enquiries' => $page?->conversions,
                'best_position' => $positions->min(), 'keywords' => $measured ? $positions->count() : null, 'top_10' => $measured ? $positions->filter(fn ($position) => $position <= 10)->count() : null,
                'last_28_days' => ['clicks' => $page?->recent_clicks, 'sessions' => $page?->recent_sessions],
                'updated_at' => $page?->last_day, 'since' => $article->published_at->toDateString(),
            ]];
        })->all();
    }

    /** @return array<int, object> totals of each page from the day it went live */
    private function figures(Collection $live): array
    {
        $found = [];
        foreach ($live->groupBy('client_id') as $client => $pieces) {
            $pages = $pieces->map(fn (Article $article) => ['id' => $article->id, 'path' => self::path($article->published_url), 'since' => $article->published_at->toDateString()])->values()->toJson();
            // Added up here, because a page has a row for every day. Analytics leaves the last slash as visitors typed it.
            $months = DB::select(<<<'SQL'
                with days as (
                    select p.id as piece, m.*, max(m.date) over (partition by p.id) as newest
                    from jsonb_to_recordset(?::jsonb) as p(id bigint, path text, since date)
                    join page_metrics m on m.client_id = ? and coalesce(nullif(rtrim(m.page, '/'), ''), '/') = p.path and m.date >= p.since
                )
                select piece, to_char(date, 'YYYY-MM') as month, max(newest)::text as newest,
                    sum(clicks) as clicks, sum(impressions) as impressions, sum(sessions) as sessions, sum(conversions) as conversions, sum(views) as views, sum(page_conversions) as page_conversions,
                    sum(position * impressions) filter (where position is not null) as weighted, sum(impressions) filter (where position is not null) as shown,
                    sum(clicks) filter (where date > newest - 28) as recent_clicks, sum(sessions) filter (where date > newest - 28) as recent_sessions
                from days group by piece, month order by piece, month
                SQL, [$pages, $client]);
            foreach (collect($months)->groupBy('piece') as $id => $rows) {
                $whole = fn (mixed $value) => $value === null ? null : (int) $value;
                $sum = fn (string $field) => $rows->whereNotNull($field)->isEmpty() ? null : (int) $rows->sum($field);
                $found[$id] = (object) [...Arr::mapWithKeys(['clicks', 'impressions', 'sessions', 'conversions', 'views', 'page_conversions', 'recent_clicks', 'recent_sessions'], fn ($field) => [$field => $sum($field)]),
                    'months' => $rows->map(fn ($row) => [
                        'month' => $row->month, 'views' => $whole($row->views), 'clicks' => $whole($row->clicks), 'impressions' => $whole($row->impressions), 'sessions' => $whole($row->sessions), 'enquiries' => $whole($row->conversions), 'conversions' => $whole($row->page_conversions),
                        // Weighted by how often the page was shown, as Search Console does it.
                        'position' => (int) $row->shown ? round($row->weighted / $row->shown, 1) : null,
                    ])->values()->all(),
                    'last_day' => $rows->first()->newest];
            }
        }

        return $found;
    }

    /** @return Collection<int, Collection<int, TrackedKeyword>> each with its newest position */
    private function keywords(Collection $live): Collection
    {
        return TrackedKeyword::query()->whereIn('client_id', $live->pluck('client_id')->unique())->with(['positions' => fn ($query) => $query->select(DB::raw('distinct on (tracked_keyword_id) *'))->where('date', '>=', now()->subDays(90))->orderBy('tracked_keyword_id')->orderByDesc('date')])->get()->groupBy('client_id');
    }

    /** The same rule as the stored page figures: the path without address, and without its last slash. */
    public static function path(string $url): string
    {
        return rtrim(parse_url($url, PHP_URL_PATH) ?: '/', '/') ?: '/';
    }
}
