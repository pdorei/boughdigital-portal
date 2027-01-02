<?php

namespace App\Http\Resources;

use App\Models\ContentCalendarEntry;
use App\Services\Content\ContentCalendarService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ContentCalendarEntry */
class ContentCalendarEntryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'client_id' => $this->client_id,
            'title' => $this->title,
            'target_keyword' => $this->target_keyword,
            'secondary_keywords' => $this->secondary_keywords ?? [],
            'status' => $this->status->value,
            'content_type' => $this->content_type->value,
            'search_intent' => $this->search_intent?->value,
            'due_date' => $this->due_date?->toDateString(),
            'publish_date' => $this->publish_date?->toDateString(),
            'notes' => $this->notes, 'angle' => $this->angle, 'topic' => $this->topic,
            ...$this->resource->only(ContentCalendarService::PLANNING),
            'content_pillar_id' => $this->content_pillar_id,
            'assigned_writer_id' => $this->assigned_writer_id,
            'article_id' => $this->article_id,
            'pillar' => $this->whenLoaded('pillar', fn () => $this->pillar?->only(['id', 'name', 'color'])),
            'writer' => $this->whenLoaded('writer', fn () => $this->writer?->only(['id', 'name'])),
            'article' => $this->whenLoaded('article', fn () => $this->article ? [
                'id' => $this->article->id,
                'title' => $this->article->title,
                'status' => $this->article->status->value,
                'stage' => $this->article->stage?->label(), 'stage_key' => $this->article->stage?->value,
                'generations' => $this->article->relationLoaded('generations') ? $this->article->generations->sortByDesc('id')->unique('kind')->map(fn ($run) => $run->only(['id', 'kind', 'status', 'message']))->values() : [],
                'has_brief' => filled($this->article->brief), 'has_draft' => $this->article->word_count > 0,
                ...$this->article->only(['published_url', 'brief_doc_url', 'draft_doc_url']),
            ] : null),
            'results' => $this->whenLoaded('results'),
            'awaits_release' => $this->resource->awaitsRelease(),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'can' => $this->when($request->user() !== null, fn () => [
                'update' => $request->user()->can('update', $this->resource),
                'delete' => $request->user()->can('delete', $this->resource),
            ]),
        ];
        if (! $request->user()?->hasPermission('delivery.articles.view', $this->workspace_id ?? $this->client->workspace_id)) {
            unset($data['article'],$data['article_id']);
        }
        if (! $request->user()?->hasPermission('delivery.pillars.view', $this->workspace_id ?? $this->client->workspace_id)) {
            unset($data['pillar'],$data['content_pillar_id']);
        }

        return $data;
    }
}
