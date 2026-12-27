<?php

namespace App\Jobs;

use App\Contracts\RunsInWorkspace;
use App\Models\Workspace;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A scheduled step for one workspace. Only one waits or runs at a time per
 * workspace, and a failure in one workspace does not touch another. The
 * services use unique keys and locks, so repeating a step changes nothing.
 */
abstract class WorkspaceStep implements RunsInWorkspace, ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** Longer than every try together, so a lost lock frees itself. */
    public int $uniqueFor = 1800;

    public function __construct(public int $workspaceId) {}

    public function workspaceId(): int
    {
        return $this->workspaceId;
    }

    public function uniqueId(): string
    {
        return (string) $this->workspaceId;
    }

    /** The workspace, unless it was deactivated while the job waited. */
    protected function workspace(): ?Workspace
    {
        return Workspace::query()->where('is_active', true)->find($this->workspaceId);
    }
}
