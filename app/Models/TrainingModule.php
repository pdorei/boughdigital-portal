<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrainingModule extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function results(): HasMany
    {
        return $this->hasMany(TrainingResult::class);
    }

    protected function casts(): array
    {
        return [
            'narration' => 'array',
            'slides' => 'array',
            'quiz' => 'array',
            'is_published' => 'boolean',
            'verified_at' => 'datetime',
        ];
    }
}
