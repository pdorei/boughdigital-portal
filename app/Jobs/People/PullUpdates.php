<?php

namespace App\Jobs\People;

use App\Jobs\WorkspaceStep;
use App\Services\People\UpdatePuller;

class PullUpdates extends WorkspaceStep
{
    public function __construct(int $workspaceId)
    {
        parent::__construct($workspaceId);
        $this->onQueue('reports');
    }

    public function handle(UpdatePuller $updates): void
    {
        if ($workspace = $this->workspace()) {
            $updates->pull($workspace, self::class);
        }
    }
}
