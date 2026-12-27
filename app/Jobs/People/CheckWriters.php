<?php

namespace App\Jobs\People;

use App\Jobs\WorkspaceStep;
use App\Services\People\WriterReviewService;

/** Notices a fallen average, scores that stay low after feedback, and three months without work. */
class CheckWriters extends WorkspaceStep
{
    public function __construct(int $workspaceId)
    {
        parent::__construct($workspaceId);
        $this->onQueue('reports');
    }

    public function handle(WriterReviewService $reviews): void
    {
        if ($workspace = $this->workspace()) {
            $reviews->notice($workspace);
        }
    }
}
