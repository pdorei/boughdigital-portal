<?php

namespace App\Mcp\Tools\Reports;

use App\Enums\McpScope;
use App\Mcp\Tools\WorkspaceTool;
use App\Services\Reporting\PerformanceService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('get_keyword_gaps')]
#[Description('Read the saved keyword gaps of a client against its competitors. Semrush is not asked again.')]
class GetKeywordGaps extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::KeywordsRead;
    }

    public function handle(Request $request, PerformanceService $performance, TenantContext $tenant): ResponseFactory
    {
        $data = $request->validate(['client_id' => ['required', 'integer']]);
        $client = $this->client((int) $data['client_id']);
        Gate::authorize('view', $client);
        abort_unless($request->user()->hasPermission('reporting.performance.view', $tenant->workspace()), 403);

        return Response::structured(['gaps' => $performance->dashboard($client, forAi: true)['gap']]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
        ];
    }
}
