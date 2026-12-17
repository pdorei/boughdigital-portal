<?php

namespace App\Jobs\Upwork;

use App\Models\UpworkJob;
use App\Services\Upwork\UpworkProposalService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Drafts a proposal for an accepted job. The draft waits for a person to
 * approve it; nothing is submitted to Upwork.
 */
class GenerateUpworkProposal implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    /** One per Upwork job at a time, so a catch-up never doubles the work. */
    public int $uniqueFor = 900;

    public function uniqueId(): string
    {
        return (string) $this->upworkJobId;
    }

    public function __construct(public int $upworkJobId, public bool $humanApproved = false)
    {
        $this->onQueue(config('upwork.queue'));
    }

    public function handle(UpworkProposalService $proposals): void
    {
        $job = UpworkJob::query()->find($this->upworkJobId);

        if (! $job) {
            return;
        }

        $result = $proposals->generate($job, $this->humanApproved);

        if ($result['tokens'] > 0 && $job->run) {
            $job->run->increment('claude_tokens_used', $result['tokens']);
        }
    }
}
