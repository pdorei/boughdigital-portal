<?php

namespace App\Services\Content;

use App\Enums\ActivityEvent;
use App\Enums\ContentCalendarStatus;
use App\Enums\ContentType;
use App\Enums\SearchIntent;
use App\Models\Article;
use App\Models\Client;
use App\Models\ContentCalendarEntry;
use App\Models\ContentGeneration;
use App\Models\ContentPillar;
use App\Models\TrackedKeyword;
use App\Models\User;
use App\Services\Ai\AiService;
use App\Services\Audit\ActivityLogger;
use App\Services\Clients\ClientReleaseService;
use App\Services\Delivery\ActionPlanService;
use App\Services\Platform\PortalDefaults;
use App\Services\Reporting\PerformanceService;
use App\Support\KeywordList;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Plans next month from the client's keywords, sized to the monthly words.
 * It only ever replaces its own proposals that nobody has touched; what people
 * planned stays and counts towards the month.
 */
class CalendarPlanner
{
    private const MAX_PIECES = 40;

    public function __construct(private PerformanceService $performance, private ActionPlanService $plans, private ContentPillarService $pillars, private ActivityLogger $activity, private ClientReleaseService $releases) {}

    /** What the calendar can be planned from. */
    public function research(Client $client, User $user): array
    {
        abort_unless($user->hasPermission('reporting.performance.view', $client->workspace_id) && $user->can('view', $client), 403);
        $data = $this->performance->dashboard($client);

        return ['keywords' => $data['keywords']->count(), 'updated_at' => $data['updated_at'], 'gap' => $data['gap'], 'can_plan' => $user->can('create', [ContentCalendarEntry::class, $client]), 'ai_available' => app(AiService::class)->isAvailable()];
    }

    /** @return array{month: string, target: int, planned: int, kept: int, removed: int, entries: list<array{title: string, keyword: string, why: string, volume: ?int, due: string}>} */
    public function rebuild(Client $client, User $user, bool $apply): array
    {
        $this->authorize($client, $user);
        if (! $client->monthly_word_allowance) {
            throw ValidationException::withMessages(['client' => 'Enter the words a month on the client first. The plan is sized to them.']);
        }

        return DB::transaction(function () use ($client, $user, $apply) {
            Client::query()->lockForUpdate()->findOrFail($client->id);
            $month = $this->plans->today($client->workspace)->startOfMonth()->addMonth();
            $range = [$month->toDateString(), $month->endOfMonth()->toDateString()];
            $own = $this->untouched($client)->whereBetween('due_date', $range)->get();
            $words = PortalDefaults::get('planned_piece_words');

            // Everything that stays in the month uses up its share of the words.
            [$used, $kept] = $this->occupied($client, $range, $own);
            $room = min(self::MAX_PIECES, (int) max(0, ceil(($client->monthly_word_allowance - $used) / $words)));

            $chosen = $this->candidates($client, $own)->take($room)->values();
            $days = $this->spread($month, $chosen->count());
            $rows = $chosen->map(fn (array $row, int $index) => ['title' => mb_strtoupper(mb_substr($row['keyword'], 0, 1)).mb_substr($row['keyword'], 1), 'keyword' => $row['keyword'], 'why' => $row['why'], 'volume' => $row['volume'], 'intent' => $row['intent'], 'due' => $days[$index]])->all();
            if ($apply) {
                ContentCalendarEntry::query()->whereKey($own->modelKeys())->delete();
                $this->releases->requestPlan($client, $user, array_map(fn (array $row) => $this->add($client, $row, 'planner'), $rows));
                $this->activity->log(ActivityEvent::CalendarPlanned, $client->workspace, $user, $client, ['name' => $client->name, 'month' => $month->format('Y-m'), 'added' => count($rows), 'removed' => $own->count()]);
            }

            return ['month' => $month->format('F Y'), 'target' => $client->monthly_word_allowance, 'planned' => $used + count($rows) * $words, 'kept' => $kept, 'removed' => $own->count(), 'entries' => $rows];
        });
    }

