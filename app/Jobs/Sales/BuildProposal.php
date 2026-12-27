<?php

namespace App\Jobs\Sales;

use App\Contracts\RunsInWorkspace;
use App\Enums\ProposalStage;
use App\Models\LeadProposal;
use App\Services\Sales\ProposalService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class BuildProposal implements RunsInWorkspace, ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 180;

    public int $tries = 1;

    /** A second request while this one waits or runs is ignored. */
    public int $uniqueFor = 600;

    public function __construct(public int $workspaceId, public int $proposalId)
    {
        $this->onQueue('ai');
        $this->afterCommit();
    }

    public function workspaceId(): int
    {
        return $this->workspaceId;
    }

    public function uniqueId(): string
    {
        return (string) $this->proposalId;
    }

    public function handle(ProposalService $proposals): void
    {
        if ($proposal = LeadProposal::query()->with('lead')->find($this->proposalId)) {
            $proposals->build($proposal);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $open = LeadProposal::query()->whereKey($this->proposalId)->where('stage', '!=', ProposalStage::Ready);
        (clone $open)->whereNull('content')->update(['stage' => ProposalStage::Blocked, 'stage_note' => 'Preparing the proposal failed. Try again.']);
        // A page from before stays as it was.
        $open->whereNotNull('content')->update(['stage' => ProposalStage::Ready, 'stage_note' => 'Building the page again failed. The earlier text was kept.']);
    }
}
