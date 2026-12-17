<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

enum UpworkRunStatus: string
{
    use HasOptions;

    // The Claude discovery task was fired and has not finished yet.
    case Fired = 'fired';
    case Completed = 'completed';
    case Partial = 'partial';
    case RateLimited = 'rate_limited';
    case Failed = 'failed';
    // Laravel could not fire the task (it may or may not have started).
    case FireFailed = 'fire_failed';
    // No finish_upwork_run arrived in time.
    case TimedOut = 'timed_out';
    // Runs from the retired direct-API flow.
    case Running = 'running';

    public function label(): string
    {
        return match ($this) {
            self::Fired => 'Running in Claude',
            self::RateLimited => 'Rate limited',
            self::FireFailed => 'Could not start',
            self::TimedOut => 'Timed out',
            default => ucfirst($this->value),
        };
    }

    public function isOpen(): bool
    {
        return $this === self::Fired;
    }

    /**
     * Statuses the discovery task may report through finish_upwork_run.
     *
     * @return list<string>
     */
    public static function reportable(): array
    {
        return [self::Completed->value, self::Partial->value, self::RateLimited->value, self::Failed->value];
    }
}
