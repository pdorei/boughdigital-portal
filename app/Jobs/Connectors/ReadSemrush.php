<?php

namespace App\Jobs\Connectors;

use App\Models\Client;
use App\Models\User;
use App\Services\Notifications\PortalNotifier;
use App\Services\Reporting\KeywordGapService;
use App\Services\Reporting\PositionCheckService;
use App\Services\Semrush\SemrushException;

/** What a client ranks for now, or ideas around a topic. It costs units, so it is not repeated by itself. */
class ReadSemrush extends ConnectorStep
{
    public int $tries = 1;

    public function __construct(int $workspaceId, public int $clientId, public int $userId, public ?string $topic = null)
    {
        parent::__construct($workspaceId);
    }

    public function uniqueId(): string
    {
        return "$this->workspaceId:$this->clientId:".md5((string) $this->topic);
    }

    public function handle(PositionCheckService $positions, KeywordGapService $keywords, PortalNotifier $notifier): void
    {
        $user = User::query()->find($this->userId);
        $client = $this->workspace() ? Client::query()->where('workspace_id', $this->workspaceId)->find($this->clientId) : null;
        // Somebody can lose the permission or the client while this waits.
        if (! $client || ! $user?->hasPermission('reporting.performance.update', $client->workspace_id) || ! $user->can('view', $client)) {
            return;
        }
        try {
            if ($this->topic !== null) {
                $new = $keywords->ideas($client, $user, $this->topic);
                $text = "Keyword ideas for $client->name: $new new keywords about \"$this->topic\".";
            } else {
                $positions->read($client);
                $text = "The keywords of $client->name were read from Semrush.";
            }
        } catch (SemrushException $exception) {
            $text = "Semrush could not be read for $client->name. {$exception->getMessage()}";
        }
        $notifier->send($this->workspaceId, [$user->id], 'keywords.semrush', $text, "performance?client=$client->id", "$client->id:".now()->getTimestampMs());
    }
}
