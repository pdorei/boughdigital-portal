<?php

namespace App\Jobs\Connectors;

use App\Models\Client;
use App\Models\User;
use App\Services\Notifications\PortalNotifier;
use App\Services\Reporting\KeywordGapService;
use App\Services\Semrush\SemrushException;

/** Each search costs Semrush units, so it runs once and is not repeated by itself. */
class FindKeywordGap extends ConnectorStep
{
    public int $tries = 1;

    public function __construct(int $workspaceId, public int $clientId, public int $userId)
    {
        parent::__construct($workspaceId);
    }

    public function uniqueId(): string
    {
        return "$this->workspaceId:$this->clientId";
    }

    public function handle(KeywordGapService $gap, PortalNotifier $notifier): void
    {
        $user = User::query()->find($this->userId);
        $client = $this->workspace() ? Client::query()->where('workspace_id', $this->workspaceId)->find($this->clientId) : null;
        // Somebody can lose the permission or the client while the search waits.
        if (! $client || ! $user?->hasPermission('reporting.performance.update', $client->workspace_id) || ! $user->can('view', $client)) {
            return;
        }
        try {
            $new = $gap->find($client, $user);
            $text = $new ? "Keyword gap of $client->name: $new new keywords." : "Keyword gap of $client->name: no new keywords.";
        } catch (SemrushException $exception) {
            $text = "The keyword gap of $client->name could not be read. {$exception->getMessage()}";
        }
        $notifier->send($this->workspaceId, [$user->id], 'keywords.gap', $text, "performance?client=$client->id&tab=gap", "$client->id:".now()->getTimestampMs());
    }
}
