<?php

namespace App\Services\Clients\Strategy;

use App\Models\Client;
use App\Services\Reporting\PerformanceService;
use App\Services\Retention\ProviderRetention;
use App\Support\DocumentBlocks;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The tables of a content strategy, counted from what the portal has recorded.
 * Nothing is estimated: a table without data is left out and named as missing.
 */
class StrategyFigures
{
    /** @var list<string> */
    private array $missing = [];

    public function __construct(private PerformanceService $performance) {}

    /** @return array{0: DocumentBlocks, 1: list<string>} the tables and what is missing */
    public function build(Client $client, bool $forAi = false): array
    {
        $this->missing = [];
        $data = $this->performance->dashboard($client, $forAi);
        $keywords = collect($data['keywords'])->where('is_brand', false)->map(fn (array $row) => [...$row, 'competitors' => (array) $row['competitors']])->values();
        $own = $this->domain($client->website_url) ?: $client->name;
        $places = $this->places($keywords, $own);
        $blocks = new DocumentBlocks;
        $add = function (string $title, ?array $rows, string $missing) use ($blocks): void {
            count($rows ?? []) > 1 ? $blocks->heading($title, 3)->table($rows) : $this->missing[] = $missing;
        };

        $add('Domains', $forAi && ! ProviderRetention::aiMayReadSemrush() ? null : $this->domains($client), 'Authority, estimated traffic and links of the domains: no Semrush domain figures were read yet.');
        $rows = [['Domain', 'Keywords in the first 100', 'Searches a month of these keywords']];
        foreach ($places as $domain => $ranked) {
            $rows[] = [$domain, $ranked->count(), (int) $ranked->sum('volume')];
        }
        $add('Visibility within the recorded keywords', $places->flatten(1)->isEmpty() ? null : $rows, 'Keyword positions: none are recorded.');
        if ($places->count() < 2) {
            $this->missing[] = 'Positions of competitors: import a keyword file with a column for each competitor domain, or run the gap analysis.';
        }
        [$numbers, $percent] = $this->distribution($places);
        $add('Ranking distribution, number of keywords', $numbers, 'Ranking distribution: no positions are recorded.');
        if ($numbers) {
            $blocks->heading('Ranking distribution, percent of each domain', 3)->table($percent);
        }

        $intents = collect($data['intent'])->reject(fn (array $row) => $row['label'] === 'Not set');
        $total = max(1, $intents->sum('count'));
        $add('Keyword intent', $intents->isEmpty() ? null : [['Intent', 'Keywords', 'Share'], ...$intents->map(fn (array $row) => [$row['label'], $row['count'], round($row['count'] / $total * 100, 1).'%'])->values()->all()], 'Keyword intent: the recorded keywords have none.');

        $urls = collect($data['urls'])->sortByDesc(fn (array $row) => [$row['traffic_share'] ?? -1, $row['keywords']])->take(20);
        $add('Landing pages of the client by keywords', $urls->isEmpty() ? null : [['Page', 'Keywords', 'In the first 10', 'Traffic share', 'Keyword with the most searches'], ...$urls->map(fn (array $row) => [$row['url'], $row['keywords'], $row['top_10'], $row['traffic_share'] === null ? null : $row['traffic_share'].'%', $row['best']])->values()->all()], 'Landing pages by keyword: no addresses are recorded with the keywords.');
        $this->missing[] = 'Landing pages of competitors: the portal does not record them.';
        $visited = collect($data['pages'])->take(20);
        $add('Most visited pages of the client, last 28 days', $visited->isEmpty() ? null : [['Page', 'Clicks', 'Visits', 'Enquiries'], ...$visited->map(fn ($row) => [$row->page, $row->clicks, $row->sessions, $row->conversions])->values()->all()], 'Visits by page: Google Analytics and Search Console gave no figures.');
        $add('Sub-folders of the client', $this->folders($keywords), 'Sub-folders: no addresses are recorded with the keywords.');

        $gap = $this->gap($keywords);
        $add('Keyword gap by number of competitors', $gap[0], 'Keyword gap: no keyword is recorded where a competitor ranks and the client does not.');
        if (count($gap[1]) > 1) {
            $blocks->heading('Largest gaps', 3)->table($gap[1]);
        }
        $wins = collect($data['quick_wins'])->take(20);
        $add('Keywords close to the top', $wins->isEmpty() ? null : [['Keyword', 'Position', 'Searches a month', 'Difficulty'], ...$wins->map(fn (array $row) => [$row['keyword'], $row['position'], $row['volume'], $row['difficulty']])->values()->all()], 'Keywords on position 4 to 20: none.');
        $topics = collect($data['topics'])->take(20);
        $add('Topics', $topics->isEmpty() ? null : [['Topic', 'Keywords', 'Ranking', 'Searches a month'], ...$topics->map(fn (array $row) => [$row['label'], $row['count'], $row['ranked'], $row['volume']])->values()->all()], 'Topics: the keywords are not grouped.');

        return [$blocks, $this->missing];
    }

