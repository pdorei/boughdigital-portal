<?php

namespace App\Mcp\Tools\Clients;

use App\Enums\McpScope;
use App\Mcp\Tools\WorkspaceTool;
use App\Services\Clients\ClientOverview;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('get_client_overview')]
#[Description('Get the state of a client in one answer: pieces by stage, words this month, open tasks, the next calendar entries and keyword totals.')]
class GetClientOverview extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::ReportsRead;
    }

    public function handle(Request $request, ClientOverview $overview): ResponseFactory
    {
        $data = $request->validate(['client_id' => ['required', 'integer']]);
        $client = $this->client((int) $data['client_id']);
        Gate::authorize('view', $client);

        return Response::structured(['client' => $client->only(['id', 'name']), 'overview' => $overview->show($client, $request->user())]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
        ];
    }
}
