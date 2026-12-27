<?php

namespace App\Mcp\Tools\Tasks;

use App\Enums\McpScope;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Http\Requests\Tasks\TaskRequest;
use App\Mcp\Tools\Concerns\SerializesModels;
use App\Mcp\Tools\WorkspaceTool;
use App\Models\Task;
use App\Services\Tasks\TaskService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create_task')]
#[Description('Add a task. Showing it to the client is done by a person in the portal.')]
class CreateTask extends WorkspaceTool
{
    use SerializesModels;

    public static function scope(): McpScope
    {
        return McpScope::TasksWrite;
    }

    public function handle(Request $request, TaskService $tasks, TenantContext $tenant): ResponseFactory
    {
        $data = Validator::make($request->all(), [...TaskRequest::fieldRules(creating: true), 'visible_to_client' => ['prohibited']])->validate();
        Gate::authorize('create', [Task::class, $tenant->workspace()]);

        return Response::structured(['task' => $this->taskPayload($tasks->create($tenant->workspace(), $request->user(), $data, 'mcp'))]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->required(),
            'description' => $schema->string(),
            'client_id' => $schema->integer(),
            'assigned_to' => $schema->integer()->description('ID of a member of the workspace.'),
            'status' => $schema->string()->enum(TaskStatus::class),
            'priority' => $schema->string()->enum(TaskPriority::class),
            'due_date' => $schema->string()->description('As 2027-01-31.'),
            'estimated_hours' => $schema->number(),
            'task_category_id' => $schema->integer(),
        ];
    }
}
