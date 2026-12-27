<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\RecordsOrigin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KeywordPosition extends Model
{
    use BelongsToWorkspace, RecordsOrigin;

    protected $guarded = ['id'];

    public function keyword(): BelongsTo
    {
        return $this->belongsTo(TrackedKeyword::class, 'tracked_keyword_id');
    }

    protected function casts(): array
    {
        return [
            'date' => 'date',
        ];
    }
}
