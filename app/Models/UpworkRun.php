<?php

namespace App\Models;

use App\Enums\UpworkRunStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['status', 'trigger', 'upwork_category_id', 'requested_by', 'queued_at', 'compare_modes', 'started_at', 'finished_at', 'api_calls', 'search_calls', 'detail_calls', 'jobs_found', 'jobs_new', 'search_matches', 'errors', 'claude_tokens_used'])]
class UpworkRun extends Model
{
    public function jobs(): HasMany
    {
        return $this->hasMany(UpworkJob::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(UpworkCategory::class, 'upwork_category_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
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
            'queued_at' => 'datetime',
            'compare_modes' => 'boolean',
            'finished_at' => 'datetime',
            'errors' => 'array',
            'search_matches' => 'array',
        ];
    }
}
