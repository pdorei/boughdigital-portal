<?php

namespace App\Services\Delivery;

use App\Enums\ArticleStage;
use App\Enums\ClientStatus;
use App\Enums\TaskStatus;
use App\Models\Article;
use App\Models\ArticleTransition;
use App\Models\Client;
use App\Models\ContentCalendarEntry;
use App\Models\Task;
use App\Models\TrackedKeyword;
use App\Models\User;
use App\Models\Workspace;
use App\Services\DateTime\DateTimePreferenceService;
use App\Services\Reporting\SatisfactionService;
use App\Services\Reporting\TrafficService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** One dated list of a workspace's pieces, planned entries and tasks. */
class ActionPlanService
{
    public const TABS = ['overdue' => 'Overdue', 'today' => 'Today', 'this_week' => 'This week', 'this_month' => 'This month', 'next_month' => 'Next month', 'later' => 'Later', 'no_date' => 'No due date', 'all' => 'All'];

    /** How far back finished work and changes in rankings are listed. */
    private const LOG_DAYS = 60;

    public function __construct(private DateTimePreferenceService $dates, private SatisfactionService $satisfaction, private TrafficService $traffic) {}

    public function today(Workspace $workspace): CarbonImmutable
    {
        return CarbonImmutable::now($this->dates->workspaceBusinessPreferences($workspace)['timezone'])->startOfDay();
    }

    public function forStaff(Workspace $workspace, User $user, string $tab, ?int $clientId): array
    {
        abort_unless($user->hasPermission('delivery.action_plans.view', $workspace), 403);
        $today = $this->today($workspace);
        $clients = Client::query()->visibleTo($user, $workspace)->where('status', '!=', ClientStatus::Archived)->orderBy('name')->get();
        $selected = $clientId ? $clients->firstWhere('id', $clientId) ?? abort(404) : null;
        $scope = $selected ? collect([$selected]) : $clients;
        $assigns = $user->hasPermission('delivery.workflow.manage', $workspace) && $user->hasPermission('delivery.articles.assign', $workspace);

        // The same permissions the calls behind the actions check again. The clients are already the person's own.
        $dates = array_filter(['piece' => 'delivery.workflow.manage', 'planned' => 'delivery.calendar.update', 'task' => 'operations.tasks.update'], fn (string $permission) => $user->hasPermission($permission, $workspace));

        $rows = $this->rows($scope, $workspace, $user)->concat($this->planningReminders($scope, $today))
            ->map(fn (array $row) => [...$row, 'flag' => $this->flag($row, $today), 'can_assign' => $assigns && ! $row['done'] && $row['kind'] === 'piece', 'can_date' => ! $row['done'] && isset($dates[$row['kind']])])
            // Work without a date comes last.
            ->sortBy(fn (array $row) => [$row['due'] ?? '9999', $row['title']])->values();
        $tab = isset(self::TABS[$tab]) ? $tab : 'this_week';

        return [
            'tabs' => array_map(fn ($key, $label) => ['key' => $key, 'label' => $label, 'count' => $rows->filter(fn ($row) => $this->inTab($row, $key, $today))->count()], array_keys(self::TABS), self::TABS),
            'tab' => $tab, 'rows' => $rows->filter(fn ($row) => $this->inTab($row, $tab, $today))->values(),
            'clients' => $clients->map(fn (Client $client) => ['value' => $client->id, 'label' => $client->name])->values(),
            'client' => $selected ? ['name' => $selected->name, 'words' => $this->words($selected, $today), 'satisfaction' => $user->hasPermission('reporting.satisfaction.view', $workspace) ? $this->satisfaction->score($selected) : null] : null,
        ];
    }