    /** @return array{0: int, 1: int} words and pieces that already have their place in the period */
    private function occupied(Client $client, array $range, Collection $replaced): array
    {
        $words = PortalDefaults::get('planned_piece_words');
        $entries = $client->calendarEntries()->whereBetween('due_date', $range)->where('status', '!=', ContentCalendarStatus::Cancelled)->whereKeyNot($replaced->modelKeys())->with('article:id,word_target')->get();
        $loose = Article::query()->whereBelongsTo($client)->whereNotNull('stage')->whereBetween('due_date', $range)->whereNotIn('id', $client->calendarEntries()->whereNotNull('article_id')->select('article_id'))->get(['id', 'word_target']);

        return [$entries->sum(fn ($entry) => $entry->article?->word_target ?: $words) + $loose->sum(fn ($article) => $article->word_target ?: $words), $entries->count() + $loose->count()];
    }

    /** Keywords worth a new piece: the gaps and near misses first, then everything else that has no piece yet. */
    public function choices(Client $client, bool $forAi = false): Collection
    {
        $own = $this->untouched($client)->get();
        $taken = $this->taken($client, $own);
        $rest = $this->performance->dashboard($client, $forAi)['keywords']->reject(fn ($row) => $row['is_brand'] || $taken->has($row['keyword']) || ($row['position'] && $row['position'] < 4))
            ->sortByDesc(fn ($row) => $row['volume'] ?? 0)->map(fn ($row) => [...$row, 'why' => 'No piece yet']);

        return $this->candidates($client, $own, $forAi)->concat($rest)->unique('keyword')->take(150)->values();
    }

    /** @return list<array{label: string, room: int, start: string}> the coming months and how many pieces still fit */
    public function months(Client $client, int $count, ?int $pieces = null): array
    {
        if (! $pieces && ! $client->monthly_word_allowance) {
            throw ValidationException::withMessages(['pieces' => 'Say how many pieces a month, or enter the words a month on the client.']);
        }
        $first = $this->plans->today($client->workspace)->startOfMonth()->addMonth();

        $months = array_map(function (int $offset) use ($client, $first, $pieces) {
            $month = $first->addMonths($offset);
            $range = [$month->toDateString(), $month->endOfMonth()->toDateString()];
            [$words, $kept] = $this->occupied($client, $range, $this->untouched($client)->whereBetween('due_date', $range)->get());
            $room = $pieces ? $pieces - $kept : (int) ceil(($client->monthly_word_allowance - $words) / PortalDefaults::get('planned_piece_words'));

            return ['label' => $month->format('F Y'), 'room' => min(self::MAX_PIECES, max(0, $room)), 'start' => $month->toDateString()];
        }, range(0, $count - 1));
        if (! array_sum(array_column($months, 'room'))) {
            throw ValidationException::withMessages(['pieces' => ($count === 1 ? "{$months[0]['label']} is" : 'These months are').' already full. Ask for more pieces a month, or plan further ahead.']);
        }

        return $months;
    }

    /**
     * Turns what Claude proposed into rows a person can change. Anything that is
     * not in the supplied keywords, types or months is left out.
     */
    public function proposal(Client $client, array $pieces, Collection $choices, array $months, array $types): array
    {
        $choices = $choices->keyBy('keyword');
        $pillars = $client->contentPillars()->pluck('name')->keyBy(fn ($name) => mb_strtolower($name));
        $seen = $rows = [];
        foreach ($pieces as $piece) {
            $keyword = mb_strtolower(trim((string) ($piece['keyword'] ?? '')));
            $month = (int) ($piece['month'] ?? 0) - 1;
            $title = trim((string) ($piece['title'] ?? ''));
            if ($title === '' || isset($seen[$keyword]) || ! $choices->has($keyword) || ! isset($months[$month]) || count($rows[$month] ?? []) >= $months[$month]['room']) {
                continue;
            }
            $seen[$keyword] = true;
            $pillar = trim((string) ($piece['pillar'] ?? ''));
            $rows[$month][] = [
                'title' => mb_substr($title, 0, 255), 'keyword' => $keyword, 'volume' => $choices[$keyword]['volume'], 'difficulty' => $choices[$keyword]['difficulty'],
                'secondary_keywords' => array_values(array_slice(array_filter(array_unique(array_map(fn ($word) => mb_strtolower(trim((string) $word)), (array) ($piece['secondary_keywords'] ?? []))), fn ($word) => $word !== $keyword && $choices->has($word)), 0, 10)),
                'topic' => mb_substr(trim((string) ($piece['topic'] ?? '')), 0, 120) ?: null, 'pillar' => mb_substr($pillars[mb_strtolower($pillar)] ?? $pillar, 0, 255) ?: null, 'new_pillar' => $pillar !== '' && ! $pillars->has(mb_strtolower($pillar)),
                'intent' => SearchIntent::tryFrom((string) ($piece['intent'] ?? ''))?->value, 'content_type' => in_array($piece['content_type'] ?? null, $types, true) ? $piece['content_type'] : ContentType::Article->value,
                'why' => mb_substr(trim((string) ($piece['why'] ?? '')), 0, 500), 'angle' => mb_substr(trim((string) ($piece['angle'] ?? '')), 0, 2000) ?: null,
            ];
        }
        ksort($rows);

        return array_merge(...array_map(function (int $month) use ($rows, $months) {
            $days = $this->spread(CarbonImmutable::parse($months[$month]['start']), count($rows[$month]));

            return array_map(fn (array $row, int $index) => [...$row, 'due' => $days[$index]], $rows[$month], array_keys($rows[$month]));
        }, array_keys($rows)), ...[[]]);
    }

