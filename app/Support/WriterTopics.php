<?php

namespace App\Support;

use App\Enums\ContentType;
use Illuminate\Support\Str;

/** Finds the line of the writer preferences form that belongs to a client's industry or a piece's type. */
class WriterTopics
{
    private const TYPES = [
        ContentType::Article->value => 'Blogs (under 2,000 words)',
        ContentType::Blog->value => 'Blogs (under 2,000 words)',
        ContentType::LandingPage->value => 'Landing Page',
        ContentType::CategoryPage->value => 'Category Descriptions',
        ContentType::WhitePaper->value => 'eBook/ White Papers',
        ContentType::Email->value => 'Emails',
        ContentType::Social->value => 'Social Media',
    ];

    /** From this length on an article is what the form calls a pillar post. */
    private const LONG = 2000;

    /** Other words clients use for a sector, matched on the start of a word. */
    private const WORDS = [
        'Banking/ Finance' => ['financ', 'bank', 'accounting', 'accountan', 'mortgage', 'loan', 'invest', 'fintech', 'tax'],
        'Business/ Entrepreneurship' => ['startup', 'consult', 'coaching'],
        'Crypto/ Forex' => ['blockchain', 'bitcoin', 'trading'],
        'Cars/ Automotives' => ['automotive', 'vehicle', 'garage', 'mechanic'],
        'DIY/ Home' => ['furniture', 'interior', 'garden', 'renovat', 'builder', 'construction', 'roofing', 'cleaning'],
        'Ecommerce' => ['e-commerce', 'online shop', 'online store'],
        'Education/ Learning' => ['school', 'university', 'training', 'tutor', 'course'],
        'Electrical/ HVAC/ Utilities' => ['electric', 'plumb', 'heating', 'energy', 'solar', 'air conditioning'],
        'Entertainment/ Arts' => ['music', 'film', 'event', 'theatre'],
        'Fashion' => ['clothing', 'apparel', 'jewel'],
        'Food & Drink' => ['restaurant', 'cafe', 'catering', 'hospitality', 'beverage'],
        'Gaming' => ['casino', 'video game', 'esports'],
        'Government/ Politics' => ['public sector', 'council', 'non-profit', 'charity'],
        'Health & Beauty' => ['health', 'medical', 'dental', 'dentist', 'clinic', 'wellness', 'cosmetic', 'pharma', 'physio', 'salon'],
        'Legal/ Professional Services' => ['law', 'lawyer', 'solicitor', 'attorney', 'legal'],
        'Marketing/ Advertising' => ['seo', 'agency', 'public relations'],
        'News/ Journalism' => ['media', 'publishing'],
        'Pets/ Animals' => ['veterinar', 'vet', 'dog', 'cat'],
        'Real Estate/ Property' => ['realt', 'letting', 'estate agent'],
        'Recruitment' => ['staffing', 'human resources', 'hr'],
        'Sports' => ['fitness', 'gym'],
        'Technology B2B (IT, hosting)' => ['software', 'saas', 'cloud', 'cyber', 'it services', 'technology'],
        'Technology B2C (electronics)' => ['gadget', 'phone', 'consumer electronics'],
        'Transport' => ['logistic', 'freight', 'shipping', 'courier'],
        'Travel' => ['tourism', 'hotel', 'airline', 'holiday'],
    ];

    /** Short words that would otherwise match the start of longer ones. */
    private const WHOLE = ['law', 'vet', 'dog', 'cat', 'hr', 'seo', 'tax', 'phone'];

    /** @return list<string> */
    public static function sectors(): array
    {
        return array_values(array_diff(config('writer_preferences')['Industry sector'], ['Other']));
    }

    public static function sector(?string $industry): ?string
    {
        $text = Str::lower(Str::squish((string) $industry));
        if ($text === '') {
            return null;
        }
        $sectors = self::sectors();
        foreach ($sectors as $sector) {
            if (Str::lower($sector) === $text) {
                return $sector;
            }
        }
        foreach ($sectors as $sector) {
            $names = array_filter(array_map(trim(...), preg_split('~[/&(),]+~', Str::lower($sector))), fn ($name) => mb_strlen($name) > 3);
            foreach ([...$names, ...self::WORDS[$sector] ?? []] as $word) {
                if (preg_match('/(?<![\p{L}])'.preg_quote($word, '/').(in_array($word, self::WHOLE, true) ? '(?![\p{L}])' : '').'/u', $text)) {
                    return $sector;
                }
            }
        }

        return null;
    }

    /** Null for work the form does not ask about, such as a video. */
    public static function type(?string $type, ?int $words = null): ?string
    {
        if (in_array($type, [ContentType::Article->value, ContentType::Blog->value], true) && $words >= self::LONG) {
            return 'Pillar Post/ Skyscraper';
        }

        return self::TYPES[$type] ?? collect(config('writer_preferences')['Content type'])->first(fn (string $item) => Str::lower($item) === Str::lower(Str::headline((string) $type)));
    }
}
