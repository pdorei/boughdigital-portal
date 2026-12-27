<?php

namespace App\Jobs\Connectors;

use App\Jobs\WorkspaceStep;

/** Work with an outside service. It can be slow, so it has its own queue and never holds up the rest. */
abstract class ConnectorStep extends WorkspaceStep
{
    public int $timeout = 600;

    public function __construct(int $workspaceId)
    {
        parent::__construct($workspaceId);
        $this->onQueue('connectors');
    }
}
