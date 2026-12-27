<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

/** Where a reader is when a planned piece reaches them. */
enum FunnelStage: string
{
    use HasOptions;

    case Awareness = 'awareness';
    case Consideration = 'consideration';
    case Decision = 'decision';
    case Retention = 'retention';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
