<?php

namespace App\Http\Resources\Upwork;

use App\Enums\UpworkProposalStatus;
use App\Models\UpworkProposal;
use App\Services\Upwork\UpworkApplyService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin UpworkProposal
 */
class UpworkProposalResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $open = in_array($this->status, [UpworkProposalStatus::Pending, UpworkProposalStatus::Approved], true);
        $apply = app(UpworkApplyService::class);
        $applyEnabled = $apply->enabled();

        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'bid_type' => $this->bid_type->value,
            // The job type Upwork confirmed in the job details (hourly or fixed); null when not confirmed.
            'proposal_type' => $this->proposal_type,
            // The public Upwork job link (used in the drawer and the Apply confirm modal).
            'client_url' => $this->relationLoaded('job') ? $this->job?->url : null,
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
            'upwork_proposal_id' => $this->upwork_proposal_id,
            // What Upwork reported after sending; null while reading is off.
            'activity' => $this->upwork_state || $this->upwork_room_id ? [
                'state' => $this->upwork_state, 'contract' => $this->upwork_contract_state, 'replied_at' => $this->client_replied_at?->toISOString(), 'has_room' => $this->upwork_room_id !== null,
            ] : null,
            'submission_error' => $this->submission_error,
            'submission_checked_at' => $this->submission_checked_at?->toISOString(),
            'submission_checked_by' => $this->whenLoaded('checker', fn () => $this->checker?->only(['id', 'name'])),
            // Why Send to Upwork is not possible for this proposal (status, bid,
            // job type, changed since approval); null when it can be tried.
            'apply_blocked_reason' => $applyEnabled && $this->status === UpworkProposalStatus::Approved ? $apply->proposalBlockedReason($this->resource) : null,
            // Client-safe samples offered to Claude for this draft, to attach in Upwork.
            'samples' => $this->whenLoaded('samples', fn () => UpworkSampleResource::collection($this->samples)),
            // Where this proposal is counted as a lead; null when it is not.
            'lead' => $this->whenLoaded('lead', fn () => $this->lead ? ['id' => $this->lead->id, 'status' => $this->lead->status->label(), 'workspace' => $this->lead->workspace->only(['name', 'slug'])] : null),
            'created_at' => $this->created_at?->toISOString(),
            'job' => $this->whenLoaded('job', fn () => new UpworkJobResource($this->job)),
            'can' => [
                'edit' => $open,
                'approve' => $this->status === UpworkProposalStatus::Pending || $this->resource->needsReapproval(),
                'reject' => $open,
                'send' => $this->status === UpworkProposalStatus::Approved,
                'add_lead' => $this->resource->relationLoaded('lead') && ! $this->lead && ! in_array($this->status, [UpworkProposalStatus::Rejected, UpworkProposalStatus::Expired], true),
                // A hint for showing the Apply button; the server checks every gate again.
                'apply' => $this->status === UpworkProposalStatus::Approved && $applyEnabled,
                // "It was sent" / "It wasn't sent" after an unknown outcome.
                'resolve' => $this->status === UpworkProposalStatus::SubmissionUnknown,
            ],
        ];
    }
}
