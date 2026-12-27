<?php

namespace App\Jobs\Money;

use App\Jobs\WorkspaceStep;
use App\Services\Money\InvoiceService;

/** Puts reminders for overdue invoices in the outbox, where the Team Leader approves them. */
class DraftInvoiceReminders extends WorkspaceStep
{
    public function __construct(int $workspaceId)
    {
        parent::__construct($workspaceId);
        $this->onQueue('reports');
    }

    public function handle(InvoiceService $invoices): void
    {
        if ($workspace = $this->workspace()) {
            $invoices->draftReminders($workspace);
        }
    }
}
