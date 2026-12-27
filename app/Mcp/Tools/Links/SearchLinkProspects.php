<?php

namespace App\Mcp\Tools\Links;

use App\Enums\McpScope;
use App\Mcp\Tools\WorkspaceTool;
use App\Models\LinkProspect;
use App\Services\Links\LinkProspectService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('search_link_prospects')]
#[Description('Find websites that may link to a client, with the links they gave before. No contact details.')]
class SearchLinkProspects extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::LinksRead;
    }

    public function handle(Request $request, LinkProspectService $prospects): ResponseFactory
    {
        $data = $request->validate([...Arr::except(LinkProspectService::filterRules(), 'authority_min'), 'domain_authority_min' => ['nullable', 'integer', 'between:0,100']]);
        $workspace = app(TenantContext::class)->workspace();
        $page = $prospects->search($workspace, $request->user(), [...$data, 'authority_min' => $data['domain_authority_min'] ?? null]);

        return Response::structured([
            'prospects' => array_map(fn (LinkProspect $row) => Arr::except($prospects->row($row, $request->user(), $workspace), ['contact_name', 'contact_email']), $page->items()),
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->description('Text in the website, industry or location.'),
            'industry' => $schema->string(),
            'location' => $schema->string(),
            'domain_authority_min' => $schema->integer()->description('0 to 100. Websites without a known authority are left out.'),
            'has_given_link' => $schema->boolean()->description('True: gave a link to a client you can open. False: did not.'),
            'page' => $schema->integer(),
            'per_page' => $schema->integer()->description('At most 100.'),
        ];
    }
}
