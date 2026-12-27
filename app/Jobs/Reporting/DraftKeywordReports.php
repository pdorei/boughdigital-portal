<?php

namespace App\Jobs\Reporting;

use App\Jobs\WorkspaceStep;
use App\Services\Reporting\KeywordReportService;

/** Puts due keyword reports in the outbox, where the Team Leader approves them. */
class DraftKeywordReports extends WorkspaceStep
{
    public function __construct(int $workspaceId)
    {
        parent::__construct($workspaceId);
        $this->onQueue('reports');
    }

    public function handle(KeywordReportService $reports): void
    {
        if ($workspace = $this->workspace()) {
            $reports->draftDue($workspace);
        }
    }
}
