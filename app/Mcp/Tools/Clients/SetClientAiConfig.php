<?php

namespace App\Mcp\Tools\Clients;

use App\Enums\McpScope;
use App\Http\Requests\Clients\ClientAiConfigRequest;
use App\Http\Resources\ClientAiConfigResource;
use App\Mcp\Tools\WorkspaceTool;
use App\Models\ClientAiConfig;
use App\Services\Clients\ClientAiConfigService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('set_client_ai_config')]
#[Description('Change the AI settings of a client. Only the fields you send change.')]
class SetClientAiConfig extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::ClientSettingsWrite;
    }

    public function handle(Request $request, ClientAiConfigService $configs): ResponseFactory
    {
        $data = Validator::make($request->all(), ['client_id' => ['required', 'integer'], ...ClientAiConfigRequest::fieldRules()])->validate();
        $client = $this->client((int) $data['client_id']);
        Gate::authorize('update', [ClientAiConfig::class, $client]);

        return Response::structured(['settings' => (new ClientAiConfigResource($configs->save($client, $request->user(), Arr::except($data, 'client_id'), 'mcp')))->resolve()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
            'brand_tone' => $schema->string()->description('How the brand sounds.'),
            'writing_preferences' => $schema->string()->description('Rules for writing.'),
            'industry_context' => $schema->string()->description('What to know about the industry.'),
            'custom_instructions' => $schema->string()->description('Anything else.'),
            'key_urls' => $schema->array()->description('Up to a few pages, each with label and url.'),
        ];
    }
}
