<?php

namespace App\Jobs\Notifications;

use App\Contracts\RunsInWorkspace;
use App\Services\Notifications\NotificationCopies;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Copies of one notification. Tried once: a missed copy is still in the portal, a repeated one is noise. */
class SendNotificationCopies implements RunsInWorkspace, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    /** @param list<int> $userIds */
    public function __construct(public int $workspaceId, public array $userIds, public string $text, public ?string $path, public bool $slack = true)
    {
        $this->afterCommit();
    }

    public function workspaceId(): int
    {
        return $this->workspaceId;
    }

    public function handle(NotificationCopies $copies): void
    {
        $copies->send($this->workspaceId, $this->userIds, $this->text, $this->path, $this->slack);
    }
}
