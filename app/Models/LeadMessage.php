<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LeadMessage extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function files(): HasMany
    {
        return $this->hasMany(MessageFile::class);
    }

    /** Files that came with the email this line was made from. They stay with the inbox message. */
    public function inboxFiles(): HasMany
    {
        return $this->hasMany(MessageFile::class, 'inbox_message_id', 'inbox_message_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
