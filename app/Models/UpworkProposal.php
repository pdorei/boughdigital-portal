<?php

namespace App\Models;

use App\Enums\UpworkJobType;
use App\Enums\UpworkProposalStatus;
use App\Models\Concerns\RecordsToolCalls;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A drafted proposal. It reaches Upwork only after a person approves it and
 * either pastes it into Upwork, or presses Apply and confirms, which fires the
 * Claude apply task with a single-use submit token (stored only as a hash).
 */
#[Fillable(['upwork_job_id', 'bid_type', 'bid_amount', 'cover_letter', 'screening_answers', 'quality_flags', 'target_send_at', 'expires_at', 'status', 'approved_by', 'approved_at', 'sent_at', 'connects_spent', 'edited', 'rejection_reason'])]
#[Hidden(['submit_token_hash'])]
class UpworkProposal extends Model
{
    use RecordsToolCalls;

    public function job(): BelongsTo
    {
        return $this->belongsTo(UpworkJob::class, 'upwork_job_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submission_checked_by');
    }

    protected function casts(): array
    {
        return [
            'bid_type' => UpworkJobType::class,
            'status' => UpworkProposalStatus::class,
            'bid_amount' => 'decimal:2',
            'preview_bid' => 'decimal:2',
            'screening_answers' => 'array',
            'quality_flags' => 'array',
            'call_log' => 'array',
            'target_send_at' => 'datetime',
            'expires_at' => 'datetime',
            'approved_at' => 'datetime',
            'sent_at' => 'datetime',
            'submit_token_expires_at' => 'datetime',
            'submit_token_used_at' => 'datetime',
            'submission_started_at' => 'datetime',
            'submission_checked_at' => 'datetime',
            'edited' => 'boolean',
        ];
    }
}
