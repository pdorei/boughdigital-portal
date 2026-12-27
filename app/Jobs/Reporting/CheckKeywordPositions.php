<?php

namespace App\Jobs\Reporting;

use App\Jobs\WorkspaceStep;
use App\Services\Connectors\ClientDataService;
use App\Services\Reporting\PositionCheckService;

/** Measures due keyword positions. Runs only when Semrush is connected. */
class CheckKeywordPositions extends WorkspaceStep
{
    public function __construct(int $workspaceId)
    {
        parent::__construct($workspaceId);
        $this->onQueue('reports');
    }

    public function handle(PositionCheckService $positions, ClientDataService $data): void
    {
        if ($workspace = $this->workspace()) {
            // Campaigns first: what they measure is not measured again.
            $data->readCampaigns($workspace);
            $positions->checkDue($workspace);
        }
    }
}
