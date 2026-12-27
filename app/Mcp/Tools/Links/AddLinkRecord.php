<?php

namespace App\Mcp\Tools\Links;

use App\Enums\McpScope;
use App\Mcp\Tools\WorkspaceTool;
use App\Services\Links\LinkProspectService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('add_link_record')]
#[Description('Record a link a website gave to a client. The website must be in the list of link prospects.')]
class AddLinkRecord extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::LinksWrite;
    }

    public function handle(Request $request, LinkProspectService $prospects): ResponseFactory
    {
        $data = $request->validate(['prospect_id' => ['required', 'integer'], ...LinkProspectService::linkRules()]);
        $client = $this->client((int) $data['client_id']);
        Gate::authorize('view', $client);
        $prospect = $prospects->find(app(TenantContext::class)->workspace(), (int) $data['prospect_id']);

        return Response::structured(['link' => $prospects->link($prospects->addLink($prospect, $client, $request->user(), $data, 'mcp'))]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'prospect_id' => $schema->integer()->description('From search_link_prospects.')->required(),
            'client_id' => $schema->integer()->description('The client the link is for.')->required(),
            'link_url' => $schema->string()->description('The page the link is on.')->required(),
            'link_type' => $schema->string()->description('For example guest post or directory.')->required(),
            'target_url' => $schema->string()->description('The page of the client it links to.'),
            'obtained_on' => $schema->string()->description('YYYY-MM-DD. Today when left out.'),
            'notes' => $schema->string(),
        ];
    }
}
