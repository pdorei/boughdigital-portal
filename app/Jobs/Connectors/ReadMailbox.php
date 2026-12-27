<?php

namespace App\Jobs\Connectors;

use App\Enums\PlatformIntegrationProvider;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\GmailService;
use App\Services\Connectors\ServiceConnections;

/** New mail of the shared mailbox. The next run follows soon, so a failure is noted and not retried. */
class ReadMailbox extends ConnectorStep
{
    public function handle(GmailService $gmail, ServiceConnections $connections): void
    {
        if (! ($workspace = $this->workspace()) || ! $connections->allows('gmail.readonly', $workspace->id)) {
            return;
        }
        try {
            $gmail->poll($workspace);
            $connections->note(PlatformIntegrationProvider::Google, null, class_basename($this));
        } catch (ConnectorException $exception) {
            $connections->note(PlatformIntegrationProvider::Google, $exception->getMessage(), class_basename($this));
        }
    }
}
