<?php

namespace App\Models;

use App\Enums\UpworkJobType;
use App\Enums\UpworkProposalStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A drafted proposal. It is never submitted automatically: a person approves
 * it, then pastes it into Upwork and marks it as sent, or confirms Apply
 * (UpworkApplyService), which sends it through createJobProposal.
 *
 * proposal_type is the job type Upwork reported (hourly or fixed), null when
 * the job details were not fetched. Apply uses submit_token_* (hashed
 * single-use token), submission_started_at, submission_error and
 * upwork_proposal_id. Columns kept unused from the retired Claude-task flow
 * (claude_session_*, preview_*, submission_checked_*, call_log) are listed in
 * docs/database.md.
 */
#[Fillable(['upwork_job_id', 'bid_type', 'proposal_type', 'bid_amount', 'cover_letter', 'screening_answers', 'quality_flags', 'target_send_at', 'expires_at', 'status', 'approved_by', 'approved_at', 'sent_at', 'connects_spent', 'edited', 'rejection_reason'])]
#[Hidden(['submit_token_hash'])]
class UpworkProposal extends Model
{
    public function job(): BelongsTo
    {
        return $this->belongsTo(UpworkJob::class, 'upwork_job_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    protected function casts(): array
    {
        return [
            'bid_type' => UpworkJobType::class,
            'status' => UpworkProposalStatus::class,
            'bid_amount' => 'decimal:2',
            'screening_answers' => 'array',
            'quality_flags' => 'array',
            'target_send_at' => 'datetime',
            'expires_at' => 'datetime',
            'approved_at' => 'datetime',
            'sent_at' => 'datetime',
            'submit_token_expires_at' => 'datetime',
            'submit_token_used_at' => 'datetime',
            'submission_started_at' => 'datetime',
            'edited' => 'boolean',
        ];
    }
}
