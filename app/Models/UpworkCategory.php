<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A kind of Upwork work we look for (Content, Website, later Mobile, AI
 * Automation...). Its keywords drive the searches; its description and fit
 * lists go to the fit check; its proposal guidance goes to the cover letter.
 * The slug never changes once created. Platform level (no workspace).
 */
#[Fillable([
    'name', 'slug', 'enabled', 'sort_order', 'keywords', 'description', 'good_fit', 'not_a_fit',
    'proposal_guidance', 'sample_tags', 'filters', 'combined_search',
])]
class UpworkCategory extends Model
{
    public function jobs(): HasMany
    {
        return $this->hasMany(UpworkJob::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeEnabled(Builder $query): void
    {
        $query->where('enabled', true);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('sort_order')->orderBy('name');
    }

    /**
     * @return list<string>
     */
    public function keywordList(): array
    {
        return array_values(array_filter(array_map(fn ($keyword) => trim((string) $keyword), $this->keywords ?? []), 'strlen'));
    }

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'combined_search' => 'boolean',
            'sort_order' => 'integer',
            'keywords' => 'array',
            'good_fit' => 'array',
            'not_a_fit' => 'array',
            'sample_tags' => 'array',
            'filters' => 'array',
        ];
    }
}
