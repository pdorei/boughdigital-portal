<?php

namespace App\Services\Documents;

use App\Enums\ArticleStage;
use App\Models\Article;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ContentCalendarEntry;
use App\Models\DocumentType;
use App\Models\SiteCrawl;
use App\Models\User;
use App\Services\Audits\SiteCrawlService;
use App\Services\Reporting\PerformanceService;
use App\Support\DocumentBlocks;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Builds a report about one client and period from what the portal has
 * recorded. A section without figures says so. Prices, costs and pay are never
 * read here. The client sees a report only after their Team Leader released it.
 */
class ReportBuilderService
{
    public const AUDIT = 'Technical SEO audit';

    public const SECTIONS = [
        'summary' => 'Summary', 'traffic' => 'Visits and enquiries', 'keywords' => 'Keyword positions', 'movers' => 'Biggest changes', 'opportunities' => 'Keywords close to the top', 'pages' => 'Pages people visit', 'content' => 'Published content', 'planned' => 'Coming up',
        'audit_overview' => 'Website overview', 'audit_issues' => 'What we found', 'audit_changes' => 'Changes since the last crawl', 'audit_competitors' => 'Next to competitors', 'audit_plan' => 'Order of work', 'audit_method' => 'How we checked', 'next' => 'Next steps',
    ];

    public const TYPES = [
        'performance' => ['label' => 'Performance report', 'sections' => ['summary', 'traffic', 'keywords', 'movers', 'pages', 'content', 'planned', 'next']],
        'keywords' => ['label' => 'Keyword report', 'sections' => ['summary', 'keywords', 'movers', 'opportunities', 'next']],
        'content' => ['label' => 'Content report', 'sections' => ['summary', 'content', 'pages', 'planned', 'next']],
        'audit' => ['label' => self::AUDIT, 'sections' => ['summary', 'audit_overview', 'audit_issues', 'audit_changes', 'audit_competitors', 'audit_plan', 'audit_method', 'next']],
    ];

    /** Figures are read this far back. */
    public const MONTHS_BACK = 12;

    private const EXAMPLES = 10;

    private const PLANNED_DAYS = 45;

    private const METRICS = ['visits' => 'Visits', 'clicks' => 'Clicks from Google', 'impressions' => 'Times shown in Google', 'enquiries' => 'Enquiries'];

    /** @var list<string> sections that had nothing to show */
    private array $empty = [];

    private ?array $dashboard = null;

    public function __construct(private PerformanceService $performance, private SiteCrawlService $crawls, private DocumentService $documents) {}

    public function options(Client $client, User $user): array
    {
        $this->authorize($client, $user);

        return [
            'types' => array_map(fn (string $value, array $type) => ['value' => $value, ...$type], array_keys(self::TYPES), self::TYPES),
            'sections' => array_map(fn (string $value, string $label) => compact('value', 'label'), array_keys(self::SECTIONS), self::SECTIONS),
            'crawls' => SiteCrawl::query()->whereBelongsTo($client)->whereNull('client_competitor_id')->where('status', 'done')->orderByDesc('crawled_on')->orderByDesc('id')->get()->map(fn (SiteCrawl $crawl) => ['value' => $crawl->id, 'label' => $crawl->crawled_on->format('j F Y')." ($crawl->pages addresses)"]),
            'can' => ['save' => $user->can('create', [ClientDocument::class, $client]), 'share' => $user->hasPermission('operations.documents.update', $client->workspace_id)],
        ];
    }

    /**
     * @param  array{type: string, sections: list<string>, from: string, to: string, title?: ?string, summary?: ?string, next?: ?string, crawl_id?: ?int}  $options
     * @return array{title: string, blocks: list<array>, empty: list<string>}
     */
    public function preview(Client $client, User $user, array $options): array
    {
        [$title, $document] = $this->build($client, $user, $options);

        return ['title' => $title, 'blocks' => $document->toArray(), 'empty' => array_map(fn (string $section) => self::SECTIONS[$section], $this->empty)];
    }

    /** Saves the report as a document of the client. Showing it to the client is a request to their Team Leader. */
    public function save(Client $client, User $user, array $options, string $format, bool $share = false): ClientDocument
    {
        [$title, $blocks] = $this->build($client, $user, $options);
        $audit = $options['type'] === 'audit';
        $type = $audit ? DocumentType::query()->firstOrCreate(['workspace_id' => $client->workspace_id, 'name' => self::AUDIT]) : null;
        $document = $this->documents->make($client, $user, $blocks, $title, $format, $audit ? $client->folderOr('technical', 'reports') : $client->folderOr('reports'), $type, self::TYPES[$options['type']]['label']);

        return $share ? $this->documents->classify($document, $user, ['visible_to_client' => true]) : $document;
    }

