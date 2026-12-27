<?php

namespace App\Models;

use App\Enums\OutboxStatus;
use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OutboxMessage extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function inboxMessage(): BelongsTo
    {
        return $this->belongsTo(InboxMessage::class);
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(OutboxApproval::class);
    }

    protected function casts(): array
    {
        return [
            'status' => OutboxStatus::class,
            'document_ids' => 'array',
            'sent_at' => 'datetime',
        ];
    }
}
