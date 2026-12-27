<?php

namespace App\Jobs\Upwork;

use App\Contracts\RunsOnPlatform;
use App\Services\Upwork\UpworkActivityService;
use App\Services\Upwork\UpworkCapabilities;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Validation\ValidationException;

/** Reads the capabilities that are open and due. With the default settings none is, so no call is made. */
class ReadUpworkActivity implements RunsOnPlatform, ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    /** A stopped worker blocks the next read for 15 minutes at most. */
    public int $uniqueFor = 900;

    public function __construct()
    {
        $this->onQueue(config('upwork.queue'));
    }

    public function handle(UpworkCapabilities $capabilities, UpworkActivityService $activity): void
    {
        $capabilities->renewCheck();
        foreach (UpworkCapabilities::allowed() as $name) {
            if (! $capabilities->isDue($name)) {
                continue;
            }
            try {
                $activity->read($name);
            } catch (ValidationException) {
                // The reason is stored on the capability and shown to the Super Admin.
            }
        }
    }
}
