<?php

namespace App\Jobs\Connectors;

use App\Services\Connectors\ClientDataService;

/** Yesterday's Analytics, Search Console and review figures of every client that has them connected. */
class ReadSearchFigures extends ConnectorStep
{
    public function handle(ClientDataService $data): void
    {
        if ($workspace = $this->workspace()) {
            $data->refreshAll($workspace, ClientDataService::FIGURES);
        }
    }
}
