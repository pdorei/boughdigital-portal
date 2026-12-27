<?php

namespace App\Jobs\Sales;

use App\Jobs\WorkspaceStep;
use App\Models\Lead;
use App\Models\User;
use App\Services\Sales\ProposalService;

/** Puts imported leads in the proposal queue. Repeating it changes nothing: a lead has one page. */
class PrepareProposals extends WorkspaceStep
{
    /** Below the limit of the worker for this queue. */
    public int $timeout = 170;

    /** @param list<int> $leadIds */
    public function __construct(int $workspaceId, public int $userId, public array $leadIds)
    {
        parent::__construct($workspaceId);
        $this->afterCommit();
    }

    /** Every part of an import has its own turn. */
    public function uniqueId(): string
    {
        return $this->workspaceId.':'.$this->leadIds[0];
    }

    public function handle(ProposalService $proposals): void
    {
        $user = User::query()->find($this->userId);
        // Somebody can lose the permission while the import waits.
        if (! ($workspace = $this->workspace()) || ! $user?->hasPermission('sales.proposals.create', $workspace)) {
            return;
        }
        Lead::query()->whereBelongsTo($workspace)->whereKey($this->leadIds)->orderBy('id')->each(fn (Lead $lead) => $proposals->queue($lead, $user, automatic: true));
    }
}
