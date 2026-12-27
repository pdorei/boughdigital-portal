<?php

namespace App\Jobs\Connectors;

use App\Enums\PlatformIntegrationProvider;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\ServiceConnections;
use App\Services\Connectors\XeroService;

/** Which invoices were paid according to Xero. */
class ReadXeroPayments extends ConnectorStep
{
    public function handle(XeroService $xero, ServiceConnections $connections): void
    {
        if (! ($workspace = $this->workspace()) || ! $connections->for(PlatformIntegrationProvider::Xero, $workspace->id)) {
            return;
        }
        try {
            $xero->readPayments($workspace);
            $connections->note(PlatformIntegrationProvider::Xero, null, class_basename($this));
        } catch (ConnectorException $exception) {
            $connections->note(PlatformIntegrationProvider::Xero, $exception->getMessage(), class_basename($this));
        }
    }
}
