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
 * proposal_type is the job type Upwork confirmed in the job details (hourly
 * or fixed), null when it was not confirmed. approved_content_hash is
 * contentHash() at approval: Apply only sends that exact content. Apply uses
 * submit_token_* (single-use token, hashed together with the content),
 * submission_started_at, submission_error and upwork_proposal_id;
 * submission_checked_* record who checked Upwork after an unknown outcome.
 * sample_ids are the work samples offered to Claude for this draft. Columns
 * kept unused from the retired Claude-task flow (claude_session_*, preview_*,
 * call_log) are listed in docs/database.md.
 */
#[Fillable(['upwork_job_id', 'bid_type', 'proposal_type', 'bid_amount', 'cover_letter', 'screening_answers', 'sample_ids', 'quality_flags', 'target_send_at', 'expires_at', 'status', 'approved_by', 'approved_at', 'sent_at', 'connects_spent', 'edited', 'rejection_reason'])]
#[Hidden(['submit_token_hash', 'approved_content_hash'])]
class UpworkProposal extends Model
{
    /** What Upwork answered about a sent proposal. It is removed in time, counted from the first answer. */
    public const FROM_UPWORK = ['upwork_state', 'upwork_room_id', 'upwork_contract_id', 'upwork_contract_state', 'client_replied_at'];

    protected static function booted(): void
    {
        static::saving(function (UpworkProposal $proposal): void {
            if (! $proposal->upwork_read_at && array_filter($proposal->only(self::FROM_UPWORK), fn ($value) => $value !== null)) {
                $proposal->upwork_read_at = now();
            }
        });
    }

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

    /**
     * A hash of what would be sent: bid, cover letter and answers. Answers
     * are reduced to [question, answer] pairs in order, because jsonb does
     * not keep object key order.
     */
    /**
     * Approved before the approved text was recorded: approving it again binds
     * Send to Upwork to the current text.
     */
    public function needsReapproval(): bool
    {
        return $this->status === UpworkProposalStatus::Approved && $this->approved_content_hash === null;
    }

    public function contentHash(): string
    {
        return hash('sha256', json_encode([
            $this->bid_amount === null ? null : number_format((float) $this->bid_amount, 2, '.', ''),
            (string) $this->cover_letter,
            array_map(fn ($item) => [(string) ($item['question'] ?? ''), (string) ($item['answer'] ?? '')], array_values($this->screening_answers ?? [])),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    protected function casts(): array
    {
        return [
            'bid_type' => UpworkJobType::class,
            'status' => UpworkProposalStatus::class,
            'bid_amount' => 'decimal:2',
            'screening_answers' => 'array',
            'sample_ids' => 'array',
            'quality_flags' => 'array',
            'target_send_at' => 'datetime',
            'expires_at' => 'datetime',
            'approved_at' => 'datetime',
            'sent_at' => 'datetime',
            'submit_token_expires_at' => 'datetime',
            'submit_token_used_at' => 'datetime',
            'submission_started_at' => 'datetime',
            'submission_checked_at' => 'datetime',
            'client_replied_at' => 'datetime',
            'upwork_read_at' => 'datetime',
            'edited' => 'boolean',
        ];
    }
}
