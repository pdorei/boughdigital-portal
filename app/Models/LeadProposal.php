<?php

namespace App\Models;

use App\Enums\ProposalStage;
use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeadProposal extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    protected function casts(): array
    {
        return [
            'stage' => ProposalStage::class,
            'content' => 'array',
            'semrush_snapshot' => 'array',
            'website_review' => 'array',
            'is_public' => 'boolean',
            'automatic' => 'boolean',
            'first_viewed_at' => 'datetime',
            'last_viewed_at' => 'datetime',
        ];
    }
}
