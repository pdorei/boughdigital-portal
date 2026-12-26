<?php

namespace App\Enums;

use App\Enums\Concerns\HasOptions;

/**
 * What kind of work a sample in the Upwork profile shows.
 */
enum UpworkSampleFormat: string
{
    use HasOptions;

    case Article = 'article';
    case BlogPost = 'blog_post';
    case LandingPage = 'landing_page';
    case WebsiteCopy = 'website_copy';
    case Website = 'website';
    case CaseStudy = 'case_study';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Article => 'Article',
            self::BlogPost => 'Blog post',
            self::LandingPage => 'Landing page',
            self::WebsiteCopy => 'Website copy',
            self::Website => 'Website build',
            self::CaseStudy => 'Case study',
            self::Other => 'Other',
        };
    }
}
