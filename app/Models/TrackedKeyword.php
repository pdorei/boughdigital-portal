<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrackedKeyword extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function positions(): HasMany
    {
        return $this->hasMany(KeywordPosition::class);
    }

    protected function casts(): array
    {
        return [
            'is_brand' => 'boolean',
            'competitor_positions' => 'array',
            'semrush_fields' => 'array',
            'semrush_at' => 'datetime',
            'from_semrush' => 'boolean',
        ];
    }
}
