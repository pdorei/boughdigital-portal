<?php

namespace App\Models;

use App\Enums\UpworkRunStatus;
use App\Models\Concerns\RecordsToolCalls;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One discovery run: Laravel fires the Claude discovery task, which saves jobs
 * and finishes the run through /mcp/upwork tools.
 */
#[Fillable(['status', 'trigger', 'started_at', 'fired_at', 'claude_session_id', 'claude_session_url', 'finished_at', 'api_calls', 'search_calls', 'detail_calls', 'jobs_found', 'jobs_new', 'summary', 'search_matches', 'errors', 'call_log', 'claude_tokens_used'])]
class UpworkRun extends Model
{
    use RecordsToolCalls;

    public function jobs(): HasMany
    {
        return $this->hasMany(UpworkJob::class);
    }

    /**
     * Records an error without any credential or token in it.
     */
    public function addError(string $type, string $message, array $context = []): void
    {
        $errors = $this->errors ?? [];
        $errors[] = ['type' => $type, 'message' => mb_substr($message, 0, 500), 'context' => $context, 'at' => now()->toISOString()];
        $this->errors = $errors;
    }

    protected function casts(): array
    {
        return [
            'status' => UpworkRunStatus::class,
            'started_at' => 'datetime',
            'fired_at' => 'datetime',
            'finished_at' => 'datetime',
            'errors' => 'array',
            'search_matches' => 'array',
            'call_log' => 'array',
        ];
    }
}
