<?php

namespace App\Mcp\Methods;

use App\Services\Platform\McpCallLog;
use Generator;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use Symfony\Component\HttpFoundation\HeaderBag;

/** Laravel's own tool call, with a line in the call log for each one, also when the token may not use the tool. */
class RecordedCallTool extends CallTool
{
    public function __construct(private McpCallLog $log) {}

    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $started = hrtime(true);
        $request->validate(['name' => ['required', 'string']]);
        $name = $request->params['name'];
        $arguments = is_array($request->get('arguments')) ? $request->get('arguments') : [];
        $tool = $context->tools()->first(fn (Tool $tool): bool => $tool->name() === $name);
        if (! $tool) {
            $this->log->add($name, McpCallLog::REFUSED, $arguments, $started);

            throw new JsonRpcException("Tool [$name] not found.", -32602, $request->id);
        }
        if ($context->headers instanceof HeaderBag) {
            $this->validateMirroredHeaders($tool, $request, $context->headers);
        }
        $invoker = new ToolRunner;
        $answer = $invoker->invoke($tool, $request);
        $this->log->add($name, McpCallLog::result($invoker->problem), $arguments, $started);

        return $answer;
    }
}