    /** Saves the plan as the person left it. Topics that are new become pillars now, not before. */
    public function accept(Client $client, User $user, array $pieces, bool $replace, ?int $generation = null): array
    {
        $this->authorize($client, $user);

        return DB::transaction(function () use ($client, $user, $pieces, $replace, $generation) {
            Client::query()->lockForUpdate()->findOrFail($client->id);
            $dates = collect($pieces)->pluck('due')->filter()->map(fn ($date) => CarbonImmutable::parse($date));
            $own = $replace && $dates->isNotEmpty() ? $this->untouched($client)->whereBetween('due_date', [$dates->min()->startOfMonth()->toDateString(), $dates->max()->endOfMonth()->toDateString()])->get() : collect();
            ContentCalendarEntry::query()->whereKey($own->pluck('id'))->delete();
            $taken = $this->taken($client);
            $pillars = $client->contentPillars()->pluck('id', 'name')->mapWithKeys(fn ($id, $name) => [mb_strtolower($name) => $id])->all();
            $mayAddPillars = $user->can('create', [ContentPillar::class, $client]);
            $added = [];
            foreach ($pieces as $piece) {
                $keyword = mb_strtolower(trim((string) $piece['keyword']));
                if ($taken->has($keyword)) {
                    continue;
                }
                $pillar = mb_strtolower(trim((string) ($piece['pillar'] ?? '')));
                if ($pillar !== '' && ! isset($pillars[$pillar]) && $mayAddPillars) {
                    $pillars[$pillar] = $this->pillars->create($client, $user, ['name' => trim($piece['pillar'])])->id;
                }
                $added[] = $this->add($client, $piece, 'ai', $pillars[$pillar] ?? null);
                $taken->put($keyword, true);
                if (filled($piece['topic'] ?? null)) {
                    $client->trackedKeywords()->whereIn('keyword', [$keyword, ...$piece['secondary_keywords'] ?? []])->whereNull('cluster')->update(['cluster' => $piece['topic']]);
                }
            }
            $this->releases->requestPlan($client, $user, $added);
            $added = count($added);
            if ($generation) {
                ContentGeneration::query()->whereBelongsTo($client)->where('kind', 'plan')->whereKey($generation)->update(['result' => ['accepted' => true, 'added' => $added]]);
            }
            $this->activity->log(ActivityEvent::CalendarPlanned, $client->workspace, $user, $client, ['name' => $client->name, 'added' => $added, 'removed' => $own->count(), 'source' => 'ai']);

            return ['added' => $added, 'skipped' => count($pieces) - $added, 'removed' => $own->count()];
        });
    }

