<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

enum UpworkRunStatus: string
{
    use HasOptions;

    // A manual check waiting for the queue worker.
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
    // Finished, but some searches or detail calls failed or returned partial data.
    case Partial = 'partial';
    case RateLimited = 'rate_limited';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::RateLimited => 'Rate limited',
            self::Partial => 'Completed with errors',
            default => ucfirst($this->value),
        };
    }

    /**
     * Statuses counted as "Errors today" on the overview.
     *
     * @return list<self>
     */
    public static function withErrors(): array
    {
        return [self::Failed, self::RateLimited, self::Partial];
    }
}
