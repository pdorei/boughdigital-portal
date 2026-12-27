<?php

namespace App\Jobs\Connectors;

use App\Services\Reporting\DomainSnapshotService;

/** This month's search figures of the clients and their competitors, as far as they are still missing. */
class TakeDomainSnapshots extends ConnectorStep
{
    public int $tries = 1;

    public function handle(DomainSnapshotService $snapshots): void
    {
        if ($workspace = $this->workspace()) {
            $snapshots->takeMissing($workspace);
        }
    }
}
