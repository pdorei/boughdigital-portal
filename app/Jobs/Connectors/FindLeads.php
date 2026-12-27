<?php

namespace App\Jobs\Connectors;

use App\Models\User;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\PlacesSearch;
use App\Services\Notifications\PortalNotifier;

/** A search of the lead finder. It costs money per search, so it runs once and is not repeated by itself. */
class FindLeads extends ConnectorStep
{
    public int $tries = 1;

    public function __construct(int $workspaceId, public int $userId, public string $query, public int $count, public int $salesTypeId, public bool $prepare = false)
    {
        parent::__construct($workspaceId);
    }

    public function handle(PlacesSearch $places, PortalNotifier $notifier): void
    {
        $user = User::query()->find($this->userId);
        // Somebody can lose the permission while the search waits.
        if (! ($workspace = $this->workspace()) || ! $user?->hasPermission('sales.finder.run', $workspace)) {
            return;
        }
        try {
            $places->run($workspace, $user, $this->query, $this->count, $this->salesTypeId, $this->prepare);
        } catch (ConnectorException $exception) {
            $notifier->send($workspace->id, [$user->id], 'leads.found', "The search \"$this->query\" stopped: {$exception->getMessage()}", 'sales', $user->id.':'.now()->getTimestampMs());
        }
    }
}
