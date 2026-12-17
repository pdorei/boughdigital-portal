<?php

namespace App\Models\Concerns;

/**
 * A short log of /mcp/upwork tool calls on the record they affect: tool name,
 * duration and result only. Never arguments, tokens or response bodies.
 */
trait RecordsToolCalls
{
    private const CALL_LOG_LIMIT = 200;

    public function recordToolCall(string $tool, int $durationMs, string $result): void
    {
        $log = $this->call_log ?? [];
        $log[] = ['tool' => $tool, 'ms' => $durationMs, 'result' => mb_substr($result, 0, 200), 'at' => now()->toISOString()];

        $this->call_log = array_slice($log, -self::CALL_LOG_LIMIT);
        $this->save();
    }
}
