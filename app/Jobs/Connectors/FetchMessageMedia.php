<?php

namespace App\Jobs\Connectors;

use App\Models\InboxMessage;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\WhatsAppMedia;
use App\Support\Tenancy\DatabaseContext;
use Throwable;

/** Brings the photo, document or voice note of a WhatsApp message into the portal. Meta keeps it for a limited time. */
class FetchMessageMedia extends ConnectorStep
{
    public function __construct(int $workspaceId, public int $messageId)
    {
        parent::__construct($workspaceId);
    }

    public function uniqueId(): string
    {
        return (string) $this->messageId;
    }

    public function handle(WhatsAppMedia $media): void
    {
        if ($this->workspace() && $message = $this->message()) {
            $media->fetch($message);
        }
    }

    public function failed(?Throwable $exception): void
    {
        DatabaseContext::forWorkspace($this->workspaceId, function () use ($exception) {
            $message = $this->message();
            if ($message?->media && $message->media['status'] !== 'stored') {
                app(WhatsAppMedia::class)->fail($message, $exception instanceof ConnectorException ? $exception->getMessage() : 'The file could not be read from WhatsApp.');
            }
        });
    }

    private function message(): ?InboxMessage
    {
        return InboxMessage::query()->where('workspace_id', $this->workspaceId)->find($this->messageId);
    }
}
