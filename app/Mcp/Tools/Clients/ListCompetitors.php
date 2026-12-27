<?php

namespace App\Mcp\Tools\Clients;

use App\Enums\McpScope;
use App\Http\Resources\ClientCompetitorResource;
use App\Mcp\Tools\WorkspaceTool;
use App\Models\ClientCompetitor;
use App\Services\Competitors\CompetitorService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_competitors')]
#[Description('List the competitors of a client.')]
class ListCompetitors extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::ClientSettingsRead;
    }

    public function handle(Request $request, CompetitorService $competitors): ResponseFactory
    {
        $data = $request->validate(['client_id' => ['required', 'integer']]);
        $client = $this->client((int) $data['client_id']);
        Gate::authorize('viewAny', [ClientCompetitor::class, $client]);

        return Response::structured(['competitors' => $competitors->listForClient($client)->map(fn (ClientCompetitor $competitor) => (new ClientCompetitorResource($competitor))->resolve())->values()->all()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
        ];
    }
}
