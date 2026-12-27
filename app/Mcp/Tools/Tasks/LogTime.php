<?php

namespace App\Mcp\Tools\Tasks;

use App\Enums\McpScope;
use App\Mcp\Tools\WorkspaceTool;
use App\Services\Tasks\TaskService;
use App\Services\Tasks\TimeService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('log_time')]
#[Description('Log your own hours on a task.')]
class LogTime extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::TimeLog;
    }

    public function handle(Request $request, TaskService $tasks, TimeService $time, TenantContext $tenant): ResponseFactory
    {
        $data = Validator::make($request->all(), ['task_id' => ['required', 'integer'], ...TimeService::fieldRules(creating: true)])->validate();
        $task = $tasks->findInWorkspace($tenant->workspace(), (int) $data['task_id']);
        Gate::authorize('view', $task);

        return Response::structured(['entry' => $time->present($time->log($task, $request->user(), $data, 'mcp'), $request->user())]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'task_id' => $schema->integer()->required(),
            'hours' => $schema->number()->description('For example 1.5.')->required(),
            'worked_on' => $schema->string()->description('As 2027-01-31.')->required(),
            'notes' => $schema->string(),
        ];
    }
}
