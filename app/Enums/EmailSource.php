<?php

namespace App\Enums;

/** Where we got the email address of a lead. */
enum EmailSource: string
{
    case ContactedUs = 'contacted_us';
    case Referral = 'referral';
    case Website = 'website';
    case Directory = 'directory';
    case Meeting = 'meeting';
    case ReceivedList = 'list';
    case Other = 'other';
    /** Set by the portal itself, and only while collecting addresses is switched on. */
    case Collected = 'collected';
    /** Added before the portal asked, or by a path that did not say. Blocks outreach until a person confirms it. */
    case Unknown = 'unknown';

    public function label(): string
    {
        return match ($this) {
            self::ContactedUs => 'They contacted us',
            self::Referral => 'Referral',
            self::Website => 'Their website, read by a person',
            self::Directory => 'Public directory or profile',
            self::Meeting => 'Met in person or on a call',
            self::ReceivedList => 'A list we received or bought',
            self::Other => 'Another source',
            self::Collected => 'Read from their website by the portal',
            self::Unknown => 'Unknown',
        };
    }

    /** What a person can choose. @return list<self> */
    public static function choices(): array
    {
        return array_values(array_filter(self::cases(), fn (self $source) => ! in_array($source, [self::Collected, self::Unknown], true)));
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $source) => ['value' => $source->value, 'label' => $source->label()], self::choices());
    }
}
