<?php

namespace App\Mcp\Tools\Tasks;

use App\Enums\McpScope;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Http\Requests\Tasks\TaskRequest;
use App\Mcp\Tools\Concerns\SerializesModels;
use App\Mcp\Tools\WorkspaceTool;
use App\Services\Tasks\TaskService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('update_task')]
#[Description('Change a task. Only the fields you send change.')]
class UpdateTask extends WorkspaceTool
{
    use SerializesModels;

    public static function scope(): McpScope
    {
        return McpScope::TasksWrite;
    }

    public function handle(Request $request, TaskService $tasks, TenantContext $tenant): ResponseFactory
    {
        $data = Validator::make($request->all(), ['task_id' => ['required', 'integer'], ...TaskRequest::fieldRules(creating: false), 'visible_to_client' => ['prohibited']])->validate();
        $task = $tasks->findInWorkspace($tenant->workspace(), (int) $data['task_id']);
        Gate::authorize('update', $task);

        return Response::structured(['task' => $this->taskPayload($tasks->update($task, $request->user(), Arr::except($data, 'task_id'), 'mcp'))]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'task_id' => $schema->integer()->required(),
            'title' => $schema->string(),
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
