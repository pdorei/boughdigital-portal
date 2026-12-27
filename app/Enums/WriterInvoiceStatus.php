<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

enum WriterInvoiceStatus: string
{
    use HasOptions;

    case Matched = 'matched';
    case Check = 'check';
    case Queried = 'queried';
    case Approved = 'approved';

    public function label(): string
    {
        return match ($this) {
            self::Matched => 'Matches',
            self::Check => 'Check difference',
            self::Queried => 'Queried',
            self::Approved => 'Approved for payment',
        };
    }
}
