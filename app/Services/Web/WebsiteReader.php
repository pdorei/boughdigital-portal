<?php

namespace App\Services\Web;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\XPath;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Str;

/** What a business says on its website, and how it wants to be contacted. It reads the home page and a few pages linked from it, and never crawls. */
class WebsiteReader
{
    private const MAX_TEXT = 12000;

    /** Pages that say what a business does, the most useful first. */
    private const TELLING = ['service', 'product', 'what-we-do', 'solution', 'pricing', 'price', 'about', 'blog', 'news', 'faq'];

    private const ADDRESS = '/(?<![\w.+-])[a-z0-9][\w.+-]{0,63}@(?:[a-z0-9-]+\.)+[a-z]{2,24}(?![\w-])/i';

    public function __construct(private PublicPage $pages) {}

    /** Text of a website that is kept or passed on for sales never carries an email address. */
    public static function withoutAddresses(string $text): string
    {
        return preg_replace(self::ADDRESS, '', $text) ?? '';
    }

    /**
     * @return array{url: string, title: string, description: string, text: string, email: ?string, contact_url: ?string, form_url: ?string, links: list<string>}
     *
     * @throws PageUnavailable
     */
    public function read(string $website): array
    {
        $page = $this->pages->get(str_contains($website, '://') ? $website : "https://$website");
        $document = self::document($page['body']);
        $contact = $this->contactPage($document, $page['url']);
        $links = $this->links($document, $page['url']);
        $form = $this->hasForm($document);

        return [
            'url' => $page['url'], 'title' => Str::limit(Str::squish((string) $document->querySelector('title')?->textContent), 200, ''),
            'description' => Str::limit(Str::squish((string) $document->querySelector('meta[name="description"]')?->getAttribute('content')), 400, ''),
            'text' => $this->text($document), 'email' => $this->email($document), 'contact_url' => $contact, 'form_url' => $form ? $page['url'] : null, 'links' => $links,
        ];
    }

    /**
     * The page with the contact form of a business: the home page first, then its contact page. A contact page
     * without a form is still the place to look. An email address only when collecting them is switched on.
     *
     * @return array{email: ?string, form_url: ?string}
     */
    public function contact(array $site): array
    {
        if ($site['email'] || ! $site['contact_url']) {
            return ['email' => $site['email'], 'form_url' => self::cleanUrl($site['form_url'])];
        }
        try {
            $page = $this->pages->get($site['contact_url']);
            $document = self::document($page['body']);

            return ['email' => $this->email($document), 'form_url' => self::cleanUrl($this->hasForm($document) ? $page['url'] : ($site['form_url'] ?? $page['url']))];
        } catch (PageUnavailable) {
            return ['email' => null, 'form_url' => self::cleanUrl($site['form_url'] ?? $site['contact_url'])];
        }
    }

    /** Some links to a contact page name the address the form writes to. */
    private static function cleanUrl(?string $url): ?string
    {
        $named = fn (string $url) => self::withoutAddresses(rawurldecode($url)) !== rawurldecode($url);
        if ($url !== null && $named($url)) {
            $url = (string) (new Uri($url))->withQuery('');
        }

        return $url !== null && $named($url) ? null : $url;
    }

    /**
     * The pages that tell most about the business, besides the home page. One that cannot be read is left out.
     *
     * @return list<array{url: string, title: string, text: string}>
     */
    public function more(array $site, int $limit = 3): array
    {
        $rank = fn (string $url) => array_find_key(self::TELLING, fn (string $word) => str_contains(mb_strtolower((string) parse_url($url, PHP_URL_PATH)), $word));
        $links = array_filter($site['links'], fn (string $url) => $rank($url) !== null && $url !== $site['url']);
        usort($links, fn ($a, $b) => [$rank($a), strlen($a)] <=> [$rank($b), strlen($b)]);
        $found = [];
        foreach (array_slice($links, 0, $limit) as $url) {
            try {
                $page = $this->pages->get($url);
            } catch (PageUnavailable) {
                continue;
            }
            $document = self::document($page['body']);
            $title = Str::limit(Str::squish((string) $document->querySelector('title')?->textContent), 200, '');
            $found[] = ['url' => $page['url'], 'title' => $title, 'text' => mb_substr($this->text($document), 0, 3000)];
        }

        return $found;
    }

