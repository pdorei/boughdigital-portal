<?php

namespace App\Http\Resources;

use App\Models\Client;
use App\Services\Clients\TeamLeaderService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Client */
class ClientResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'workspace_id' => $this->workspace_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'website_url' => $this->website_url,
            'status' => $this->status->value,
            // Free-form notes from imports and tools can hold contact details.
            'metadata' => $request->user()?->can('update', $this->resource) ? ($this->metadata ?? []) : [],
            ...$this->resource->only(['country', 'industry', 'sales_type_id', 'team_leader_id', 'lead_writer_id', 'delivery_method', 'monthly_word_allowance']),
            // Business details are for the people who run the account.
            ...$request->user()?->can('update', $this->resource) || $request->user()?->hasPermission('delivery.workflow.manage', $this->workspace_id) ? $this->resource->only(['registration_number', 'phone', 'address', 'mailing_address']) : [],
            'allow_uploads' => (bool) $this->allow_uploads,
            'folders' => array_column($this->resource->documentFolders(), 'value'),
            'other_domains' => $this->other_domains ?? [],
            'show_writer_names' => (bool) $this->show_writer_names,
            'start_date' => $this->start_date?->toDateString(),
            'ended_at' => $this->ended_at?->toDateString(),
            'team_leader' => $this->whenLoaded('teamLeader', fn () => $this->teamLeader?->only(['id', 'name'])),
            // Why nobody can approve for this client, or null.
            'team_leader_problem' => $this->resource->relationLoaded('teamLeaderProblem') ? $this->resource->getRelation('teamLeaderProblem')->first() : app(TeamLeaderService::class)->problem($this->resource),
            'lead_writer' => $this->whenLoaded('leadWriter', fn () => $this->leadWriter?->only(['id', 'name'])),
            'sales_type' => $this->whenLoaded('salesType', fn () => $this->salesType?->name),
            'is_new' => $this->isNew(),
            'documents_count' => $this->whenCounted('documents'),
            'tasks_count' => $this->whenCounted('tasks'),
            'open_tasks_count' => $this->whenCounted('open_tasks'),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'can' => $this->when($request->user() !== null, fn () => [
                'update' => $request->user()->can('update', $this->resource),
                'delete' => $request->user()->can('delete', $this->resource),
            ]),
        ];
        if (! $request->user()?->hasPermission('operations.tasks.view', $this->workspace_id ?? $this->client->workspace_id)) {
            unset($data['tasks_count'],$data['open_tasks_count']);
        }
        if (! $request->user()?->hasPermission('operations.documents.view', $this->workspace_id ?? $this->client->workspace_id)) {
            unset($data['documents_count']);
        }

        return $data;
    }
}
