<?php

namespace App\Jobs\Messaging;

use App\Contracts\RunsInWorkspace;
use App\Models\InboxMessage;
use App\Services\Messaging\InboxService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class TriageMessage implements RunsInWorkspace, ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 150;

    public int $tries = 1;

    /** A second request while this one waits or runs is ignored. */
    public int $uniqueFor = 600;

    public function __construct(public int $workspaceId, public int $messageId)
    {
        $this->afterCommit();
    }

    public function workspaceId(): int
    {
        return $this->workspaceId;
    }

    public function uniqueId(): string
    {
        return (string) $this->messageId;
    }

    public function handle(InboxService $inbox): void
    {
        if ($message = InboxMessage::query()->with(['client', 'lead', 'workspace'])->find($this->messageId)) {
            $inbox->triage($message);
        }
    }
}
