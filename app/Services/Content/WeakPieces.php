<?php

namespace App\Services\Content;

use App\Enums\ArticleStage;
use App\Models\Article;
use App\Models\Client;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Delivery\PiecePerformance;
use App\Services\Platform\PortalDefaults;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Published pieces that few people see, why that may be, and what to write next for the same client. */
class WeakPieces
{
    private const NEXT_FOR_CLIENTS = 10;

    /** Below this share of people who click, the title in the search results is worth a look. */
    private const LOW_CLICK_SHARE = 0.01;

    public function __construct(private PiecePerformance $performance, private CalendarPlanner $planner) {}

    /** @return array{days: int, views: int, rows: list<array>, not_measured: int, next: list<array>} */
    public function for(Workspace $workspace, User $user): array
    {
        abort_unless($user->hasPermission('delivery.articles.view', $workspace) && $user->hasPermission('reporting.performance.view', $workspace), 403);
        [$days, $least] = [PortalDefaults::get('weak_piece_days'), PortalDefaults::get('weak_piece_views')];
        $pieces = Article::query()->whereBelongsTo($workspace)->whereIn('client_id', Client::query()->visibleTo($user, $workspace)->select('clients.id'))->where('stage', ArticleStage::Published)->whereNotNull('published_url')
            ->where('published_at', '<', now()->subDays($days))->with(['client', 'writer:id,name'])->latest('published_at')->limit(1000)->get();
        $results = $this->performance->forPieces($pieces);
        $measured = DB::table('page_metrics')->whereIn('client_id', $pieces->pluck('client_id')->unique())->whereNotNull('views')->groupBy('client_id')->selectRaw('client_id, min(date)::text as since')->pluck('since', 'client_id');

        // Analytics leaves out a page nobody opened. That is only zero once this client has been measured long enough.
        [$known, $unknown] = $pieces->partition(fn (Article $piece) => isset($measured[$piece->client_id]) && $measured[$piece->client_id] <= now()->subDays($days)->toDateString());
        $weak = $known->filter(fn (Article $piece) => ($results[$piece->id]['views'] ?? 0) < $least)->sortBy(fn (Article $piece) => $results[$piece->id]['views'] ?? 0)->values();

        return [
            'days' => $days, 'views' => $least, 'not_measured' => $unknown->count(),
            'rows' => $weak->take(200)->map(fn (Article $piece) => [
                'id' => $piece->id, 'title' => $piece->title, 'url' => $piece->published_url, 'client' => $piece->client->only(['id', 'name', 'slug']), 'writer' => $piece->writer?->name, 'published_at' => $piece->published_at->toDateString(),
                'views' => $results[$piece->id]['views'] ?? 0, 'counted_from' => max($piece->published_at->toDateString(), $measured[$piece->client_id]), 'reasons' => $this->reasons($piece, $results[$piece->id] ?? []),
            ])->all(),
            'next' => $this->next($weak),
        ];
    }

    /** @return list<array{why: string, do: string}> only what the figures show */
    private function reasons(Article $piece, array $result): array
    {
        $position = $result['best_position'] ?? null;
        [$shown, $clicks] = [$result['impressions'] ?? null, $result['clicks'] ?? null];

        return array_values(array_filter([
            blank($piece->primary_keyword) ? ['why' => 'It has no main keyword.', 'do' => 'Choose one keyword and write the title and headings for it.'] : null,
            filled($piece->primary_keyword) && ($result['keywords'] ?? null) === 0 ? ['why' => 'It is not in the top 100 for its keywords.', 'do' => 'Check that it answers what people search for, and that Google can find the page.'] : null,
            $position > 10 ? ['why' => "Its best position is $position, so it is not on the first page.", 'do' => 'Add what is missing and link to it from related pages.'] : null,
            $shown >= 100 && $clicks !== null && $clicks / $shown < self::LOW_CLICK_SHARE ? ['why' => "It was shown $shown times and clicked $clicks times.", 'do' => 'Write a clearer title and description for the search results.'] : null,
            $piece->word_target && $piece->word_count < $piece->word_target * (1 - PortalDefaults::get('word_tolerance_percent') / 100) ? ['why' => "It has $piece->word_count of the $piece->word_target planned words.", 'do' => 'Complete the parts of the brief that are missing.'] : null,
        ])) ?: [['why' => 'The figures do not show a cause.', 'do' => 'Read it again next to the pages that rank for its keyword.']];
    }

    /** The best keywords still open for the clients with weak pieces, each with the reason the planner gives. */
    private function next(Collection $weak): array
    {
        return $weak->pluck('client')->unique('id')->take(self::NEXT_FOR_CLIENTS)->map(fn (Client $client) => [
            'client' => $client->only(['id', 'name', 'slug']),
            'keywords' => $this->planner->choices($client)->take(3)->map(fn (array $row) => ['keyword' => $row['keyword'], 'volume' => $row['volume'] ?? null, 'position' => $row['position'] ?? null, 'why' => $row['why']])->values()->all(),
        ])->where('keywords', '!=', [])->values()->all();
    }
}
