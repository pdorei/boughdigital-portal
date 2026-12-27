<?php

namespace App\Services\Audits;

/**
 * The fixed rules an uploaded crawl is checked with. A rule is only used when
 * the file has its columns; otherwise the result says "not checked", never
 * zero. Text rules look at pages that answer with 200, are HTML and may be
 * indexed. The limits are listed in docs/website-audits.md.
 */
final class CrawlRules
{
    public const TITLE_MAX = 60;

    public const TITLE_MIN = 30;

    public const DESCRIPTION_MAX = 160;

    public const THIN_WORDS = 300;

    public const DEEP = 3;

    public const SLOW_SECONDS = 1.0;

    public const LARGE_IMAGE_BYTES = 200 * 1024;

    /** Field => the names of its column in a Screaming Frog export. */
    public const COLUMNS = [
        'url' => ['address', 'url'], 'type' => ['content type', 'content'], 'status' => ['status code'], 'indexability' => ['indexability'], 'robots' => ['meta robots 1'], 'title' => ['title 1'], 'description' => ['meta description 1'],
        'h1' => ['h1-1'], 'h1_second' => ['h1-2'], 'words' => ['word count'], 'depth' => ['crawl depth'], 'inlinks' => ['inlinks'], 'response' => ['response time'], 'hash' => ['hash'], 'size' => ['size (bytes)', 'size'],
    ];

    public const SEVERITIES = ['high' => 'High', 'medium' => 'Medium', 'low' => 'Low'];

    /** @return array<string, array{severity: string, label: string, why: string, fix: string, needs: list<string>}> in order of importance */
    public static function all(): array
    {
        $rule = fn (string $severity, string $label, string $why, string $fix, string ...$needs) => compact('severity', 'label', 'why', 'fix', 'needs');

        return [
            'server_error' => $rule('high', 'Pages with a server error (5xx)', 'Visitors and Google cannot open these pages.', 'Find the cause in the server log and repair the page.', 'status'),
            'not_found' => $rule('high', 'Pages that do not exist or refuse access (4xx)', 'Links on the site lead to a dead end.', 'Restore the page, redirect it to the best match, or remove the links to it.', 'status'),
            'no_response' => $rule('high', 'Pages without an answer', 'The crawler got no answer, or the page was blocked.', 'Open the address by hand. Check blocking rules, timeouts and the certificate.', 'status'),
            'title_missing' => $rule('high', 'Pages without a title', 'Google shows the title in its results and uses it to understand the page.', 'Write a title of 30 to 60 characters with the main keyword.', 'title'),
            'not_indexable' => $rule('medium', 'Pages Google may not index', 'These pages open normally but are kept out of Google by a noindex, a canonical or robots.txt.', 'Check that each one is meant to stay out. Remove the block where it is not.', 'status', 'type', 'indexability'),
            'redirect' => $rule('medium', 'Addresses that redirect (3xx)', 'Links on the site still use an old address.', 'Change the links on the site to the final address.', 'status'),
            'insecure' => $rule('medium', 'Pages opened without https', 'Browsers mark these pages as not secure.', 'Redirect http to https and change the links.', 'url'),
            'title_duplicate' => $rule('medium', 'Pages that share a title', 'Google cannot tell from the title which page to show.', 'Give each page its own title.', 'title'),
            'h1_missing' => $rule('medium', 'Pages without a main heading (H1)', 'The main heading tells visitors and Google what the page is about.', 'Add one H1 that describes the page.', 'h1'),
            'description_missing' => $rule('medium', 'Pages without a meta description', 'Google then picks a piece of the page itself for its results.', 'Write a description of up to 160 characters.', 'description'),
            'thin' => $rule('medium', 'Pages with fewer than 300 words', 'A short page may say too little to answer a search. Some pages, such as a contact page, can stay short.', 'Add useful text, or join the page with a related one.', 'words'),
            'content_duplicate' => $rule('medium', 'Pages with exactly the same content', 'Google shows only one of them.', 'Keep one page and redirect the others or point their canonical to it.', 'hash'),
            'slow' => $rule('medium', 'Pages that take more than 1 second to answer', 'Slow pages lose visitors.', 'Check hosting, caching and heavy plugins.', 'response'),
            'orphan' => $rule('medium', 'Pages no other page links to', 'Visitors and Google find these pages only by chance.', 'Link to them from related pages or the menu.', 'inlinks'),
            'title_long' => $rule('low', 'Titles longer than 60 characters', 'Google may cut the end off.', 'Shorten the title and keep the main keyword at the start.', 'title'),
            'title_short' => $rule('low', 'Titles shorter than 30 characters', 'There is room to say more.', 'Add what makes the page useful, the place or the brand.', 'title'),
            'description_duplicate' => $rule('low', 'Pages that share a meta description', 'The results in Google look the same for different pages.', 'Write a description for each page.', 'description'),
            'description_long' => $rule('low', 'Meta descriptions longer than 160 characters', 'Google may cut the end off.', 'Shorten the description.', 'description'),
            'h1_multiple' => $rule('low', 'Pages with more than one main heading (H1)', 'It is less clear what the page is about.', 'Keep one H1 and make the others H2.', 'h1', 'h1_second'),
            'deep' => $rule('low', 'Pages more than 3 clicks from the home page', 'Pages that are hard to reach get less attention.', 'Link to important pages higher up on the site.', 'depth'),
            'large_image' => $rule('low', 'Images larger than 200 KB', 'Large images make pages slow.', 'Make the images smaller and save them as WebP.', 'type', 'size'),
        ];
    }