    /** @return array{string, DocumentBlocks} */
    private function build(Client $client, User $user, array $options): array
    {
        $this->authorize($client, $user);
        $this->empty = [];
        $this->dashboard = null;
        $from = CarbonImmutable::parse($options['from'])->startOfDay();
        $to = CarbonImmutable::parse($options['to'])->startOfDay();
        $sections = array_values(array_intersect(array_keys(self::SECTIONS), $options['sections']));
        $crawl = null;
        if (array_filter($sections, fn (string $section) => str_starts_with($section, 'audit_'))) {
            $crawl = empty($options['crawl_id']) ? $this->crawls->latest($client) : SiteCrawl::query()->whereBelongsTo($client)->whereNull('client_competitor_id')->where('status', 'done')->find($options['crawl_id']);
            if (! $crawl) {
                throw ValidationException::withMessages(['crawl_id' => empty($options['crawl_id']) ? 'Upload a crawl under Website audit first.' : 'Choose a crawl of this client that was read.']);
            }
        }
        $audit = $crawl ? $this->crawls->show($crawl) : null;
        $when = $options['type'] === 'audit' ? $crawl?->crawled_on->format('j F Y') ?? $to->format('j F Y') : $from->format('j F Y').' to '.$to->format('j F Y');
        $title = trim((string) ($options['title'] ?? '')) ?: self::TYPES[$options['type']]['label'].": $client->name";
        $document = (new DocumentBlocks)->text($client->name.', '.$when);
        foreach ($sections as $section) {
            $part = match ($section) {
                'summary', 'next' => filled($options[$section] ?? null) ? (new DocumentBlocks)->marked($options[$section]) : null,
                'traffic' => $this->traffic($client, $from, $to), 'keywords' => $this->keywords($client, $from, $to), 'movers' => $this->movers($client, $from, $to), 'opportunities' => $this->opportunities($client),
                'pages' => $this->pages($client, $from, $to), 'content' => $this->content($client, $from, $to), 'planned' => $this->planned($client, $to),
                'audit_overview' => $this->auditOverview($audit), 'audit_issues' => $this->auditIssues($crawl, $audit), 'audit_changes' => $this->auditChanges($audit), 'audit_competitors' => $this->auditCompetitors($audit),
                'audit_plan' => $this->auditPlan($audit), 'audit_method' => $this->auditMethod($audit),
            };
            if (! $part) {
                $this->empty[] = $section;
            }
            // A text nobody wrote is left out. A section without figures says so.
            if ($part || ! in_array($section, ['summary', 'next'], true)) {
                $document->heading(self::SECTIONS[$section])->add($part ?? (new DocumentBlocks)->text('There are no figures for this section yet.'));
            }
        }

        return [$title, $document];
    }

    private function figures(Client $client): array
    {
        return $this->dashboard ??= $this->performance->dashboard($client);
    }

    private function traffic(Client $client, CarbonImmutable $from, CarbonImmutable $to): ?DocumentBlocks
    {
        $days = $from->diffInDays($to) + 1;
        $metrics = $this->performance->daily($client, $from->subDays((int) $days)->toDateString());
        $sum = function (string $metric, CarbonImmutable $start, CarbonImmutable $end) use ($metrics): ?int {
            $rows = collect($metrics[$metric] ?? [])->filter(fn (array $row) => $row['date'] >= $start->toDateString() && $row['date'] <= $end->toDateString());

            return $rows->isEmpty() ? null : (int) $rows->sum('value');
        };
        $rows = [];
        foreach (self::METRICS as $metric => $label) {
            if (($now = $sum($metric, $from, $to)) !== null) {
                $rows[] = [$label, $now, $sum($metric, $from->subDays((int) $days), $from->subDay())];
            }
        }

        return $rows ? (new DocumentBlocks)->table([['Figure', 'This period', 'Period before'], ...$rows])->text('The period before is the same number of days directly before this period. A dash means that no figures are known.') : null;
    }

    /** @return Collection<int, array{keyword: string, volume: ?int, before: ?int, now: ?int}> keywords measured in the period */
    private function positions(Client $client, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        // The position at the end of the period, next to the last one known before it started or the first one in it.
        return $client->trackedKeywords()->where('is_tracked', true)->with(['positions' => fn ($query) => $query->whereBetween('date', [$from->subMonths(2)->toDateString(), $to->toDateString()])->orderBy('date')])->orderByRaw('volume desc nulls last')->orderBy('keyword')->get()
            ->map(function ($keyword) use ($from) {
                $inside = $keyword->positions->filter(fn ($row) => $row->date->toDateString() >= $from->toDateString());
                $start = $keyword->positions->filter(fn ($row) => $row->date->toDateString() < $from->toDateString())->last() ?? $inside->first();

                return $inside->isEmpty() ? null : ['keyword' => $keyword->keyword, 'volume' => $keyword->volume, 'before' => $start?->position, 'now' => $inside->last()->position];
            })->filter()->values();
    }

