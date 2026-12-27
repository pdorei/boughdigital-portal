<?php

namespace App\Mcp\Tools\Reports;

use App\Enums\McpScope;
use App\Mcp\Tools\WorkspaceTool;
use App\Services\Clients\ClientService;
use App\Services\Reporting\PerformanceService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('get_performance_report')]
#[Description('Get the search positions, traffic and best pages of a client.')]
class GetPerformanceReport extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::ReportsRead;
    }

    public function handle(Request $request, ClientService $clients, PerformanceService $performance, TenantContext $tenant)
    {
        $data = $request->validate(['client_id' => ['required', 'integer']]);
        $client = $clients->findInWorkspace($tenant->workspace(), (int) $data['client_id']);
        Gate::authorize('view', $client);
        abort_unless($request->user()->hasPermission('reporting.performance.view', $tenant->workspace()), 403);

        return Response::structured(['client' => $client->only(['id', 'name']), 'report' => Arr::only($performance->dashboard($client, forAi: true), ['has_data', 'updated_at', 'totals', 'bands', 'intent', 'quick_wins', 'urls', 'content', 'metrics', 'pages'])]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
        ];
    }
}
