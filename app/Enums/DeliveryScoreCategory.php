<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

/** Delivery scoring: five categories of 20, for the AI check and the Team Leader. */
enum DeliveryScoreCategory: string
{
    use HasOptions;

    case Structure = 'structure';
    case Grammar = 'grammar';
    case Eeat = 'eeat';
    case Uniqueness = 'uniqueness';
    case Brief = 'brief';

    public function label(): string
    {
        return match ($this) {
            self::Structure => 'Structure',
            self::Grammar => 'Grammar',
            self::Eeat => 'E-E-A-T',
            self::Uniqueness => 'Uniqueness',
            self::Brief => 'Brief',
        };
    }

    public const MAX = 20;

    /** What Bough's quality framework recommends for each tier. The Team Leader decides. */
    public static function action(int $total): string
    {
        return match (self::tier($total)) {
            'Tier 1' => 'Send a brief, positive note to the writer.',
            'Tier 2' => 'No particular action required.',
            'Tier 3' => "Review the writer's history. If this is a one-off issue, consider the \"Single Article Issue\" email.",
            default => "Review the writer's history. This score warrants the \"Single Article Issue\" email.",
        };
    }

    public static function tier(int $total): string
    {
        return match (true) {
            $total >= 90 => 'Tier 1',
            $total >= 75 => 'Tier 2',
            $total >= 60 => 'Tier 3',
            default => 'Tier 4',
        };
    }
}
