<?php

namespace App\Jobs\Upwork;

use App\Services\Upwork\UpworkRunService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fires the Claude discovery task once. Never retried: the fire API has no
 * idempotency key, so a retry could start a second Claude session.
 */
class FireUpworkDiscovery implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    public int $uniqueFor = 300;

    public function __construct(public string $trigger = 'schedule')
    {
        $this->onQueue(config('upwork.queue'));
    }

    public function handle(UpworkRunService $runs): void
    {
        $runs->fire($this->trigger);
    }
}
