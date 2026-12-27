<?php

namespace App\Mcp\Tools\Tasks;

use App\Enums\McpScope;
use App\Mcp\Tools\Concerns\SerializesModels;
use App\Mcp\Tools\WorkspaceTool;
use App\Models\Task;
use App\Services\Tasks\TaskService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_tasks')]
#[Description('List tasks visible to the authenticated user in the active workspace.')]
class ListTasks extends WorkspaceTool
{
    use SerializesModels;

    public static function scope(): McpScope
    {
        return McpScope::TasksRead;
    }

    public function handle(Request $request, TaskService $tasks, TenantContext $tenant)
    {
        $workspace = $tenant->workspace();
        $user = $request->user();
        abort_unless($user, 401);
        Gate::authorize('viewAny', [Task::class, $workspace]);

        $page = $tasks->list($workspace, $user, $request->all());

        return Response::structured([
            'tasks' => collect($page->items())->map(fn ($task) => $this->taskPayload($task))->values()->all(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage()],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string(),
            'status' => $schema->string(),
            'priority' => $schema->string(),
            'client_id' => $schema->integer(),
            'assigned_to' => $schema->string()->description('ID of a member, or me.'),
            'open' => $schema->boolean()->description('Only tasks that are not completed.'),
            'page' => $schema->integer(),
            'per_page' => $schema->integer(),
        ];
    }
}
