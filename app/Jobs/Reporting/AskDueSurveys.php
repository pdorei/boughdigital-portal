<?php

namespace App\Jobs\Reporting;

use App\Jobs\WorkspaceStep;
use App\Services\Reporting\SurveyService;

/** Proposes due surveys to the Team Leader of each client, who decides whether they open. */
class AskDueSurveys extends WorkspaceStep
{
    public function __construct(int $workspaceId)
    {
        parent::__construct($workspaceId);
        $this->onQueue('reports');
    }

    public function handle(SurveyService $surveys): void
    {
        if ($workspace = $this->workspace()) {
            $surveys->askDue($workspace);
        }
    }
}
