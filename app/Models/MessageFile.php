<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A file that came with, or was sent with, one message. Always private; served through an authorized download. */
class MessageFile extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    protected $hidden = ['storage_disk', 'storage_path'];

    public function inboxMessage(): BelongsTo
    {
        return $this->belongsTo(InboxMessage::class);
    }

    public function leadMessage(): BelongsTo
    {
        return $this->belongsTo(LeadMessage::class);
    }
}
