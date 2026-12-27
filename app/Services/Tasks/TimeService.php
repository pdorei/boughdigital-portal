<?php

namespace App\Services\Tasks;

use App\Enums\ActivityEvent;
use App\Models\Client;
use App\Models\Task;
use App\Models\TaskCategory;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\DateTime\DateTimePreferenceService;
use App\Support\Pagination;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Hours on tasks, by kind of work. Everyone logs their own hours on a task they may open; people who manage tasks see
 * the hours of others. There are no rates or amounts here: a retainer is measured in words a month.
 */
class TimeService
{
    /** Months in the totals. */
    private const MONTHS = 6;

    public function __construct(private ActivityLogger $activity, private DateTimePreferenceService $dates) {}

    public static function fieldRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return ['hours' => [$required, 'numeric', 'min:0.05', 'max:24'], 'worked_on' => [$required, 'date_format:Y-m-d'], 'notes' => ['nullable', 'string', 'max:1000']];
    }

    public function list(Workspace $workspace, User $user, array $filters = []): LengthAwarePaginator
    {
        return Pagination::paginate($this->visible($workspace, $user)
            ->when($filters['task_id'] ?? null, fn (Builder $query, $id) => $query->where('task_id', (int) $id))
            ->when($filters['client_id'] ?? null, fn (Builder $query, $id) => $query->whereHas('task', fn ($task) => $task->where('client_id', (int) $id)))
            ->when(filter_var($filters['mine'] ?? false, FILTER_VALIDATE_BOOL), fn (Builder $query) => $query->where('user_id', $user->id))
            ->when($this->month($filters['month'] ?? null), fn (Builder $query, CarbonImmutable $month) => $query->whereBetween('worked_on', [$month->toDateString(), $month->endOfMonth()->toDateString()]))
            ->with(['user:id,name', 'task:id,workspace_id,title,client_id,task_category_id,assigned_to,created_by', 'task.client:id,name', 'task.category:id,name,colour'])->orderByDesc('worked_on')->orderByDesc('id'), $filters);
    }

    public function log(Task $task, User $user, array $data, string $source = 'portal'): TimeEntry
    {
        abort_unless($user->can('view', $task), 403);
        $this->checkDay($task->workspace, $user, $data);
        $entry = TimeEntry::query()->create([...Arr::only($data, ['hours', 'worked_on', 'notes']), 'workspace_id' => $task->workspace_id, 'task_id' => $task->id, 'user_id' => $user->id]);
        $this->record(ActivityEvent::TimeLogged, $entry->setRelation('task', $task), $user, $source);

        return $entry;
    }

    public function find(Workspace $workspace, User $user, int $id): TimeEntry
    {
        return $this->visible($workspace, $user)->with(['task', 'user:id,name'])->findOrFail($id);
    }

    public function update(TimeEntry $entry, User $user, array $data): TimeEntry
    {
        abort_unless($this->mayChange($entry, $user), 403);
        $this->checkDay($entry->workspace, $user, $data + ['hours' => $entry->hours, 'worked_on' => $entry->worked_on->toDateString()], $entry);
        $entry->fill(Arr::only($data, ['hours', 'worked_on', 'notes']))->save();
        $this->record(ActivityEvent::TimeChanged, $entry, $user);

        return $entry;
    }

    public function delete(TimeEntry $entry, User $user): void
    {
        abort_unless($this->mayChange($entry, $user), 403);
        $entry->delete();
        $this->record(ActivityEvent::TimeDeleted, $entry, $user);
    }

    /** Only the person who worked the hours changes them. */
    public function mayChange(TimeEntry $entry, User $user): bool
    {
        return $entry->user_id === $user->id && $user->can('view', $entry->task);
    }

    /** Hours of one month by client, kind of work and person, and the months before it. */
    public function totals(Workspace $workspace, User $user, ?string $month = null, ?int $clientId = null): array
    {
        $month = $this->month($month) ?? CarbonImmutable::now($this->timezone($workspace))->startOfMonth();
        $first = $month->subMonths(self::MONTHS - 1);
        $rows = $this->visible($workspace, $user)->join('tasks', 'tasks.id', '=', 'time_entries.task_id')
            ->when($clientId, fn (Builder $query) => $query->where('tasks.client_id', $clientId))
            ->whereBetween('worked_on', [$first->toDateString(), $month->endOfMonth()->toDateString()])
            ->toBase()->selectRaw("to_char(worked_on, 'YYYY-MM') as month, tasks.client_id, tasks.task_category_id, time_entries.user_id, sum(hours) as hours")
            ->groupByRaw('1, 2, 3, 4')->get();
        $now = $rows->where('month', $month->format('Y-m'));
        $clients = Client::query()->whereIn('id', $now->pluck('client_id')->filter())->pluck('name', 'id');
        $categories = TaskCategory::query()->whereBelongsTo($workspace)->get()->keyBy('id');
        $by = fn (string $field, callable $label) => $now->groupBy(fn ($row) => (string) $row->$field)->map(fn (Collection $group, $id) => [...$label((int) $id), 'hours' => round((float) $group->sum('hours'), 2)])->sortByDesc('hours')->values();

        return [
            'month' => $month->format('Y-m'), 'hours' => round((float) $now->sum('hours'), 2), 'everyone' => $this->seesEveryone($workspace, $user),
            'clients' => $by('client_id', fn (int $id) => ['label' => $id ? $clients[$id] ?? 'Another client' : 'No client']),
            'categories' => $by('task_category_id', fn (int $id) => ['label' => $categories[$id]->name ?? 'No category', 'colour' => $categories[$id]->colour ?? null]),
            'people' => $this->seesEveryone($workspace, $user) ? $by('user_id', fn (int $id) => ['label' => User::query()->whereKey($id)->value('name')]) : [],
            'months' => array_map(fn (int $offset) => ['month' => $key = $first->addMonths($offset)->format('Y-m'), 'hours' => round((float) $rows->where('month', $key)->sum('hours'), 2)], range(0, self::MONTHS - 1)),
        ];
    }

    public function categories(Workspace $workspace, User $user): Collection
    {
        abort_unless($user->hasPermission('operations.tasks.view', $workspace), 403);

        return TaskCategory::query()->whereBelongsTo($workspace)->orderBy('name')->get(['id', 'name', 'colour']);
    }

    public function saveCategory(Workspace $workspace, User $user, array $data, ?int $id = null): TaskCategory
    {
        abort_unless($user->hasPermission('workspace.settings.update', $workspace), 403);
        $category = $id ? TaskCategory::query()->whereBelongsTo($workspace)->findOrFail($id) : new TaskCategory(['workspace_id' => $workspace->id]);
        if (TaskCategory::query()->whereBelongsTo($workspace)->whereRaw('lower(name) = ?', [mb_strtolower($data['name'])])->when($id, fn ($query) => $query->whereKeyNot($id))->exists()) {
            throw ValidationException::withMessages(['name' => 'There is already a category with this name.']);
        }
        $category->fill(Arr::only($data, ['name', 'colour']))->save();
        $this->activity->log(ActivityEvent::TaskCategoryChanged, $workspace, $user, $category, ['name' => $category->name]);

        return $category;
    }

    public function deleteCategory(Workspace $workspace, User $user, int $id): void
    {
        abort_unless($user->hasPermission('workspace.settings.update', $workspace), 403);
        $category = TaskCategory::query()->whereBelongsTo($workspace)->findOrFail($id);
        if (Task::query()->where('task_category_id', $id)->exists()) {
            throw ValidationException::withMessages(['category' => 'Tasks use this category. Give them another one first, or change its name.']);
        }
        $category->delete();
        $this->activity->log(ActivityEvent::TaskCategoryDeleted, $workspace, $user, $category, ['name' => $category->name]);
    }

    public function present(TimeEntry $entry, User $user): array
    {
        return [
            'id' => $entry->id, 'hours' => (float) $entry->hours, 'worked_on' => $entry->worked_on->toDateString(), 'notes' => $entry->notes, 'person' => $entry->user?->name,
            'task_id' => $entry->task_id, 'task' => $entry->task?->title, 'client' => $entry->task?->client?->name, 'category' => $entry->task?->category?->only(['id', 'name', 'colour']),
            'can' => ['update' => $this->mayChange($entry, $user)],
        ];
    }

    private function visible(Workspace $workspace, User $user): Builder
    {
        abort_unless($user->hasPermission('operations.tasks.view', $workspace), 403);

        return TimeEntry::query()->where('time_entries.workspace_id', $workspace->id)->whereIn('time_entries.task_id', Task::query()->visibleTo($user, $workspace)->select('tasks.id'))
            ->when(! $this->seesEveryone($workspace, $user), fn (Builder $query) => $query->where('time_entries.user_id', $user->id));
    }

    private function seesEveryone(Workspace $workspace, User $user): bool
    {
        return $user->hasPermission('operations.tasks.update', $workspace);
    }

    /** Not in the future, and never more than a day has. */
    private function checkDay(Workspace $workspace, User $user, array $data, ?TimeEntry $entry = null): void
    {
        if ($data['worked_on'] > CarbonImmutable::now($this->timezone($workspace))->toDateString()) {
            throw ValidationException::withMessages(['worked_on' => 'Choose today or an earlier day.']);
        }
        $other = (float) TimeEntry::query()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->where('worked_on', $data['worked_on'])->when($entry, fn ($query) => $query->whereKeyNot($entry->id))->sum('hours');
        if ($other + (float) $data['hours'] > 24) {
            throw ValidationException::withMessages(['hours' => "You already logged $other hours on this day. A day has 24."]);
        }
    }

    private function month(?string $month): ?CarbonImmutable
    {
        return $month && preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $month) ? CarbonImmutable::parse("$month-01") : null;
    }

    private function timezone(Workspace $workspace): string
    {
        return $this->dates->workspaceBusinessPreferences($workspace)['timezone'];
    }

    private function record(ActivityEvent $event, TimeEntry $entry, User $user, string $source = 'portal'): void
    {
        $this->activity->log($event, $entry->workspace, $user, $entry->task, ['title' => $entry->task->title, 'hours' => (float) $entry->hours, 'worked_on' => $entry->worked_on->toDateString()], $source);
    }
}
