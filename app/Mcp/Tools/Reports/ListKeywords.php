<?php

namespace App\Mcp\Tools\Reports;

use App\Enums\McpScope;
use App\Mcp\Tools\WorkspaceTool;
use App\Services\Reporting\PerformanceService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_keywords')]
#[Description('List the keywords of a client with volume, difficulty and position, highest volume first.')]
class ListKeywords extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::KeywordsRead;
    }

    public function handle(Request $request, PerformanceService $performance, TenantContext $tenant): ResponseFactory
    {
        $data = $request->validate(['client_id' => ['required', 'integer'], 'search' => ['nullable', 'string', 'max:200'], 'followed' => ['nullable', 'boolean'], 'limit' => ['nullable', 'integer', 'between:1,500']]);
        $client = $this->client((int) $data['client_id']);
        Gate::authorize('view', $client);
        abort_unless($request->user()->hasPermission('reporting.performance.view', $tenant->workspace()), 403);
        $rows = $performance->dashboard($client, forAi: true)['keywords']
            ->when($data['followed'] ?? false, fn ($rows) => $rows->where('tracked', true))
            ->when(mb_strtolower($data['search'] ?? ''), fn ($rows, string $search) => $rows->filter(fn (array $row) => str_contains(mb_strtolower($row['keyword']), $search)));

        return Response::structured(['total' => $rows->count(), 'keywords' => $rows->sortByDesc('volume')->take($data['limit'] ?? 100)->map(fn (array $row) => Arr::except($row, ['history']))->values()->all()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
            'search' => $schema->string(),
            'followed' => $schema->boolean()->description('Only keywords somebody chose to follow.'),
            'limit' => $schema->integer(),
        ];
    }
}
