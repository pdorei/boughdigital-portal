<?php

namespace App\Mcp\Tools\Clients;

use App\Enums\CompetitorTier;
use App\Enums\McpScope;
use App\Http\Requests\Competitors\CompetitorRequest;
use App\Http\Resources\ClientCompetitorResource;
use App\Mcp\Tools\WorkspaceTool;
use App\Models\ClientCompetitor;
use App\Services\Competitors\CompetitorService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('add_client_competitor')]
#[Description('Add a competitor to a client. A client has at most 10.')]
class AddClientCompetitor extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::ClientSettingsWrite;
    }

    public function handle(Request $request, CompetitorService $competitors): ResponseFactory
    {
        $data = Validator::make($request->all(), ['client_id' => ['required', 'integer'], ...CompetitorRequest::fieldRules(creating: true)])->validate();
        $client = $this->client((int) $data['client_id']);
        Gate::authorize('create', [ClientCompetitor::class, $client]);
        $competitor = $competitors->create($client, $request->user(), Arr::except($data, 'client_id'), 'mcp');

        return Response::structured(['competitor' => (new ClientCompetitorResource($competitor->setRelation('client', $client)))->resolve()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
            'competitor_name' => $schema->string()->required(),
            'competitor_domain' => $schema->string()->description('For example example.com.')->required(),
            'tier' => $schema->string()->enum(CompetitorTier::class)->required(),
            'description' => $schema->string(),
            'industry' => $schema->string(),
            'location' => $schema->string(),
            'notes' => $schema->string(),
            'keywords' => $schema->array()->items($schema->string()),
        ];
    }
}
