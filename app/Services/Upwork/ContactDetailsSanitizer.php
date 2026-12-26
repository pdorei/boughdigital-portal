<?php

namespace App\Services\Upwork;

use Illuminate\Support\Str;

/**
 * Strips contact details from proposal text before it is saved, shown for
 * approval or sent to Upwork. Upwork does not allow off-platform contact
 * before a contract, and job posts sometimes try to bait it out.
 *
 * Removed:
 * - email addresses
 * - phone numbers (9 or more digits, so years and prices stay)
 * - links and bare domains, except domains on the allowlist
 *   (config upwork.contact_sanitizer.allowed_domains, e.g. upwork.com)
 * - our own domains (config upwork.contact_sanitizer.own_domains), always,
 *   even when they are also on the allowlist
 * - messaging handles ("Skype: rob.r", "WhatsApp +61 ...", "@handle")
 *
 * The whole sentence around a removed detail is taken out, so no fragment
 * such as "reach me on or at" is left behind. A paragraph that only held such
 * sentences is removed. The result says what kinds of detail were removed so
 * a flag can tell the person reviewing the draft.
 */
class ContactDetailsSanitizer
{
    private const EMAIL = '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i';

    private const URL = '~\b(?:https?://|www\.)[^\s<>()"\']+~i';

    /** Bare domains such as example.com or shop.example.com.au/page. */
    private const BARE_DOMAIN = '~\b(?:[a-z0-9-]+\.)+(?:com|net|org|io|co|au|uk|nz|us|ca|biz|info|me|app|dev|agency|digital|site|online|store|xyz)\b(?:/[^\s<>()"\']*)?~i';

    private const MESSENGER = '~\b(?:skype|whats\s?app|telegram|wechat|signal|discord|viber|zoom\s*id)\b\s*(?:id|handle|number)?\s*[:@-]?\s*\+?[\w.+-]{3,}~i';

    private const HANDLE = '/(?<![\w@])@[A-Za-z0-9_]{3,}/';

    private const PHONE = '/(?<![\w])\+?\d[\d\s().-]{7,}\d(?![\w])/';

    /** Stands in for a removed detail until its sentence is taken out (a private-use character). */
    private const MARK = "\u{E000}";

    /**
     * @return array{text: string, removed: list<string>}
     */
    public function sanitize(string $text): array
    {
        $removed = [];

        $text = $this->strip($text, self::EMAIL, 'email address', $removed);
        $text = $this->stripLinks($text, self::URL, $removed);
        $text = $this->stripLinks($text, self::BARE_DOMAIN, $removed);
        $text = $this->strip($text, self::MESSENGER, 'messaging handle', $removed);
        $text = $this->strip($text, self::HANDLE, 'messaging handle', $removed);
        $text = preg_replace_callback(self::PHONE, function (array $match) use (&$removed): string {
            if (strlen(preg_replace('/\D/', '', $match[0]) ?? '') < 9) {
                return $match[0];
            }

            $removed[] = 'phone number';

            return self::MARK;
        }, $text) ?? $text;

        if ($removed === []) {
            return ['text' => $text, 'removed' => []];
        }

        return ['text' => $this->tidy($this->dropMarkedSentences($text)), 'removed' => array_values(array_unique($removed))];
    }

    /**
     * A flag for the reviewer, or null when nothing was removed.
     *
     * @param  list<string>  $removed
     */
    public static function flag(string $where, array $removed): ?string
    {
        return $removed === [] ? null : 'Removed from the '.$where.': '.implode(', ', $removed).' (the whole sentence was taken out). Contact details are not allowed before a contract; check the text still reads well.';
    }

    /**
     * @param  list<string>  $removed
     */
    private function strip(string $text, string $pattern, string $label, array &$removed): string
    {
        return preg_replace_callback($pattern, function () use ($label, &$removed): string {
            $removed[] = $label;

            return self::MARK;
        }, $text) ?? $text;
    }

    /**
     * @param  list<string>  $removed
     */
    private function stripLinks(string $text, string $pattern, array &$removed): string
    {
        return preg_replace_callback($pattern, function (array $match) use (&$removed): string {
            $host = $this->host($match[0]);

            if ($host !== null && ! $this->isOwn($host) && $this->isAllowed($host)) {
                return $match[0];
            }

            $removed[] = $host !== null && $this->isOwn($host) ? 'our website' : 'link';

            // Keep punctuation the link swallowed, so the sentence still ends where it did.
            return self::MARK.substr($match[0], strlen(rtrim($match[0], '.,;:!?')));
        }, $text) ?? $text;
    }

    private function host(string $link): ?string
    {
        $link = rtrim($link, '.,;:!?');
        $host = parse_url(Str::startsWith(Str::lower($link), ['http://', 'https://']) ? $link : 'http://'.$link, PHP_URL_HOST);

        return is_string($host) ? Str::lower(preg_replace('/^www\./i', '', $host) ?? $host) : null;
    }

    private function isAllowed(string $host): bool
    {
        return $this->matchesAny($host, (array) config('upwork.contact_sanitizer.allowed_domains', []));
    }

    private function isOwn(string $host): bool
    {
        return $this->matchesAny($host, (array) config('upwork.contact_sanitizer.own_domains', []));
    }

    /**
     * @param  list<string>  $domains
     */
    private function matchesAny(string $host, array $domains): bool
    {
        foreach ($domains as $domain) {
            $domain = Str::lower(trim((string) $domain));

            if ($domain !== '' && ($host === $domain || Str::endsWith($host, '.'.$domain))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Removes every sentence that held a removed detail. Lines (paragraph
     * breaks) are kept; a line left empty is dropped.
     */
    private function dropMarkedSentences(string $text): string
    {
        $lines = array_map(function (string $line): ?string {
            if (! str_contains($line, self::MARK)) {
                return $line;
            }

            $sentences = preg_split('/(?<=[.!?])\s+(?=\S)/u', trim($line)) ?: [];
            $kept = array_filter($sentences, fn (string $sentence) => ! str_contains($sentence, self::MARK));

            return $kept === [] ? null : implode(' ', $kept);
        }, preg_split('/\R/u', $text) ?: []);

        $text = implode("\n", array_filter($lines, fn (?string $line) => $line !== null));

        return preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;
    }

    /**
     * Collapses the gaps left behind without touching paragraph breaks.
     */
    private function tidy(string $text): string
    {
        $text = preg_replace('/[ \t]{2,}/', ' ', $text) ?? $text;
        $text = preg_replace('/ +([,.;:!?])/', '$1', $text) ?? $text;
        $text = preg_replace('/\(\s*\)/', '', $text) ?? $text;

        return trim(preg_replace('/[ \t]+\n/', "\n", $text) ?? $text);
    }
}