    private function keywords(Client $client, CarbonImmutable $from, CarbonImmutable $to): ?DocumentBlocks
    {
        $rows = $this->positions($client, $from, $to);
        if ($rows->isEmpty()) {
            return null;
        }
        $band = fn (string $side, int $low, int $high) => $rows->filter(fn (array $row) => $row[$side] !== null && $row[$side] >= $low && $row[$side] <= $high)->count();
        $bands = ['1 to 3' => [1, 3], '4 to 10' => [4, 10], '11 to 20' => [11, 20], '21 to 100' => [21, 100]];

        return (new DocumentBlocks)->table([['Position in Google', 'Start', 'End'], ...array_map(fn (string $label, array $limits) => [$label, $band('before', ...$limits), $band('now', ...$limits)], array_keys($bands), $bands), ['Not in the first 100', $rows->whereNull('before')->count(), $rows->whereNull('now')->count()]])
            ->heading('Keywords with the most searches', 3)->table([['Keyword', 'Searches a month', 'Start', 'End'], ...$rows->take(20)->map(fn (array $row) => array_values($row))->all()]);
    }

    private function movers(Client $client, CarbonImmutable $from, CarbonImmutable $to): ?DocumentBlocks
    {
        $moved = $this->positions($client, $from, $to)->filter(fn (array $row) => $row['before'] && $row['now'] && $row['before'] !== $row['now'])->map(fn (array $row) => [...$row, 'move' => $row['before'] - $row['now']]);
        $table = fn (Collection $rows) => [['Keyword', 'Start', 'End', 'Places'], ...$rows->take(10)->map(fn (array $row) => [$row['keyword'], $row['before'], $row['now'], ($row['move'] > 0 ? '+' : '').$row['move']])->values()->all()];
        $document = new DocumentBlocks;
        foreach (['Went up' => $moved->where('move', '>', 0)->sortByDesc('move'), 'Went down' => $moved->where('move', '<', 0)->sortBy('move')] as $label => $rows) {
            if ($rows->isNotEmpty()) {
                $document->heading($label, 3)->table($table($rows));
            }
        }

        return $moved->isEmpty() ? null : $document;
    }

    private function opportunities(Client $client): ?DocumentBlocks
    {
        $rows = collect($this->figures($client)['quick_wins'])->take(20);

        return $rows->isEmpty() ? null : (new DocumentBlocks)->text('These keywords stand on position 4 to 20 now. A small step up brings the most visits.')->table([['Keyword', 'Position', 'Searches a month'], ...$rows->map(fn (array $row) => [$row['keyword'], $row['position'], $row['volume']])->all()]);
    }

    private function pages(Client $client, CarbonImmutable $from, CarbonImmutable $to): ?DocumentBlocks
    {
        $rows = DB::table('page_metrics')->where('client_id', $client->id)->whereBetween('date', [$from->toDateString(), $to->toDateString()])->groupBy('page')
            ->selectRaw('page, sum(clicks)::int as clicks, sum(sessions)::int as sessions, sum(conversions)::int as conversions')->orderByRaw('sum(clicks) desc nulls last')->orderByRaw('sum(sessions) desc nulls last')->limit(15)->get();

        return $rows->isEmpty() ? null : (new DocumentBlocks)->table([['Page', 'Clicks', 'Visits', 'Enquiries'], ...$rows->map(fn ($row) => [$row->page, $row->clicks, $row->sessions, $row->conversions])->all()]);
    }

    private function content(Client $client, CarbonImmutable $from, CarbonImmutable $to): ?DocumentBlocks
    {
        $rows = $client->articles()->where('stage', ArticleStage::Published)->where('published_at', '>=', $from)->where('published_at', '<', $to->addDay())->orderBy('published_at')->get(['id', 'title', 'content_type', 'published_at', 'published_url', 'client_id', 'workspace_id']);

        return $rows->isEmpty() ? null : (new DocumentBlocks)->text($rows->count().($rows->count() === 1 ? ' piece was' : ' pieces were').' published in this period.')->table([['Title', 'Type', 'Published', 'Address'], ...$rows->map(fn (Article $row) => [$row->title, $row->content_type?->label(), $row->published_at->format('d/m/Y'), $row->published_url])->all()], false);
    }

    /** Titles and dates only. Notes and angles stay internal. */
    private function planned(Client $client, CarbonImmutable $to): ?DocumentBlocks
    {
        $rows = $client->calendarEntries()->whereNotIn('status', ['cancelled', 'published'])->whereRaw('coalesce(publish_date, due_date) > ? and coalesce(publish_date, due_date) <= ?', [$to->toDateString(), $to->addDays(self::PLANNED_DAYS)->toDateString()])->orderByRaw('coalesce(publish_date, due_date)')->limit(40)->get();

        return $rows->isEmpty() ? null : (new DocumentBlocks)->table([['Title', 'Type', 'Planned for'], ...$rows->map(fn (ContentCalendarEntry $row) => [$row->title, $row->content_type->label(), ($row->publish_date ?? $row->due_date)->format('d/m/Y')])->all()], false);
    }