    public static function document(string $html): HTMLDocument
    {
        return HTMLDocument::createFromString($html === '' ? '<html></html>' : $html, LIBXML_NOERROR | \Dom\HTML_NO_DEFAULT_NS);
    }

    private function text(HTMLDocument $document): string
    {
        foreach (iterator_to_array($document->querySelectorAll('script, style, noscript, template, svg, iframe')) as $node) {
            $node->remove();
        }
        $lines = [];
        foreach ((new XPath($document))->query('//body//text()') as $node) {
            $lines[] = Str::squish($node->textContent);
        }

        return mb_substr(implode("\n", array_filter($lines)), 0, self::MAX_TEXT);
    }

    private function email(HTMLDocument $document): ?string
    {
        // The one place that looks for an address, so nothing can collect one while the switch is off.
        if (config('portal.collect_website_emails') !== true) {
            return null;
        }
        foreach ($document->querySelectorAll('a[href^="mailto:" i]') as $link) {
            $email = mb_strtolower(trim(rawurldecode(explode('?', substr($link->getAttribute('href'), 7))[0])));
            if (filter_var($email, FILTER_VALIDATE_EMAIL) && mb_strlen($email) <= 255) {
                return $email;
            }
        }
        // Written as text. A code sample or the name of an image also has an @, so it has to look like a real address.
        foreach ((new XPath($document))->query('//body//text()[contains(., "@")][not(ancestor::script or ancestor::style)]') as $node) {
            if (preg_match(self::ADDRESS, $node->textContent, $match) && ! preg_match('/\.(png|jpe?g|gif|svg|webp|css|js)$/i', $match[0]) && filter_var($match[0], FILTER_VALIDATE_EMAIL)) {
                return mb_strtolower($match[0]);
            }
        }

        return null;
    }

    /** A form to write a message, not one to search, sign in or order a newsletter. */
    private function hasForm(HTMLDocument $document): bool
    {
        return $document->querySelector('form textarea') !== null;
    }

    /** @return list<string> pages of the same site */
    private function links(HTMLDocument $document, string $base): array
    {
        $links = [];
        foreach ($document->querySelectorAll('a[href]') as $link) {
            $href = trim((string) $link->getAttribute('href'));
            if (preg_match('/^(mailto|tel|javascript|#)|\.(pdf|jpe?g|png|zip|docx?)$/i', $href)) {
                continue;
            }
            try {
                $url = (string) UriResolver::resolve(new Uri($base), new Uri($href))->withFragment('')->withQuery('');
            } catch (\InvalidArgumentException) {
                continue;
            }
            if (parse_url($url, PHP_URL_HOST) === parse_url($base, PHP_URL_HOST)) {
                $links[$url] = true;
            }
        }

        return array_slice(array_keys($links), 0, 200);
    }

    private function contactPage(HTMLDocument $document, string $base): ?string
    {
        $host = parse_url($base, PHP_URL_HOST);
        /** @var Element $link */
        foreach ($document->querySelectorAll('a[href]') as $link) {
            $href = trim((string) $link->getAttribute('href'));
            if (! preg_match('/contact|get-in-touch/i', $href.' '.$link->textContent) || preg_match('/^(mailto|tel|javascript|#)/i', $href)) {
                continue;
            }
            try {
                $url = (string) UriResolver::resolve(new Uri($base), new Uri($href))->withFragment('');
            } catch (\InvalidArgumentException) {
                continue;
            }
            if (parse_url($url, PHP_URL_HOST) === $host) {
                return $url;
            }
        }

        return null;
    }
}
