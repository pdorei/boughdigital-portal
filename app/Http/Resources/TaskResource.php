<?php

namespace App\Http\Resources;

use App\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Task */
class TaskResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'client_id' => $this->client_id,
            'title' => $this->title,
            'description' => $this->description,
            'status' => $this->status->value,
            'priority' => $this->priority->value,
            'source' => $this->source,
            'message_id' => $this->resource->messageId,
            'needs_date' => $this->resource->needsDate(),
            'task_type' => $this->task_type,
            'task_category_id' => $this->task_category_id,
            'category' => $this->whenLoaded('category', fn () => $this->category?->only(['id', 'name', 'colour'])),
            'visible_to_client' => (bool) $this->visible_to_client,
            'due_date' => $this->due_date?->toDateString(),
            'estimated_hours' => $this->estimated_hours,
            'assigned_to' => $this->assigned_to,
            'created_by' => $this->created_by,
            'client' => $this->whenLoaded('client', fn () => $this->client ? [
                'id' => $this->client->id,
                'name' => $this->client->name,
                'slug' => $this->client->slug,
            ] : null),
            'assignee' => $this->whenLoaded('assignee', fn () => $this->assignee ? [
                'id' => $this->assignee->id,
                'name' => $this->assignee->name,
            ] : null),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'can' => $this->when($request->user() !== null, fn () => [
                'update' => $request->user()->can('update', $this->resource),
                'change_status' => $request->user()->can('changeStatus', $this->resource),
                'delete' => $request->user()->can('delete', $this->resource),
            ]),
        ];
        if (! $request->user()?->hasPermission('workspace.clients.view', $this->workspace_id ?? $this->client->workspace_id)) {
            unset($data['client'],$data['client_id']);
        }

        return $data;
    }
}
