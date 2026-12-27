<?php

namespace App\Mcp\Tools\Tasks;

use App\Enums\McpScope;
use App\Mcp\Tools\WorkspaceTool;
use App\Services\Tasks\TimeService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('get_time_totals')]
#[Description('Read the logged hours of a month by client, category and person, and the months before it. There are no rates.')]
class GetTimeTotals extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::TimeLog;
    }

    public function handle(Request $request, TimeService $time, TenantContext $tenant): ResponseFactory
    {
        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m'], 'client_id' => ['nullable', 'integer']]);

        return Response::structured(['totals' => $time->totals($tenant->workspace(), $request->user(), $data['month'] ?? null, isset($data['client_id']) ? (int) $data['client_id'] : null)]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'month' => $schema->string()->description('As 2027-01. This month without it.'),
            'client_id' => $schema->integer(),
        ];
    }
}
