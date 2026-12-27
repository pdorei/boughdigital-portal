<?php

namespace App\Enums;

use App\Services\Platform\PortalDefaults;

/** Where a social post is placed, always by a person. */
enum SocialPlatform: string
{
    case Facebook = 'facebook';
    case Instagram = 'instagram';
    case X = 'x';
    case LinkedIn = 'linkedin';

    public function label(): string
    {
        return match ($this) {
            self::Facebook => 'Facebook',
            self::Instagram => 'Instagram',
            self::X => 'X',
            self::LinkedIn => 'LinkedIn',
        };
    }

    /** The longest post in characters, from the documentation of each platform. Meta gives none for Facebook, so that one is a setting. */
    public function limit(): int
    {
        return match ($this) {
            self::Facebook => PortalDefaults::get('facebook_post_characters'),
            self::Instagram => 2200,
            self::X => 280,
            self::LinkedIn => 3000,
        };
    }

    /** X counts every link as 23 characters, and emoji and most scripts outside Latin as two. The browser counts the same way. */
    public function length(string $text): int
    {
        if ($this !== self::X) {
            return mb_strlen($text);
        }
        $text = preg_replace('~https?://\S+~u', str_repeat('x', 23), $text);
        preg_match_all('/\X/u', $text, $characters);

        return array_sum(array_map(fn (string $character) => preg_match('/[^\x{0000}-\x{10FF}\x{2000}-\x{200D}\x{2010}-\x{201F}\x{2032}-\x{2037}]/u', $character) ? 2 : mb_strlen($character), $characters[0]));
    }
}