    private function auditOverview(array $audit): DocumentBlocks
    {
        $names = ['2xx' => 'Open normally', '3xx' => 'Redirect', '4xx' => 'Do not exist or refuse access', '5xx' => 'Give a server error', 'none' => 'Give no answer', 'unknown' => 'Without a status'];
        $rows = array_map(fn (string $status) => [$names[$status] ?? $status, (int) $audit['totals']['statuses'][$status]], array_keys(array_intersect_key([...$names, ...$audit['totals']['statuses']], $audit['totals']['statuses'])));

        return (new DocumentBlocks)->table([['Addresses in the crawl', 'Number'], ['All addresses', $audit['pages']], ['Pages Google may show', $audit['checked']], ...$rows, ['Average words on a page', $audit['average_words']]]);
    }

    private function auditIssues(SiteCrawl $crawl, array $audit): DocumentBlocks
    {
        $found = array_filter($audit['issues'], fn (array $issue) => $issue['count'] > 0);
        $document = new DocumentBlocks;
        if (! $found) {
            return $document->text('None of the rules we could check found a problem.');
        }
        $document->table([['Problem', 'Importance', 'Number'], ...array_map(fn (array $issue) => [$issue['label'], $issue['severity_label'], $issue['count']], $found)]);
        foreach ($found as $issue) {
            $urls = $this->crawls->examples($crawl, $issue['key'], self::EXAMPLES);
            $document->heading("{$issue['label']}: {$issue['count']}", 3)->text($issue['why'])->text("**What to do:** {$issue['fix']}")->list([...$urls, ...$issue['count'] > count($urls) ? ['and '.($issue['count'] - count($urls)).' more'] : []]);
        }

        return $document;
    }

    private function auditChanges(array $audit): ?DocumentBlocks
    {
        if (! $audit['previous']) {
            return null;
        }
        $rows = array_filter($audit['issues'], fn (array $issue) => $issue['before'] !== null && $issue['count'] !== null && ($issue['before'] || $issue['count']));

        return (new DocumentBlocks)->text('Compared with the crawl of '.CarbonImmutable::parse($audit['previous']['crawled_on'])->format('j F Y').": {$audit['previous']['new_pages']} new addresses and {$audit['previous']['gone_pages']} that are gone.")
            ->table([['Problem', 'Before', 'Now', 'Solved', 'New'], ...array_map(fn (array $issue) => [$issue['label'], $issue['before'], $issue['count'], $issue['fixed'], $issue['added']], $rows)]);
    }

    private function auditCompetitors(array $audit): ?DocumentBlocks
    {
        $document = (new DocumentBlocks)->text('Sites differ in size, so this shows the share of all addresses in each crawl.');
        foreach ($audit['competitors'] as $rival) {
            $document->heading($rival['competitor'], 3)->text(CarbonImmutable::parse($rival['crawled_on'])->format('j F Y').', '.number_format($rival['pages']).' addresses.');
            if ($rival['shares']) {
                $document->table([['Problem', 'This site', $rival['competitor']], ...array_map(fn (array $row) => [$row['label'], "{$row['ours']}%", "{$row['theirs']}%"], $rival['shares'])]);
            }
        }

        return $audit['competitors'] ? $document : null;
    }

    private function auditPlan(array $audit): ?DocumentBlocks
    {
        $rows = array_values(array_filter($audit['issues'], fn (array $issue) => $issue['count'] > 0));

        return $rows ? (new DocumentBlocks)->table([['Order', 'Work', 'Importance', 'Addresses'], ...array_map(fn (array $issue, int $index) => [(string) ($index + 1), $issue['fix'], $issue['severity_label'], number_format($issue['count'])], $rows, array_keys($rows))], false) : null;
    }

    private function auditMethod(array $audit): DocumentBlocks
    {
        $missing = array_filter($audit['issues'], fn (array $issue) => $issue['count'] === null);
        $document = (new DocumentBlocks)->text('Every number is counted from a Screaming Frog crawl with fixed rules. Rules about texts only look at pages that open normally and that Google may show. Speed for visitors, links from other sites and content quality are not part of this check.');

        return $missing ? $document->text('Not checked, because the crawl file has no column for it:')->list(array_column($missing, 'label')) : $document;
    }

    private function authorize(Client $client, User $user): void
    {
        abort_unless($user->hasPermission('reporting.performance.view', $client->workspace_id) && $user->can('view', $client), 403);
    }
}
