<?php

namespace App\Http\Requests\Upwork;

use App\Services\Upwork\UpworkSearchFilters;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Structured Upwork settings. Sections not sent are left unchanged, and keys
 * this form does not know about are kept by UpworkSettingsService.
 */
class UpworkSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-platform-settings') ?? false;
    }

    public function rules(): array
    {
        $rules = [
            // Automatic checking can only be switched on when the server allows it (UPWORK_AUTOMATIC_CHECKING).
            'automation_enabled' => ['sometimes', 'boolean', ...config('upwork.automatic_checking', false) ? [] : ['declined']],
            'run_interval_minutes' => ['sometimes', 'integer', 'min:'.(int) config('upwork.min_run_interval_minutes', 60), 'max:1440'],
            'apply' => ['sometimes', 'array'],
            'apply.enabled' => ['sometimes', 'boolean'],
            ...UpworkSearchFilters::rules('search'),

            'fit' => ['sometimes', 'array'],
            'fit.min_fixed_budget' => ['sometimes', 'numeric', 'min:0', 'max:1000000'],
            'fit.max_proposals' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'fit.max_job_age_minutes' => ['sometimes', 'integer', 'min:15', 'max:10080'],
            'fit.auto_accept_score' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'fit.review_score' => ['sometimes', 'integer', 'min:0', 'max:100', 'lte:fit.auto_accept_score'],
            'fit.client_rating_rule' => ['sometimes', 'boolean'],
            'fit.min_client_rating' => ['sometimes', 'numeric', 'min:0', 'max:5'],
            'fit.min_client_reviews' => ['sometimes', 'integer', 'min:1', 'max:1000'],

            'bidding' => ['sometimes', 'array'],
            'bidding.hourly_bid_standard' => ['sometimes', 'numeric', 'min:1', 'max:1000'],
            'bidding.hourly_bid_premium' => ['sometimes', 'numeric', 'min:1', 'max:1000', 'gte:bidding.hourly_bid_standard'],
            'bidding.daily_connects_cap' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'bidding.connects_balance' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'bidding.connects_balance_floor' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'bidding.send_delay_min_minutes' => ['sometimes', 'integer', 'min:0', 'max:1440'],
            'bidding.send_delay_max_minutes' => ['sometimes', 'integer', 'min:0', 'max:1440', 'gte:bidding.send_delay_min_minutes'],
            'bidding.proposal_expiry_minutes' => ['sometimes', 'integer', 'min:30', 'max:10080'],

            'leads' => ['sometimes', 'array'],
            'leads.workspace_id' => ['nullable', 'integer', Rule::exists('workspaces', 'id')->where('is_active', true)],

            'prompts' => ['sometimes', 'array'],
            'prompts.fit_check' => ['sometimes', 'string', 'min:20', 'max:20000'],
            'prompts.cover_letter' => ['sometimes', 'string', 'min:20', 'max:20000'],
            'prompts.screening_answers' => ['sometimes', 'string', 'min:20', 'max:20000'],
        ];

        return $rules;
    }

    public function messages(): array
    {
        return ['automation_enabled.declined' => 'Automatic checking is switched off on the server. Use "Check for new jobs" for now.'];
    }

    public function attributes(): array
    {
        return [
            'fit.review_score' => 'review cut-off',
            'automation_enabled' => 'automatic checking',
            'fit.auto_accept_score' => 'auto-accept cut-off',
            'bidding.hourly_bid_premium' => 'premium hourly bid',
            'bidding.send_delay_max_minutes' => 'latest send delay',
            'leads.workspace_id' => 'workspace',
        ];
    }
}
