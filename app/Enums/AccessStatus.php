<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

enum AccessStatus: string
{
    use HasOptions;

    case Granted = 'granted';
    case Requested = 'requested';
    case NotNeeded = 'not_needed';

    public function label(): string
    {
        return match ($this) {
            self::Granted => 'Granted',
            self::Requested => 'Requested',
            self::NotNeeded => 'Not needed',
        };
    }
}
