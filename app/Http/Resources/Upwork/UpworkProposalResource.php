<?php

namespace App\Http\Resources\Upwork;

use App\Enums\UpworkProposalStatus;
use App\Models\UpworkProposal;
use App\Services\Upwork\UpworkProposalService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin UpworkProposal
 */
class UpworkProposalResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $editable = in_array($this->status, UpworkProposalService::EDITABLE, true);
        $connects = $this->relationLoaded('job') ? data_get($this->job->raw, 'connects_required') : null;

        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'bid_type' => $this->bid_type->value,
            'bid_amount' => $this->bid_amount !== null ? (float) $this->bid_amount : null,
            'cover_letter' => $this->cover_letter,
            'screening_answers' => $this->screening_answers ?? [],
            'quality_flags' => $this->quality_flags ?? [],
            'target_send_at' => $this->target_send_at?->toISOString(),
            'expires_at' => $this->expires_at?->toISOString(),
            'approved_by' => $this->whenLoaded('approver', fn () => $this->approver?->only(['id', 'name'])),
            'approved_at' => $this->approved_at?->toISOString(),
            'sent_at' => $this->sent_at?->toISOString(),
            'connects_spent' => $this->connects_spent,
            'edited' => $this->edited,
            'rejection_reason' => $this->rejection_reason,
            'estimated_connects' => is_numeric($connects) ? (int) $connects : null,
            // The submit token never leaves the backend; only its timing does.
            'submission' => [
                'started_at' => $this->submission_started_at?->toISOString(),
                'token_expires_at' => $this->submit_token_expires_at?->toISOString(),
                'claude_session_url' => $this->claude_session_url,
                'upwork_proposal_id' => $this->upwork_proposal_id,
                'preview_bid' => $this->preview_bid !== null ? (float) $this->preview_bid : null,
                'preview_connects' => $this->preview_connects,
                'error' => $this->submission_error,
                'checked_at' => $this->submission_checked_at?->toISOString(),
            ],
            'created_at' => $this->created_at?->toISOString(),
            'job' => $this->whenLoaded('job', fn () => new UpworkJobResource($this->job)),
            'can' => [
                'edit' => $editable,
                'approve' => $this->status === UpworkProposalStatus::Pending,
                'reject' => $editable,
                // Copy all and open in Upwork, the manual path.
                'send' => in_array($this->status, [UpworkProposalStatus::Approved, UpworkProposalStatus::Failed], true),
                'mark_sent' => in_array($this->status, UpworkProposalService::SENDABLE, true),
                'apply' => in_array($this->status, [UpworkProposalStatus::Approved, UpworkProposalStatus::Failed], true),
                'mark_not_sent' => in_array($this->status, [UpworkProposalStatus::NeedsConfirmation, UpworkProposalStatus::SubmissionUnknown], true),
            ],
        ];
    }
}
