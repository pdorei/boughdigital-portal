<?php

namespace App\Enums;

use App\Models\TrackedKeyword;

/** How a client's position on a keyword compares with its competitors. */
enum KeywordGap: string
{
    case Shared = 'shared';
    case Missing = 'missing';
    case Untapped = 'untapped';
    case Unique = 'unique';

    /** Worked out from the positions we have. Without them, the type the imported file gave. */
    public static function of(TrackedKeyword $keyword, ?int $position): ?self
    {
        $competitors = $keyword->competitor_positions ?? [];
        if (! $competitors) {
            return self::tryFrom((string) $keyword->gap_type);
        }
        $ranking = count(array_filter($competitors));

        return match (true) {
            $position !== null => $ranking ? self::Shared : self::Unique,
            $ranking === 0 => null,
            default => $ranking === count($competitors) ? self::Missing : self::Untapped,
        };
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public function hint(): string
    {
        return match ($this) {
            self::Shared => 'The client and a competitor rank',
            self::Missing => 'Every competitor ranks, the client does not',
            self::Untapped => 'Some competitors rank, the client does not',
            self::Unique => 'Only the client ranks',
        };
    }
}
