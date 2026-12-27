<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

enum ContentType: string
{
    use HasOptions;

    case Article = 'article';
    case Blog = 'blog';
    case LandingPage = 'landing_page';
    case CategoryPage = 'category_page';
    case Comparison = 'comparison';
    case Video = 'video';
    case Social = 'social';
    case Podcast = 'podcast';
    case Webcast = 'webcast';
    case Email = 'email';
    case WhitePaper = 'white_paper';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Article => 'Article',
            self::Blog => 'Blog',
            self::LandingPage => 'Landing page',
            self::CategoryPage => 'Category page',
            self::Comparison => 'Competitor comparison',
            self::Video => 'Video',
            self::Social => 'Social',
            self::Podcast => 'Podcast',
            self::Webcast => 'Webcast',
            self::Email => 'Email',
            self::WhitePaper => 'White paper',
            self::Other => 'Other',
        };
    }
}
