<?php

namespace App\Mcp\Tools\Upwork;

use App\Models\Concerns\RecordsToolCalls;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Throwable;

/**
 * Shared handling for the /mcp/upwork tools: validation failures become a
 * tool error Claude can read, and every call is logged (tool, duration,
 * result) on the run or proposal it concerns. Arguments and tokens are never
 * logged.
 */
trait RunsUpworkTool
{
    /**
     * @param  Closure(): array{0: Model|null, 1: array<string, mixed>}  $work  returns the record to log on, and the structured result
     * @param  Closure(): (Model|null)|null  $subjectOnError  finds the record to log a failure on
     */
    protected function runTool(string $tool, Closure $work, ?Closure $subjectOnError = null): Response|ResponseFactory
    {
        $started = microtime(true);

        try {
            [$subject, $result] = $work();
        } catch (ValidationException $exception) {
            $message = collect($exception->errors())->flatten()->implode(' ');
            $this->logCall($tool, $started, 'error: '.$message, $this->safely($subjectOnError));

            return Response::error($message);
        } catch (Throwable $exception) {
            report($exception);
            $this->logCall($tool, $started, 'error: unexpected '.class_basename($exception), $this->safely($subjectOnError));

            return Response::error('The portal could not complete this call. Stop and report the error; do not retry.');
        }

        $this->logCall($tool, $started, 'ok', $subject);

        return Response::structured($result);
    }

    private function logCall(string $tool, float $started, string $result, ?Model $subject): void
    {
        $ms = (int) round((microtime(true) - $started) * 1000);
        Log::info('upwork.mcp_tool', ['tool' => $tool, 'ms' => $ms, 'ok' => $result === 'ok']);

        if ($subject && in_array(RecordsToolCalls::class, class_uses_recursive($subject), true)) {
            $subject->recordToolCall($tool, $ms, $result);
        }
    }

    private function safely(?Closure $finder): ?Model
    {
        try {
            return $finder ? $finder() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
