<?php

namespace App\Mcp\Tools\People;

use App\Enums\McpScope;
use App\Mcp\Tools\WorkspaceTool;
use App\Services\People\WriterService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('suggest_writer_for_client')]
#[Description('Compare the writers of a client for a topic and type of content, best fit first.')]
class SuggestWriter extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::WritersRead;
    }

    public function handle(Request $request, WriterService $writers, TenantContext $tenant): ResponseFactory
    {
        $data = $request->validate(['client_id' => ['required', 'integer'], 'content_type' => ['nullable', 'string', 'max:60'], 'words' => ['nullable', 'integer', 'min:1', 'max:100000']]);
        $client = $this->client((int) $data['client_id']);
        Gate::authorize('view', $client);

        return Response::structured(['writers' => $writers->match($tenant->workspace(), $request->user(), $client->industry, $data['content_type'] ?? null, $client, isset($data['words']) ? (int) $data['words'] : null)]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
            'content_type' => $schema->string(),
            'words' => $schema->integer(),
        ];
    }
}
