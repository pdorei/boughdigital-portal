<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WriterProfile extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function teamLeader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'team_leader_id');
    }

    protected function casts(): array
    {
        return [
            'word_rate' => 'decimal:4',
            'preferences' => 'array',
            'onboarding' => 'array',
        ];
    }
}
