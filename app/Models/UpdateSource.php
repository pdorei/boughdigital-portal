<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class UpdateSource extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function items(): HasMany
    {
        return $this->hasMany(NewsItem::class);
    }

    protected function casts(): array
    {
        return ['checked_at' => 'datetime', 'removed_at' => 'datetime', 'seen_urls' => 'array'];
    }
}
