<?php

namespace App\Jobs\Sales;

use App\Jobs\WorkspaceStep;
use App\Services\Sales\OutreachService;

/** Plans the day and sends the next outreach email that is due. Never repeated after a failure: the next minute has its own run. */
class SendDueOutreach extends WorkspaceStep
{
    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 300;

    public function __construct(int $workspaceId)
    {
        parent::__construct($workspaceId);
        $this->onQueue('outreach');
    }

    public function handle(OutreachService $outreach): void
    {
        if ($workspace = $this->workspace()) {
            $outreach->queueFollowUps($workspace);
            $outreach->plan($workspace);
            $outreach->sendDue($workspace);
        }
    }
}
