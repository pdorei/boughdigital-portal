<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

enum BillingModel: string
{
    use HasOptions;

    case Retainer = 'retainer';
    case PayPerPiece = 'pay_per_piece';

    public function label(): string
    {
        return match ($this) {
            self::Retainer => 'Retainer',
            self::PayPerPiece => 'Pay per piece',
        };
    }
}
