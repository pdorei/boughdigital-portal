<?php

namespace App\Http\Requests\Upwork;

use App\Services\Upwork\UpworkSearchFilters;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Create or edit an Upwork category. The slug can only be given when
 * creating; on update it is ignored (it never changes).
 */
class UpworkCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-upwork') ?? false;
    }

    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'min:2', 'max:80'],
            'slug' => $creating ? ['nullable', 'string', 'max:60', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'] : ['prohibited'],
            'enabled' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'combined_search' => ['sometimes', 'boolean'],
            'keywords' => [$required, 'array', 'min:1', 'max:25'],
            'keywords.*' => ['string', 'min:2', 'max:100', 'distinct:ignore_case'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'good_fit' => ['sometimes', 'nullable', 'array', 'max:20'],
            'good_fit.*' => ['string', 'max:200'],
            'not_a_fit' => ['sometimes', 'nullable', 'array', 'max:20'],
            'not_a_fit.*' => ['string', 'max:200'],
            'proposal_guidance' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'sample_tags' => ['sometimes', 'nullable', 'array', 'max:20'],
            'sample_tags.*' => ['string', 'max:60'],
            ...UpworkSearchFilters::rules('filters', overrides: true),
        ];
    }

    public function messages(): array
    {
        return [
            'slug.prohibited' => 'The slug cannot be changed after the category is created.',
            'slug.regex' => 'Use lowercase letters, numbers and hyphens only.',
            'keywords.min' => 'Add at least one keyword.',
        ];
    }
}
