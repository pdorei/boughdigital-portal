<?php

namespace App\Mcp\Tools\Clients;

use App\Enums\McpScope;
use App\Http\Resources\ClientAiConfigResource;
use App\Mcp\Tools\WorkspaceTool;
use App\Models\ClientAiConfig;
use App\Services\Clients\ClientAiConfigService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('get_client_ai_settings')]
#[Description('Get the AI settings of a client: tone, writing preferences, context and key pages.')]
class GetClientAiSettings extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::ClientSettingsRead;
    }

    public function handle(Request $request, ClientAiConfigService $configs): ResponseFactory
    {
        $data = $request->validate(['client_id' => ['required', 'integer']]);
        $client = $this->client((int) $data['client_id']);
        Gate::authorize('view', [ClientAiConfig::class, $client]);

        return Response::structured(['settings' => (new ClientAiConfigResource($configs->forClient($client)))->resolve()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
        ];
    }
}
