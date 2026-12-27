<?php

namespace App\Jobs\Connectors;

use App\Enums\IntegrationProvider;
use App\Services\Connectors\ClientDataService;

/** Both directions between the clients' tracker sheets and their calendars. */
class SyncTrackerSheets extends ConnectorStep
{
    public function handle(ClientDataService $data): void
    {
        if ($workspace = $this->workspace()) {
            $data->refreshAll($workspace, [IntegrationProvider::GoogleSheet]);
        }
    }
}
