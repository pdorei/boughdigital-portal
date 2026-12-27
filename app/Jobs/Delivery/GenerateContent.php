<?php

namespace App\Jobs\Delivery;

use App\Contracts\RunsInWorkspace;
use App\Services\Delivery\ContentGenerator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Writes one brief, draft or content plan. The record it works on makes a second run harmless. */
class GenerateContent implements RunsInWorkspace, ShouldQueue
{
    use Queueable;

    public int $timeout = 290;

    public int $tries = 1;

    public function __construct(public int $workspaceId, public int $generationId)
    {
        $this->onQueue('ai');
        $this->afterCommit();
    }

    public function workspaceId(): int
    {
        return $this->workspaceId;
    }

    public function handle(ContentGenerator $generator): void
    {
        $generator->run($this->generationId);
    }

    public function failed(?Throwable $exception): void
    {
        app(ContentGenerator::class)->fail($this->generationId, 'Something went wrong while writing. Nothing was changed. Try again.');
    }
}
