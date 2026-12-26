<?php

namespace App\Http\Requests\Upwork;

use App\Services\Upwork\UpworkProfileService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Upwork > Profile: the summary and up to 5 proposals that won work.
 */
class UpworkProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-upwork') ?? false;
    }

    public function rules(): array
    {
        return [
            'summary' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'won_proposals' => ['sometimes', 'array', 'max:'.UpworkProfileService::MAX_WON_PROPOSALS],
            'won_proposals.*' => ['array'],
            'won_proposals.*.title' => ['nullable', 'string', 'max:120'],
            'won_proposals.*.category' => ['nullable', 'string', Rule::exists('upwork_categories', 'slug')],
            'won_proposals.*.text' => ['required', 'string', 'min:50', 'max:6000'],
        ];
    }

    public function attributes(): array
    {
        return [
            'won_proposals.*.text' => 'proposal text',
            'won_proposals.*.category' => 'category',
            'won_proposals.*.title' => 'title',
        ];
    }

    public function messages(): array
    {
        return ['won_proposals.max' => 'Add at most :max won proposals.'];
    }
}