    /** Client-visible work only, in the client's wording, with no owners. */
    public function forClient(Client $client): array
    {
        $today = $this->today($client->workspace);
        $showNames = $client->show_writer_names;
        $rows = $client->articles()->shownToClient()->whereNotNull('due_date')->with($showNames ? ['writer:id,name'] : [])->get()->map(fn (Article $article) => [
            'id' => "article-$article->id", 'due' => $article->due_date->toDateString(), 'title' => $article->title, 'type' => $article->content_type?->label() ?? 'Content', 'status' => $article->stage->clientLabel(),
            'done' => $article->stage->isDone(), ...$showNames ? ['writer' => $article->writer?->name] : [],
        ])->concat($client->tasks()->where('visible_to_client', true)->whereNotNull('due_date')->get()->map(fn (Task $task) => [
            'id' => "task-$task->id", 'due' => $task->due_date->toDateString(), 'title' => $task->title, 'type' => $task->task_type ?? 'Task', 'status' => $task->status === TaskStatus::Completed ? 'Done' : 'Planned', 'done' => $task->status === TaskStatus::Completed,
        ]))->concat($client->calendarEntries()->where('visible_to_client', true)->whereNull('article_id')->whereNotNull('due_date')->whereNotIn('status', ContentCalendarEntry::NOT_PLANNED)->with($showNames ? ['writer:id,name'] : [])->get()->map(fn (ContentCalendarEntry $entry) => [
            'id' => "entry-$entry->id", 'due' => $entry->due_date->toDateString(), 'title' => $entry->title, 'type' => $entry->content_type->label(), 'status' => 'Planned', 'done' => false, ...$showNames ? ['writer' => $entry->writer?->name] : [],
        ]))->map(fn (array $row) => [...$row, 'flag' => $this->flag(['kind' => 'piece', ...$row], $today)])->sortBy('due')->values();

        return [
            'words' => $this->words($client, $today), 'show_owner' => (bool) $showNames,
            'overdue' => $rows->where('flag', 'overdue')->values(),
            'next' => $rows->filter(fn ($row) => ! $row['done'] && $row['due'] >= $today->toDateString())->take(4)->values(),
            'months' => array_map(function (int $offset) use ($rows, $today) {
                $month = $today->startOfMonth()->addMonths($offset);

                return ['label' => $month->format('F Y'), 'rows' => $rows->filter(fn ($row) => str_starts_with($row['due'], $month->format('Y-m')))->values()];
            }, [0, 1, 2]),
        ];
    }

    /** Words the client has approved this month, against the monthly allowance. */
    public function words(Client $client, CarbonImmutable $today): array
    {
        $start = $today->startOfMonth();
        $delivered = $client->articles()->whereIn('stage', ArticleStage::done())->whereBetween('client_approved_at', [$start->utc(), $start->addMonth()->utc()])->sum('word_count');

        return ['delivered' => (int) $delivered, 'expected' => $client->monthly_word_allowance];
    }

