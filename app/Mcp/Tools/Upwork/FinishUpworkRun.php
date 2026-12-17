<?php

namespace App\Mcp\Tools\Upwork;

use App\Enums\UpworkRunStatus;
use App\Models\UpworkRun;
use App\Services\Upwork\UpworkIntakeService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

#[Name('finish_upwork_run')]
#[Description('Close a discovery run with its status and a one-line summary. Use "rate_limited" when Upwork reported a rate limit: no new run starts before the next interval. Call it once, last.')]
class FinishUpworkRun extends Tool
{
    use RunsUpworkTool;

    public function schema(JsonSchema $schema): array
    {
        return [
            'run_id' => $schema->integer()->required(),
            'status' => $schema->string()->enum(UpworkRunStatus::reportable())->required(),
            'summary' => $schema->string()->description('One line, e.g. "8 keywords searched, 23 jobs, 11 saved".')->required(),
            'errors' => $schema->array()->items($schema->object([
                'type' => $schema->string(),
                'message' => $schema->string()->required(),
            ]))->max(20),
        ];
    }

    public function handle(Request $request, UpworkIntakeService $intake)
    {
        return $this->runTool('finish_upwork_run', function () use ($request, $intake): array {
            $data = Validator::make($request->all(), [
                'run_id' => ['required', 'integer', 'min:1'],
                'status' => ['required', Rule::in(UpworkRunStatus::reportable())],
                'summary' => ['required', 'string', 'max:1000'],
                'errors' => ['nullable', 'array', 'list', 'max:20'],
                'errors.*.type' => ['nullable', 'string', 'max:50'],
                'errors.*.message' => ['required', 'string', 'max:1000'],
            ])->validate();

            $run = $intake->finish($intake->openRun((int) $data['run_id']), $data['status'], $data['summary'], $data['errors'] ?? []);

            return [$run, ['run_id' => $run->id, 'status' => $run->status->value, 'jobs_new' => $run->jobs_new]];
        }, fn () => UpworkRun::query()->find((int) $request->get('run_id')));
    }
}
