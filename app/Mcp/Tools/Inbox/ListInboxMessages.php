<?php

namespace App\Mcp\Tools\Inbox;

use App\Enums\McpScope;
use App\Mcp\Tools\WorkspaceTool;
use App\Models\InboxMessage;
use App\Services\Messaging\InboxService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_inbox_messages')]
#[Description('List the inbox messages this person may read. Addresses and phone numbers are left out.')]
class ListInboxMessages extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::InboxRead;
    }

    public function handle(Request $request, InboxService $inbox, TenantContext $tenant)
    {
        $data = $request->validate(['status' => ['nullable', 'string', 'max:40'], 'category' => ['nullable', 'string', 'max:40'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'between:1,100']]);
        // The service refuses people without the inbox and shows the others only their own part of it.
        $page = $inbox->list($tenant->workspace(), $request->user(), $data);

        return Response::structured([
            'messages' => collect($page->items())->map(fn (InboxMessage $message) => [
                'id' => $message->id, 'from' => $message->from_name, 'channel' => $message->channel->label(), 'body' => $message->body,
                'category' => $message->category?->label(), 'status' => $message->status, 'received_at' => $message->received_at->toISOString(),
                'client' => $message->client?->only(['id', 'name']), 'lead' => $message->lead?->only(['id', 'company']), 'assignee' => $message->assignee?->name, 'article' => $message->article?->only(['id', 'title']),
            ])->values()->all(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage()],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->description('open, pending, replied or closed'),
            'category' => $schema->string(),
            'page' => $schema->integer(),
            'per_page' => $schema->integer(),
        ];
    }
}
