<?php

namespace App\Models;

use App\Enums\InboxCategory;
use App\Enums\MessageChannel;
use App\Models\Concerns\BelongsToWorkspace;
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
