<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Policy extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function versions(): HasMany
    {
        return $this->hasMany(PolicyVersion::class);
    }

    public function reads(): HasMany
    {
        return $this->hasMany(PolicyRead::class);
    }

    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'audience' => 'array',
        ];
    }
}
