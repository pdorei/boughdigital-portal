<?php

namespace App\Jobs\Connectors;

use App\Models\ClientIntegration;
use App\Services\Connectors\ClientDataService;

/** One connection of one client, because somebody asked for it now. */
class RefreshIntegration extends ConnectorStep
{
    public function __construct(int $workspaceId, public int $integrationId)
    {
        parent::__construct($workspaceId);
    }

    public function uniqueId(): string
    {
        return "$this->workspaceId:$this->integrationId";
    }

    public function handle(ClientDataService $data): void
    {
        $integration = $this->workspace() ? ClientIntegration::query()->where('workspace_id', $this->workspaceId)->whereNotNull('credentials')->with('client')->find($this->integrationId) : null;
        if ($integration) {
            $data->refresh($integration);
        }
    }
}
