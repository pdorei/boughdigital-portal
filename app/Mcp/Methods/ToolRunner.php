<?php

namespace App\Mcp\Methods;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Laravel\Mcp\Server\ToolInvoker;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Runs a tool and remembers what went wrong. A refusal is said in plain words instead of as a server error. */
class ToolRunner extends ToolInvoker
{
    public ?Throwable $problem = null;

    protected function callHandler(callable $handler, JsonRpcRequest $request): mixed
    {
        try {
            return $handler();
        } catch (Throwable $problem) {
            return $this->toErrorResponse($this->problem = $problem);
        }
    }

    protected function toErrorMessage(Throwable $e): string
    {
        return match (true) {
            $e instanceof ModelNotFoundException, $e instanceof HttpExceptionInterface && $e->getStatusCode() === 404 => 'Not found.',
            $e instanceof HttpExceptionInterface && $e->getStatusCode() < 500 => $e->getMessage() ?: 'You may not do this.',
            default => parent::toErrorMessage($e),
        };
    }
}
