<?php

namespace App\Http\Requests\Content;

use App\Enums\ContentCalendarStatus;
use App\Enums\FunnelStage;
use App\Enums\SearchIntent;
use App\Models\ContentCalendarEntry;
use App\Services\Content\ContentTypeService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CalendarEntryRequest extends FormRequest
{
    public function rules(): array
    {
        $entry = $this->route('entry');
        $workspace = app(TenantContext::class)->workspace();
        $type = $entry ? ContentCalendarEntry::query()->where('workspace_id', $workspace?->id)->find($entry instanceof ContentCalendarEntry ? $entry->id : (int) $entry)?->content_type?->value : null;

        return self::fieldRules($this->isMethod('POST'), $type);
    }

    /**
     * Pillar, article and writer IDs are checked against the client by ContentCalendarService.
     */
    public static function fieldRules(bool $creating, ?string $type = null): array
    {
        return [
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            'target_keyword' => ['nullable', 'string', 'max:255'],
            'secondary_keywords' => ['nullable', 'array', 'list', 'max:20'],
            'secondary_keywords.*' => ['nullable', 'string', 'max:100'],
            'content_pillar_id' => ['nullable', 'integer'],
            'article_id' => ['nullable', 'integer'],
            'assigned_writer_id' => ['nullable', 'integer'],
            'status' => ['sometimes', Rule::enum(ContentCalendarStatus::class)],
            'content_type' => ['sometimes', Rule::in(app(ContentTypeService::class)->keys(app(TenantContext::class)->workspace(), $type))],
            'search_intent' => ['nullable', Rule::enum(SearchIntent::class)],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'publish_date' => ['nullable', 'date_format:Y-m-d'],
            'angle' => ['nullable', 'string', 'max:2000'],
            'topic' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:10000'],
            'persona' => ['nullable', 'string', 'max:200'],
            'funnel_stage' => ['nullable', Rule::enum(FunnelStage::class)],
            'business_goal' => ['nullable', 'string', 'max:300'],
            'search_volume' => ['nullable', 'integer', 'between:0,2000000000'],
            'keyword_difficulty' => ['nullable', 'integer', 'between:0,100'],
            'word_target' => ['nullable', 'integer', 'between:1,100000'],
            'meta_title' => ['nullable', 'string', 'max:200'],
            'meta_description' => ['nullable', 'string', 'max:500'],
            'schema_markup' => ['nullable', 'string', 'max:200'],
            'faq' => ['nullable', 'string', 'max:200'],
            'internal_links' => ['nullable', 'string', 'max:3000'],
            'optimisation_url' => ['nullable', 'url:http,https', 'max:2048'],
        ];
    }

    public function attributes(): array
    {
        return ['secondary_keywords.*' => 'keyword'];
    }
}