    /**
     * What is wrong with one row. Duplicates need every row and are found afterwards.
     *
     * @param  array<string, ?string>  $row  field => value; a column the file does not have is absent
     * @return array{checked: bool, issues: list<string>}
     */
    public static function check(array $row): array
    {
        $has = fn (string $field) => array_key_exists($field, $row);
        $number = fn (string $field) => is_numeric($row[$field] ?? null) ? (float) $row[$field] : null;
        $length = fn (string $field) => mb_strlen(trim((string) ($row[$field] ?? '')));
        $status = $number('status');
        $type = mb_strtolower((string) ($row['type'] ?? ''));
        $html = $has('type') ? str_contains($type, 'html') : true;
        $open = ! $has('status') || $status === 200.0;
        $blocked = $has('indexability') ? mb_strtolower(trim((string) $row['indexability'])) === 'non-indexable' : str_contains(mb_strtolower((string) ($row['robots'] ?? '')), 'noindex');
        $checked = $html && $open && ! $blocked;
        $found = [
            'server_error' => $status >= 500, 'not_found' => $status >= 400 && $status < 500, 'redirect' => $status >= 300 && $status < 400, 'no_response' => $status === 0.0,
            'insecure' => str_starts_with(mb_strtolower((string) $row['url']), 'http://'), 'not_indexable' => $has('type') && $has('indexability') && $has('status') && $html && $open && $blocked,
            'large_image' => $has('type') && str_starts_with($type, 'image/') && $number('size') > self::LARGE_IMAGE_BYTES,
        ];
        if ($checked) {
            $found += [
                'title_missing' => $has('title') && $length('title') === 0, 'title_long' => $length('title') > self::TITLE_MAX, 'title_short' => $length('title') > 0 && $length('title') < self::TITLE_MIN,
                'description_missing' => $has('description') && $length('description') === 0, 'description_long' => $length('description') > self::DESCRIPTION_MAX,
                'h1_missing' => $has('h1') && $length('h1') === 0, 'h1_multiple' => $length('h1') > 0 && $length('h1_second') > 0,
                'thin' => $number('words') !== null && $number('words') < self::THIN_WORDS, 'deep' => $number('depth') > self::DEEP, 'slow' => $number('response') > self::SLOW_SECONDS, 'orphan' => $number('inlinks') === 0.0,
            ];
        }

        return ['checked' => $checked, 'issues' => array_keys(array_filter($found))];
    }
}
