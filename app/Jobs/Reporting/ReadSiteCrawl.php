<?php

namespace App\Jobs\Reporting;

use App\Contracts\RunsInWorkspace;
use App\Services\Audits\SiteCrawlService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Reads one uploaded crawl. All of it is stored or nothing, so a stopped run leaves no half crawl. */
class ReadSiteCrawl implements RunsInWorkspace, ShouldQueue
{
    use Queueable;

    public int $timeout = 290;

    public int $tries = 1;

    public function __construct(public int $workspaceId, public int $crawlId)
    {
        $this->onQueue('reports');
        $this->afterCommit();
    }

    public function workspaceId(): int
    {
        return $this->workspaceId;
    }

    public function handle(SiteCrawlService $crawls): void
    {
        $crawls->run($this->crawlId);
    }

    public function failed(?Throwable $exception): void
    {
        app(SiteCrawlService::class)->fail($this->crawlId, 'The file could not be read. Export it again and upload it once more.');
    }
}
