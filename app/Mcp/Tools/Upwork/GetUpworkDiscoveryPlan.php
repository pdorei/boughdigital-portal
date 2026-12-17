<?php

namespace App\Mcp\Tools\Upwork;

use App\Models\UpworkRun;
use App\Services\Upwork\UpworkIntakeService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_upwork_discovery_plan')]
#[Description('Start of a discovery run: the keywords to search (one search each, newest first), the A/B/C search filters, the maximum job age, and the Upwork job IDs already seen in the last 7 days. Errors if the run is not open.')]
#[IsReadOnly]
class GetUpworkDiscoveryPlan extends Tool
{
    use RunsUpworkTool;

    public function schema(JsonSchema $schema): array
    {
        return [
            'run_id' => $schema->integer()->description('The run_id from the task message.')->required(),
        ];
    }

    public function handle(Request $request, UpworkIntakeService $intake)
    {
        return $this->runTool('get_upwork_discovery_plan', function () use ($request, $intake): array {
            $data = Validator::make($request->all(), ['run_id' => ['required', 'integer', 'min:1']])->validate();
            $run = $intake->openRun((int) $data['run_id']);

            return [$run, $intake->plan($run)];
        }, fn () => UpworkRun::query()->find((int) $request->get('run_id')));
    }
}