    private function rows(Collection $clients, Workspace $workspace, User $user): Collection
    {
        $names = $clients->pluck('name', 'id');
        $ids = $names->keys();
        $rows = collect();
        if ($user->hasPermission('delivery.articles.view', $workspace)) {
            $rows = $rows->concat(Article::query()->whereIn('client_id', $ids)->whereNotNull('stage')->where(fn ($q) => $q->whereNotNull('due_date')->orWhereNotIn('stage', ArticleStage::done()))->with('writer:id,name')->get()->map(fn (Article $article) => [
                'id' => "article-$article->id", 'kind' => 'piece', 'article_id' => $article->id, 'due' => $article->due_date?->toDateString(), 'client' => $names[$article->client_id], 'client_id' => $article->client_id,
                'title' => $article->title, 'type' => $article->content_type?->label() ?? 'Article', 'owner' => $article->writer?->name, 'status' => $article->stage->label(), 'done' => $article->stage->isDone(),
            ]))->concat($this->milestones($names, $workspace));
        }
        if ($user->hasPermission('delivery.calendar.view', $workspace)) {
            $rows = $rows->concat(ContentCalendarEntry::query()->whereIn('client_id', $ids)->whereNull('article_id')->whereNotIn('status', ['cancelled', 'published'])->with('writer:id,name')->get()->map(fn ($entry) => [
                'id' => "entry-$entry->id", 'kind' => 'planned', 'entry_id' => $entry->id, 'owner_id' => $entry->assigned_writer_id, 'due' => $entry->due_date?->toDateString(), 'publish' => $entry->publish_date?->toDateString(), 'client' => $names[$entry->client_id], 'client_id' => $entry->client_id,
                'title' => $entry->title, 'type' => $entry->content_type->label(), 'owner' => $entry->writer?->name, 'status' => 'Planned', 'done' => false,
            ]));
        }
        if ($user->hasPermission('operations.tasks.view', $workspace)) {
            $tasks = Task::query()->whereIn('client_id', $ids)->where(fn ($q) => $q->whereNotNull('due_date')->orWhere('status', '!=', TaskStatus::Completed))->with('assignee:id,name')->get();
            Task::linkMessages($tasks, $user, $workspace);
            $rows = $rows->concat($tasks->map(fn (Task $task) => [
                'id' => "task-$task->id", 'kind' => 'task', 'task_id' => $task->id, 'message_id' => $task->messageId, 'owner_id' => $task->assigned_to, 'due' => $task->due_date?->toDateString(), 'client' => $names[$task->client_id], 'client_id' => $task->client_id,
                'title' => $task->title, 'type' => $task->task_type ?? 'Task', 'owner' => $task->assignee?->name, 'status' => $task->status->label(), 'done' => $task->status === TaskStatus::Completed,
            ]));
            // An audit fix often has no date of its own; it is listed on the day it was finished.
            $rows = $rows->concat(Task::query()->whereIn('client_id', $ids)->whereNull('due_date')->where('task_type', Task::AUDIT_FIX)->where('status', TaskStatus::Completed)->where('updated_at', '>=', now()->subDays(self::LOG_DAYS))->with('assignee:id,name')->get()->map(fn (Task $task) => [
                'id' => "task-$task->id", 'kind' => 'task', 'task_id' => $task->id, 'due' => $this->day($task->updated_at, $workspace), 'client' => $names[$task->client_id], 'client_id' => $task->client_id,
                'title' => $task->title, 'type' => $task->task_type, 'owner' => $task->assignee?->name, 'status' => 'Fixed', 'done' => true,
            ]));
        }

        if ($user->hasPermission('reporting.performance.view', $workspace)) {
            $rows = $rows->concat($this->rankingMoves($names))->concat($this->trafficChanges($names, $this->today($workspace)));
        }

        return $rows;
    }

    /** The day a piece was delivered or went live, apart from the day it was due. */
    private function milestones(Collection $names, Workspace $workspace): Collection
    {
        $stages = [ArticleStage::Delivered->value => 'Delivered', ArticleStage::Published->value => 'Published'];

        return ArticleTransition::query()->whereIn('to_stage', array_keys($stages))->where('created_at', '>=', now()->subDays(self::LOG_DAYS))
            ->whereHas('article', fn ($article) => $article->whereIn('client_id', $names->keys()))->with(['article:id,client_id,title', 'user:id,name'])->get()->map(fn (ArticleTransition $step) => [
                'id' => "step-$step->id", 'kind' => 'event', 'article_id' => $step->article_id, 'due' => $this->day($step->created_at, $workspace), 'client' => $names[$step->article->client_id], 'client_id' => $step->article->client_id,
                'title' => $step->article->title, 'type' => $stages[$step->to_stage->value], 'owner' => $step->user?->name, 'status' => $stages[$step->to_stage->value], 'done' => true,
            ])->toBase();
    }

    private function day(CarbonInterface $moment, Workspace $workspace): string
    {
        return $moment->toImmutable()->setTimezone($this->today($workspace)->getTimezone())->toDateString();
    }

    /** Clients whose visits changed by more than a fifth from one complete week to the next. Nothing is stored. */
    private function trafficChanges(Collection $names, CarbonImmutable $today): Collection
    {
        return $this->traffic->weekly($names->keys(), $today)->filter(fn (array $week) => abs($week['change']) > TrafficService::NOTABLE)->map(fn (array $week, int $id) => [
            'id' => "traffic-$id-{$week['week_end']}", 'kind' => 'traffic', 'due' => $week['week_end'], 'client' => $names[$id], 'client_id' => $id,
            'title' => 'Visits '.($week['change'] > 0 ? 'rose' : 'fell').' by '.abs($week['change']).'% in a week', 'type' => 'Traffic', 'owner' => null, 'status' => number_format($week['visits']).' visits', 'done' => true, 'worse' => $week['change'] < 0,
        ])->values();
    }

