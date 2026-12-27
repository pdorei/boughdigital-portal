<?php

namespace App\Mcp\Tools\People;

use App\Enums\McpScope;
use App\Mcp\Tools\WorkspaceTool;
use App\Services\People\WriterService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_writers')]
#[Description('List writers with their topics, output, scores and punctuality over 90 days. Contact details and pay are not included.')]
class ListWriters extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::WritersRead;
    }

    public function handle(Request $request, WriterService $writers, TenantContext $tenant): ResponseFactory
    {
        $rows = $writers->list($tenant->workspace(), $request->user());

        return Response::structured(['writers' => array_map(fn (array $writer) => Arr::only($writer, ['id', 'name', 'team_leader', 'niches', 'types', 'pieces', 'words', 'score', 'tier', 'on_time', 'hours']), $rows)]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
        ];
    }
}
