<?php

namespace App\Models;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['workspace_id', 'client_id', 'task_category_id', 'assigned_to', 'created_by', 'title', 'description', 'status', 'source', 'priority', 'due_date', 'estimated_hours', 'metadata', 'task_type', 'visible_to_client'])]
class Task extends Model
{
    use HasFactory;

    public const AUDIT_FIX = 'Audit fix';

    /** Kinds of task beside the ordinary one. */
    public const TYPES = [self::AUDIT_FIX, 'Upload', 'Request'];

    /** The client message this task was made from, for a person who may read it. Filled by linkMessages(). */
    public ?int $messageId = null;

    /** @param iterable<Task> $tasks */
    public static function linkMessages(iterable $tasks, User $user, Workspace $workspace): void
    {
        $ids = collect($tasks)->mapWithKeys(fn (Task $task) => [$task->id => $task->metadata['inbox_message_id'] ?? null])->filter();
        $readable = $ids->isEmpty() ? collect() : InboxMessage::query()->visibleTo($user, $workspace)->whereKey($ids->unique()->values())->pluck('id');
        foreach ($tasks as $task) {
            $id = $ids[$task->id] ?? null;
            $task->messageId = $id && $readable->contains($id) ? (int) $id : null;
        }
    }

    /** Made from a client's message and still without a date. */
    public function needsDate(): bool
    {
        return $this->source === 'inbox' && ! $this->due_date && $this->status !== TaskStatus::Completed;
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(TaskCategory::class, 'task_category_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Restricted users see tasks for their clients plus anything assigned to or created by them.
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user, Workspace $workspace): void
    {
        $query->whereBelongsTo($workspace);
        $role = $user->roleInWorkspace($workspace);
        if (! $user->hasPermission('operations.tasks.view', $workspace)) {
            $query->whereRaw('1=0');

            return;
        }
        if ($role->canAccessAllWorkspaceClients()) {
            return;
        }

        $query->where(fn (Builder $query) => $query
            ->whereIn('tasks.client_id', $user->grantedClients($workspace->id)->select('clients.id'))
            ->orWhere('tasks.assigned_to', $user->id)
            ->orWhere('tasks.created_by', $user->id));
    }

    protected function casts(): array
    {
        return [
            'status' => TaskStatus::class,
            'priority' => TaskPriority::class,
            'due_date' => 'date',
            'visible_to_client' => 'boolean',
            'estimated_hours' => 'decimal:2',
            'metadata' => 'array',
        ];
    }
}
