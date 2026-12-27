<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One time expired data of an outside service was counted (preview) or removed (delete). */
#[Fillable(['provider', 'mode', 'hours', 'counts', 'total', 'error', 'user_id'])]
class RetentionRun extends Model
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return ['counts' => 'array'];
    }
}
