<?php

namespace App\Models;

use App\Enums\InboxCategory;
use App\Enums\MessageChannel;
use App\Enums\UserRole;
use App\Models\Concerns\BelongsToWorkspace;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class InboxMessage extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function files(): HasMany
    {
        return $this->hasMany(MessageFile::class);
    }

    /** Our answer to a client, wherever it is on its way. There is one per message. */
    public function answer(): HasOne
    {
        return $this->hasOne(OutboxMessage::class)->where('source', 'reply');
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(MessageDecision::class);
    }

    /** One message becomes at most one task. Asked for the workspace, because the reader may not see that task. */
    public function hasTask(): bool
    {
        return DatabaseContext::forWorkspace($this->workspace_id, fn () => Task::query()->where('workspace_id', $this->workspace_id)->where('metadata->inbox_message_id', $this->id)->exists());
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** What this person may read: managers everything, a Team Leader and Sales what is assigned to them. */
    #[Scope]
    protected function visibleTo(Builder $query, User $user, Workspace $workspace): void
    {
        $query->where('workspace_id', $workspace->id);
        if (! $user->hasPermission('inbox.messages.view', $workspace)) {
            $query->whereRaw('1=0');

            return;
        }
        match ($user->roleInWorkspace($workspace)) {
            UserRole::SuperAdmin, UserRole::Admin => null,
            // An old assignment does not outlive access to the client.
            UserRole::TeamLeader => $query->where('assigned_to', $user->id)->where(fn ($q) => $q->whereNull('client_id')->orWhereIn('client_id', $user->grantedClients($workspace->id)->select('clients.id'))),
            default => $query->where('assigned_to', $user->id)->whereNull('client_id'),
        };
    }

    protected function casts(): array
    {
        return [
            'channel' => MessageChannel::class,
            'category' => InboxCategory::class,
            'first_category' => InboxCategory::class,
            'needs_review' => 'boolean',
            'received_at' => 'datetime',
            'media' => 'array',
        ];
    }
}
