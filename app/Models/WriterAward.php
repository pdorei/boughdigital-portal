<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The writer of the month, once an Admin confirmed the proposal. */
class WriterAward extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return ['month' => 'date', 'figures' => 'array'];
    }
}
