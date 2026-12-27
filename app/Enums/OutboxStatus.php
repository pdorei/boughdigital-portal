<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

enum OutboxStatus: string
{
    use HasOptions;

    case Waiting = 'waiting';
    case Approved = 'approved';
    case Held = 'held';
    case Sent = 'sent';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Waiting',
            self::Approved => 'Approved',
            self::Held => 'Held',
            self::Sent => 'Sent',
        };
    }
}
