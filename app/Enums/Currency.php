<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

enum Currency: string
{
    use HasOptions;

    case Aud = 'AUD';
    case Eur = 'EUR';
    case Usd = 'USD';
    case Gbp = 'GBP';

    public function label(): string
    {
        return match ($this) {
            self::Aud => 'AUD',
            self::Eur => 'EUR',
            self::Usd => 'USD',
            self::Gbp => 'GBP',
        };
    }
}