    /** The newest month of each domain. */
    private function domains(Client $client): ?array
    {
        $rows = DB::table('domain_snapshots')->where('client_id', $client->id)->orderByDesc('month')->get()->unique('domain')->sortByDesc('is_client');
        $traffic = $rows->whereNotNull('traffic')->sum('traffic');

        return $rows->isEmpty() ? null : [['Domain', 'Month', 'Authority', 'Keywords', 'Estimated traffic', 'Share of this traffic', 'Referring domains'], ...$rows->map(fn ($row) => [
            $row->domain, substr($row->month, 0, 7), $row->authority, $row->keywords, $row->traffic, $row->traffic !== null && $traffic ? round($row->traffic / $traffic * 100, 1).'%' : null, $row->referring_domains,
        ])->values()->all()];
    }

    /** @return Collection<string, Collection<int, array{position: int, volume: ?int}>> by domain, the client first */
    private function places(Collection $keywords, string $own): Collection
    {
        $places = [$own => []];
        foreach ($keywords as $row) {
            foreach ([$own => $row['position'], ...$row['competitors']] as $domain => $position) {
                $places[$domain] ??= [];
                if ($position) {
                    $places[$domain][] = ['position' => (int) $position, 'volume' => $row['volume']];
                }
            }
        }

        return collect($places)->map(fn (array $rows) => collect($rows));
    }

    /** Positions 1 to 5, 6 to 10, then steps of ten up to 100. */
    private function distribution(Collection $places): array
    {
        if ($places->flatten(1)->isEmpty()) {
            return [null, null];
        }
        $numbers = $percent = [['Position', ...$places->keys()]];
        foreach ([[1, 5], [6, 10], ...array_map(fn (int $from) => [$from, $from + 9], range(11, 91, 10))] as [$from, $to]) {
            $counts = $places->map(fn (Collection $rows) => $rows->whereBetween('position', [$from, $to])->count());
            $numbers[] = ["$from to $to", ...$counts->values()];
            $percent[] = ["$from to $to", ...$counts->map(fn (int $count, string $domain) => $places[$domain]->isEmpty() ? null : round($count / $places[$domain]->count() * 100, 1).'%')->values()];
        }

        return [$numbers, $percent];
    }

    private function folders(Collection $keywords): ?array
    {
        $rows = $keywords->filter(fn (array $row) => $row['url'] && $row['position'])->groupBy(function (array $row): string {
            $parts = explode('/', trim((string) parse_url($row['url'], PHP_URL_PATH), '/'));

            return count($parts) > 1 ? "/$parts[0]/" : 'Pages directly under the domain';
        })->sortByDesc(fn (Collection $rows) => $rows->count())->take(15);

        return $rows->isEmpty() ? null : [['Sub-folder', 'Keywords', 'In the first 10', 'Searches a month'], ...$rows->map(fn (Collection $rows, string $folder) => [$folder, $rows->count(), $rows->where('position', '<=', 10)->count(), (int) $rows->sum('volume')])->values()->all()];
    }

    /** Keywords where competitors stand in the first 100 and the client does not. */
    private function gap(Collection $keywords): array
    {
        $rows = $keywords->filter(fn (array $row) => ! $row['position'])->map(fn (array $row) => [...$row, 'rivals' => count(array_filter($row['competitors']))])->where('rivals', '>', 0);

        return [
            $rows->isEmpty() ? null : [['Competitors that rank', 'Keywords', 'Searches a month'], ...$rows->groupBy('rivals')->sortKeysDesc()->map(fn (Collection $group, int $rivals) => [(string) $rivals, $group->count(), (int) $group->sum('volume')])->values()->all()],
            [['Keyword', 'Searches a month', 'Difficulty', 'Competitors'], ...$rows->sortByDesc('volume')->take(25)->map(fn (array $row) => [$row['keyword'], $row['volume'], $row['difficulty'], implode(', ', array_keys(array_filter($row['competitors'])))])->values()->all()],
        ];
    }

    private function domain(?string $address): string
    {
        return preg_replace('/^www\./', '', mb_strtolower((string) parse_url(str_contains((string) $address, '://') ? (string) $address : "https://$address", PHP_URL_HOST)));
    }
}
