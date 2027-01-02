<?php

namespace App\Services\Tasks;

use App\Enums\ActivityEvent;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Models\Client;
use App\Models\InboxMessage;
use App\Models\Task;
use App\Models\TaskCategory;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Clients\ClientReleaseService;
use App\Services\Notifications\PortalNotifier;
use App\Support\Pagination;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TaskService
{
    private const EDITABLE_FIELDS = ['title', 'description', 'client_id', 'assigned_to', 'status', 'priority', 'due_date', 'estimated_hours', 'visible_to_client', 'task_type', 'task_category_id'];

    public function __construct(private ActivityLogger $activity, private PortalNotifier $notifier, private ClientReleaseService $releases) {}

    public function list(Workspace $workspace, User $user, array $filters = []): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $status = TaskStatus::tryFrom((string) ($filters['status'] ?? ''));
        $priority = TaskPriority::tryFrom((string) ($filters['priority'] ?? ''));
        $assignee = ($filters['assigned_to'] ?? null) === 'me' ? $user->id : ($filters['assigned_to'] ?? null);

        $query = Task::query()
            ->with(['client:id,name,slug', 'assignee:id,name', 'category:id,name,colour'])
            ->whereBelongsTo($workspace)
            ->visibleTo($user, $workspace)
            ->when($search !== '', fn ($query) => $query->whereLike('title', "%{$search}%"))
            ->when($status, fn ($query) => $query->where('status', $status))
            ->when(! $status && filter_var($filters['open'] ?? false, FILTER_VALIDATE_BOOL), fn ($query) => $query->where('status', '!=', TaskStatus::Completed))
            ->when($priority, fn ($query) => $query->where('priority', $priority))
            ->when($assignee, fn ($query) => $query->where('assigned_to', (int) $assignee))
            ->when($filters['client_id'] ?? null, fn ($query, $clientId) => $query->where('client_id', (int) $clientId))
            ->orderByRaw('due_date is null, due_date asc')
            ->orderByDesc('created_at');

        $page = Pagination::paginate($query, $filters);
        Task::linkMessages($page->items(), $user, $workspace);

        return $page;
    }

    /** Active members a task can go to. Only who hands out tasks needs the names of everyone. */
    public function assignees(Workspace $workspace, User $user): array
    {
        if (! array_any(['operations.tasks.create', 'operations.tasks.update'], fn (string $permission) => $user->hasPermission($permission, $workspace))) {
            return [];
        }

        return User::query()->activeIn($workspace)->orderBy('name')->get(['id', 'name'])->map(fn (User $member) => ['value' => $member->id, 'label' => $member->name])->all();
    }

    public function findInWorkspace(Workspace $workspace, int $id): Task
    {
        return Task::query()->whereBelongsTo($workspace)->findOrFail($id);
    }

    /** @param  ?InboxMessage  $message  the client's message this task was made from */
    public function create(Workspace $workspace, User $user, array $data, string $source = 'portal', ?InboxMessage $message = null): Task
    {
        abort_unless($user->can('create', [Task::class, $workspace]), 403);
        if (isset($data['status']) && $data['status'] !== TaskStatus::Backlog->value) {
            abort_unless($user->hasPermission('operations.tasks.change_status', $workspace), 403);
        }
        $this->ensureRelationsBelongTo($workspace, $user, $data);

        $show = ! empty($data['visible_to_client']) && ! empty($data['client_id']);
        $task = Task::query()->create([
            ...Arr::except(Arr::only($data, self::EDITABLE_FIELDS), 'visible_to_client'),
            'workspace_id' => $workspace->id,
            'created_by' => $user->id,
            'status' => $data['status'] ?? TaskStatus::Backlog,
            'priority' => $data['priority'] ?? TaskPriority::Normal,
            'source' => $message ? 'inbox' : 'manual',
            ...$message ? ['metadata' => ['inbox_message_id' => $message->id]] : [],
        ]);

        $this->activity->log(ActivityEvent::TaskCreated, $workspace, $user, $task, [
            'title' => $task->title,
            'assigned_to' => $task->assigned_to,
            'status' => $task->status->value,
        ], $source);
        $this->tellAssignee($task, $user);
        if ($show) {
            $this->releases->request($task->client, $user, 'task', $task->title, $task->id);
            $task->refresh();
        }

        return $task->load(['client:id,name,slug', 'assignee:id,name', 'category:id,name,colour']);
    }

    public function update(Task $task, User $user, array $data, string $source = 'portal'): Task
    {
        if (array_keys($data) !== ['status']) {
            abort_unless($user->can('update', $task), 403);
        }
        if (isset($data['status']) && (array_keys($data) === ['status'] || $data['status'] !== $task->status->value)) {
            abort_unless($user->can('changeStatus', $task), 403);
        }
        $this->ensureRelationsBelongTo($task->workspace, $user, $data);

        $wasShown = (bool) $task->visible_to_client;
        $before = $task->client;
        $task->fill(Arr::only($data, self::EDITABLE_FIELDS));
        // Newly shown, or a different name or client: the Team Leader releases it first. Dates and progress follow by themselves.
        $ask = $task->visible_to_client && $task->client_id && (! $wasShown || $task->isDirty(['title', 'client_id']));
        if ($ask || ! $task->client_id) {
            $task->visible_to_client = false;
        }
        $changes = $task->getDirty();
        $original = collect($task->getRawOriginal())->only(array_keys($changes));
        $task->save();

        $this->logChanges($task, $user, $changes, $original->all(), $source);
        if (array_key_exists('assigned_to', $changes)) {
            $this->tellAssignee($task, $user);
        }
        if ($before && (array_key_exists('client_id', $changes) || ($data['visible_to_client'] ?? null) === false)) {
            $this->releases->withdraw($before, 'task', $task->id);
        }
        if ($ask) {
            $this->releases->request($task->load('client')->client, $user, 'task', $task->title, $task->id);
            $task->refresh();
        }
        Task::linkMessages([$task], $user, $task->workspace);

        return $task->load(['client:id,name,slug', 'assignee:id,name', 'category:id,name,colour']);
    }

    private function tellAssignee(Task $task, User $user): void
    {
        if ($task->assigned_to && $task->assigned_to !== $user->id) {
            $this->notifier->send($task->workspace_id, [$task->assigned_to], 'task.assigned', "New task: \"{$task->title}\".".($task->needsDate() ? ' It has no due date yet. Set one.' : ''), $task->needsDate() ? "tasks?task=$task->id" : 'tasks', "$task->id:$task->assigned_to:{$task->updated_at->timestamp}");
        }
    }

    public function changeStatus(Task $task, User $user, TaskStatus $status, string $source = 'portal'): Task
    {
        return $this->update($task, $user, ['status' => $status], $source);
    }

    public function delete(Task $task, User $user, string $source = 'portal'): void
    {
        abort_unless($user->can('delete', $task), 403);
        if (DB::table('time_entries')->where('task_id', $task->id)->exists()) {
            throw ValidationException::withMessages([
                'task' => 'This task has logged time and cannot be deleted. Mark it completed instead.',
            ]);
        }

        DB::transaction(function () use ($task, $user, $source): void {
            $this->activity->log(ActivityEvent::TaskDeleted, $task->workspace, $user, $task, ['title' => $task->title], $source);

            $task->delete();
        });
    }

    /**
     * IDs arrive from the browser or an API client, so a task may only point
     * at clients the actor can see and at active members of the same workspace.
     */
    private function ensureRelationsBelongTo(Workspace $workspace, User $user, array $data): void
    {
        if (filled($data['client_id'] ?? null)) {
            $clientVisible = Client::query()
                ->whereBelongsTo($workspace)
                ->visibleTo($user, $workspace)
                ->whereKey($data['client_id'])
                ->exists();

            if (! $clientVisible) {
                throw ValidationException::withMessages(['client_id' => 'Choose a client from this workspace.']);
            }
        }

        if (filled($data['task_category_id'] ?? null) && ! TaskCategory::query()->whereBelongsTo($workspace)->whereKey($data['task_category_id'])->exists()) {
            throw ValidationException::withMessages(['task_category_id' => 'Choose a category of this workspace.']);
        }

        if (filled($data['assigned_to'] ?? null)) {
            $assignable = User::query()
                ->activeIn($workspace)
                ->whereKey($data['assigned_to'])
                ->exists();

            if (! $assignable) {
                throw ValidationException::withMessages(['assigned_to' => 'Tasks can only be assigned to active members of this workspace.']);
            }
        }
    }

    private function logChanges(Task $task, User $user, array $changes, array $original, string $source): void
    {
        $details = ['title' => $task->title];

        if (array_key_exists('assigned_to', $changes)) {
            $this->activity->log(ActivityEvent::TaskAssigned, $task->workspace, $user, $task, [
                ...$details,
                'from' => $original['assigned_to'] ?? null,
                'to' => $task->assigned_to,
            ], $source);
        }

        if (array_key_exists('status', $changes)) {
            $this->activity->log(ActivityEvent::TaskStatusChanged, $task->workspace, $user, $task, [
                ...$details,
                'from' => $original['status'] ?? null,
                'to' => $task->status->value,
            ], $source);
        }

        $otherChanges = array_diff(array_keys($changes), ['assigned_to', 'status', 'updated_at']);

        if ($otherChanges !== []) {
            $this->activity->log(ActivityEvent::TaskUpdated, $task->workspace, $user, $task, [
                ...$details,
                'fields' => array_values($otherChanges),
            ], $source);
        }
    }
}
