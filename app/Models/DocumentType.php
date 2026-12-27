<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentType extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function prompt(): BelongsTo
    {
        return $this->belongsTo(Prompt::class);
    }

    protected function casts(): array
    {
        return [
            'is_required' => 'boolean',
            'verified_at' => 'datetime',
        ];
    }
}
