<?php

namespace App\Jobs\Upwork;

use App\Contracts\RunsOnPlatform;
use App\Models\UpworkRun;
use App\Services\Upwork\UpworkJobDiscoveryService;
use App\Services\Upwork\UpworkManualCheckService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * One check for new jobs, then a scoring job per new Upwork job. A manual
 * check passes the id of its queued run row so the page can follow it. Not
 * retried: a failed or rate-limited check is started again by a person.
 */
class DiscoverUpworkJobs implements RunsOnPlatform, ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function __construct(public string $trigger = 'manual', public ?int $runId = null)
    {
        $this->onQueue(config('upwork.queue'));
    }

    /**
     * One lock per check, so a check that was never picked up does not
     * silently swallow the next one.
     */
    public function uniqueId(): string
    {
        return $this->runId ? 'run-'.$this->runId : $this->trigger;
    }

    public function handle(UpworkJobDiscoveryService $discovery, UpworkManualCheckService $checks): void
    {
        $run = $this->runId ? UpworkRun::query()->find($this->runId) : null;

        if ($this->runId && ! $run) {
            return;
        }

        try {
            $result = $discovery->run($this->trigger, $run);
        } catch (Throwable $exception) {
            // The check is marked failed; what it had already stored is still scored.
            if ($broken = $run ?? UpworkRun::query()->where('trigger', $this->trigger)->latest('id')->first()) {
                $checks->scoreLeftOver($broken);
            }

            throw $exception;
        }

        $checks->logFinished($result['run']);

        foreach ($result['new_job_ids'] as $jobId) {
            ScoreUpworkJob::dispatch($jobId);
        }
    }
}