    /** Keywords that entered the top 3 or 10, or fell 5 places or more, between one measurement and the next. Nothing is stored. */
    private function rankingMoves(Collection $names): Collection
    {
        $keywords = TrackedKeyword::query()->whereIn('client_id', $names->keys())->with(['positions' => fn ($q) => $q->where('date', '>=', now()->subDays(self::LOG_DAYS))->orderBy('date')])->get();

        return $keywords->flatMap(fn (TrackedKeyword $keyword) => $keyword->positions->sliding(2)->map(function (Collection $pair) use ($keyword, $names) {
            [$before, $now] = $pair->values()->all();
            // Not in the first 100 counts as 101.
            [$from, $to] = [$before->position ?? 101, $now->position ?? 101];
            $text = match (true) {
                $from > 3 && $to <= 3 => 'entered the top 3',
                $from > 10 && $to <= 10 => 'entered the top 10',
                $to - $from >= 5 => $to > 100 ? 'left the top 100' : 'fell '.($to - $from).' places',
                default => null,
            };

            return $text ? [
                'id' => "ranking-$now->id", 'kind' => 'ranking', 'due' => $now->date->toDateString(), 'client' => $names[$keyword->client_id], 'client_id' => $keyword->client_id,
                'title' => "\"{$keyword->keyword}\" $text", 'type' => 'Ranking', 'owner' => null, 'status' => $to > 100 ? 'Not ranked' : "Position $to", 'done' => true, 'worse' => $to > $from,
            ] : null;
        }))->filter()->values();
    }

    /** Active clients with nothing planned for next month, whether they pay by the month or by the piece. */
    private function planningReminders(Collection $clients, CarbonImmutable $today): Collection
    {
        $next = $today->startOfMonth()->addMonth();
        $range = [$next->toDateString(), $next->endOfMonth()->toDateString()];
        $active = $clients->filter(fn (Client $client) => $client->status === ClientStatus::Active);
        $planned = Article::query()->whereIn('client_id', $active->pluck('id'))->whereNotNull('stage')->whereBetween('due_date', $range)->pluck('client_id')
            ->merge(ContentCalendarEntry::query()->whereIn('client_id', $active->pluck('id'))->where('status', '!=', 'cancelled')
                // Without a due date, the publish date says which month the content is for.
                ->where(fn ($q) => $q->whereBetween('due_date', $range)->orWhere(fn ($q) => $q->whereNull('due_date')->whereBetween('publish_date', $range)))->pluck('client_id'))->flip();

        return $active->reject(fn (Client $client) => $planned->has($client->id))->map(fn (Client $client) => [
            'id' => "plan-$client->id", 'kind' => 'reminder', 'due' => $next->toDateString(), 'client' => $client->name, 'client_id' => $client->id, 'client_slug' => $client->slug,
            'title' => 'Task to assign more client content', 'type' => 'Planning', 'owner' => null, 'status' => 'Needs content', 'done' => false,
        ])->values();
    }

    private function inTab(array $row, string $tab, CarbonImmutable $today): bool
    {
        $due = $row['due'];
        if ($due === null) {
            return in_array($tab, ['no_date', 'all'], true);
        }
        $date = $today->toDateString();
        $next = $today->startOfMonth()->addMonth();

        return match ($tab) {
            'overdue' => $due < $date && ! $row['done'],
            'today' => $due === $date,
            'this_week' => $due >= $today->startOfWeek()->toDateString() && $due <= $today->endOfWeek()->toDateString(),
            'this_month' => str_starts_with($due, $today->format('Y-m')),
            'next_month' => str_starts_with($due, $next->format('Y-m')),
            'later' => $due > $next->endOfMonth()->toDateString(),
            'no_date' => false,
            default => true,
        };
    }

    private function flag(array $row, CarbonImmutable $today): ?string
    {
        return match (true) {
            $row['done'], $row['kind'] === 'reminder', $row['due'] === null => null,
            $row['due'] < $today->toDateString() => 'overdue',
            $row['due'] <= $today->addDays(6)->toDateString() => 'due_soon',
            default => null,
        };
    }
}
