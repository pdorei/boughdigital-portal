<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

/** Overdue is derived from the due date, never stored. */
enum InvoiceStatus: string
{
    use HasOptions;

    case Draft = 'draft';
    case Issued = 'issued';
    case Paid = 'paid';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Issued => 'Outstanding',
            self::Paid => 'Paid',
            self::Void => 'Void',
        };
    }
}
