<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

enum DocumentFolder: string
{
    use HasOptions;

    case BrandAssets = 'brand_assets';
    case Immersion = 'immersion';
    case Technical = 'technical';
    case Seo = 'seo';
    case Strategy = 'strategy';
    case Content = 'content';
    case Reports = 'reports';
    case Other = 'other';

    public function label(): string
    {
        return $this === self::Seo ? 'SEO' : ucfirst(str_replace('_', ' ', $this->value));
    }

    /** The portal files its own documents here, so every client has them. */
    public function isFixed(): bool
    {
        return in_array($this, [self::Content, self::Reports, self::Other], true);
    }
}
