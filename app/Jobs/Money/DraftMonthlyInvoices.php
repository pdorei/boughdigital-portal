<?php

namespace App\Jobs\Money;

use App\Jobs\WorkspaceStep;
use App\Services\Money\InvoiceService;

/** Prepares next month's invoices as drafts. A person checks and issues them; nothing is sent. */
class DraftMonthlyInvoices extends WorkspaceStep
{
    public function __construct(int $workspaceId)
    {
        parent::__construct($workspaceId);
        $this->onQueue('reports');
    }

    public function handle(InvoiceService $invoices): void
    {
        if ($workspace = $this->workspace()) {
            $invoices->draftScheduled($workspace);
        }
    }
}
