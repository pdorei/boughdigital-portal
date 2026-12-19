<?php

namespace App\Http\Resources\Upwork;

use App\Models\UpworkCategory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin UpworkCategory
 */
class UpworkCategoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $jobs = $this->jobs_count ?? null;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'enabled' => $this->enabled,
            'sort_order' => $this->sort_order,
            'combined_search' => $this->combined_search,
            'keywords' => $this->keywordList(),
            'description' => $this->description,
            'good_fit' => $this->good_fit ?? [],
            'not_a_fit' => $this->not_a_fit ?? [],
            'proposal_guidance' => $this->proposal_guidance,
            'sample_tags' => $this->sample_tags ?? [],
            'filters' => $this->filters ?? (object) [],
            'jobs_count' => $jobs,
            'can' => [
                'delete' => $jobs === 0,
            ],
        ];
    }
}