    /** Adds chosen keywords as new planned pieces without a date. */
    public function addKeywords(Client $client, User $user, array $ids): int
    {
        $this->authorize($client, $user);

        return DB::transaction(function () use ($client, $user, $ids) {
            Client::query()->lockForUpdate()->findOrFail($client->id);
            $keywords = $client->trackedKeywords()->whereKey($ids)->get();
            if ($keywords->count() !== count(array_unique($ids))) {
                throw ValidationException::withMessages(['keyword_ids' => 'Choose keywords of this client.']);
            }
            $taken = $this->taken($client);
            $new = $keywords->reject(fn (TrackedKeyword $keyword) => $taken->has($keyword->keyword));
            $added = [];
            foreach ($new as $keyword) {
                $added[] = $this->add($client, ['title' => mb_strtoupper(mb_substr($keyword->keyword, 0, 1)).mb_substr($keyword->keyword, 1), 'keyword' => $keyword->keyword, 'intent' => $keyword->intent, 'due' => null], 'person');
            }
            if ($new->isNotEmpty()) {
                $this->releases->requestPlan($client, $user, $added);
                $this->activity->log(ActivityEvent::CalendarPlanned, $client->workspace, $user, $client, ['name' => $client->name, 'added' => $new->count()]);
            }

            return $new->count();
        });
    }

    private function add(Client $client, array $row, string $source, ?int $pillarId = null): int
    {
        $intent = mb_strtolower((string) ($row['intent'] ?? ''));
        $entry = $client->calendarEntries()->make([
            'workspace_id' => $client->workspace_id, 'title' => mb_substr($row['title'], 0, 255), 'target_keyword' => $row['keyword'], 'status' => ContentCalendarStatus::Planned, 'content_type' => $row['content_type'] ?? ContentType::Article,
            'content_pillar_id' => $pillarId, 'secondary_keywords' => KeywordList::clean($row['secondary_keywords'] ?? null), 'topic' => $row['topic'] ?? null, 'angle' => $row['angle'] ?? null,
            'search_intent' => in_array($intent, ['informational', 'commercial', 'transactional', 'navigational'], true) ? $intent : null, 'due_date' => $row['due'],
        ])->forceFill(['source' => $source]);
        $entry->save();

        return $entry->id;
    }

    /** Missing keywords first, then untapped ones, then positions 4 to 20 that a new piece can lift. Most searched first. */
    private function candidates(Client $client, Collection $replaced, bool $forAi = false): Collection
    {
        $taken = $this->taken($client, $replaced);
        $rows = $this->performance->dashboard($client, $forAi)['keywords']->reject(fn ($row) => $row['is_brand'] || $taken->has($row['keyword']));
        $by = fn (Collection $rows, string $why) => $rows->sortByDesc(fn ($row) => $row['volume'] ?? 0)->map(fn ($row) => [...$row, 'why' => $why]);

        return $by($rows->where('gap', 'missing'), 'Every competitor ranks for it')
            ->concat($by($rows->where('gap', 'untapped'), 'Some competitors rank for it'))
            ->concat($by($rows->filter(fn ($row) => $row['position'] >= 4 && $row['position'] <= 20), 'Close to the top'))
            ->unique('keyword')->values();
    }

    /** Keywords that already have a piece or a planned entry. */
    private function taken(Client $client, ?Collection $except = null): Collection
    {
        return $client->calendarEntries()->where('status', '!=', ContentCalendarStatus::Cancelled)->whereKeyNot($except?->modelKeys() ?? [])->whereNotNull('target_keyword')->pluck('target_keyword')
            ->concat($client->articles()->whereNotNull('primary_keyword')->pluck('primary_keyword'))->map(fn ($keyword) => mb_strtolower(trim($keyword)))->flip();
    }

    /** The planner's own entries that are still exactly as it made them. */
    private function untouched(Client $client)
    {
        return $client->calendarEntries()->whereIn('source', ['planner', 'ai'])->where('status', ContentCalendarStatus::Planned)->whereNull('article_id')->whereNull('assigned_writer_id')->whereNull('notes')->whereColumn('updated_at', 'created_at');
    }

    /** @return list<string> weekdays spread evenly over the month */
    private function spread(CarbonImmutable $month, int $count): array
    {
        $days = [];
        for ($day = $month; $day->month === $month->month; $day = $day->addDay()) {
            if ($day->isWeekday()) {
                $days[] = $day->toDateString();
            }
        }

        return array_map(fn (int $index) => $days[(int) floor(($index + 0.5) * count($days) / $count)], $count ? range(0, $count - 1) : []);
    }

    public function authorize(Client $client, User $user): void
    {
        abort_unless($user->can('create', [ContentCalendarEntry::class, $client]) && $user->hasPermission('reporting.performance.view', $client->workspace_id), 403);
    }
}
