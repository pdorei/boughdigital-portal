<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OutreachSend extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'send_date' => 'date',
            'sent_at' => 'datetime',
            'automatic' => 'boolean',
        ];
    }
}
