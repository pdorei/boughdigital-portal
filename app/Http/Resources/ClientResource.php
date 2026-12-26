<?php

namespace App\Http\Resources;

use App\Models\Client;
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
            'metadata' => $this->metadata ?? [],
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
