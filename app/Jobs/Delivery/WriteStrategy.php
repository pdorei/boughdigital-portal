<?php

namespace App\Jobs\Delivery;

use App\Contracts\RunsInWorkspace;
use App\Services\Clients\Strategy\StrategyWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Writes one part of a content strategy and queues the next. */
class WriteStrategy implements RunsInWorkspace, ShouldQueue
{
    use Queueable;

    public int $timeout = 290;

    public int $tries = 1;

    public function __construct(public int $workspaceId, public int $generationId, public int $part)
    {
        $this->onQueue('ai');
        $this->afterCommit();
    }

    public function workspaceId(): int
    {
        return $this->workspaceId;
    }

    public function handle(StrategyWriter $writer): void
    {
        $writer->write($this->generationId, $this->part);
    }

    public function failed(?Throwable $exception): void
    {
        app(StrategyWriter::class)->fail($this->generationId, 'Something went wrong while writing. Start again to continue where it stopped.');
    }
}
