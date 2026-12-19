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

        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'bid_type' => $this->bid_type->value,
            // Upwork's job type (hourly or fixed); null when job details were not fetched.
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
            'submission_error' => $this->submission_error,
            'created_at' => $this->created_at?->toISOString(),
            'job' => $this->whenLoaded('job', fn () => new UpworkJobResource($this->job)),
            'can' => [
                'edit' => $open,
                'approve' => $this->status === UpworkProposalStatus::Pending,
                'reject' => $open,
                'send' => $this->status === UpworkProposalStatus::Approved,
                // A hint for showing the Apply button; the server checks every gate again.
                'apply' => $this->status === UpworkProposalStatus::Approved && app(UpworkApplyService::class)->enabled(),
            ],
        ];
    }
}
