<?php

namespace App\Jobs\Connectors;

use App\Enums\PlatformIntegrationProvider;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\ServiceConnections;
use App\Services\Money\XeroLedger;

/** Income and bills that only exist in Xero, for the overview of income and costs. */
class ReadXeroLedger extends ConnectorStep
{
    public function handle(XeroLedger $ledger, ServiceConnections $connections): void
    {
        if (! ($workspace = $this->workspace()) || ! $connections->for(PlatformIntegrationProvider::Xero, $workspace->id)) {
            return;
        }
        try {
            $ledger->sync($workspace);
            $connections->note(PlatformIntegrationProvider::Xero, null, class_basename($this));
        } catch (ConnectorException $exception) {
            $connections->note(PlatformIntegrationProvider::Xero, $exception->getMessage(), class_basename($this));
        }
    }
}
