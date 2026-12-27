<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CostEntry extends Model
{
    use BelongsToWorkspace;

    public const CATEGORIES = ['tools' => 'Tools', 'team' => 'Team', 'other' => 'Other'];

    protected $guarded = ['id'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    protected function casts(): array
    {
        return ['month' => 'date', 'amount_aud' => 'decimal:2'];
    }
}
