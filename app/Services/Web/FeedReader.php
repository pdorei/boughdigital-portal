<?php

namespace App\Services\Web;

use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Str;
use SimpleXMLElement;
use Throwable;

/** Reads the RSS or Atom feed of a site. A normal page is searched for the feed it announces. */
class FeedReader
{
    public function __construct(private PublicPage $pages) {}

    /**
     * @return list<array{title: string, url: string, text: string, at: ?CarbonImmutable}>
     *
     * @throws PageUnavailable
     */
    public function read(string $url): array
    {
        // A Google News search or topic has a feed at the same address under /rss.
        if (parse_url($url, PHP_URL_HOST) === 'news.google.com' && ! str_starts_with((string) parse_url($url, PHP_URL_PATH), '/rss')) {
            $url = preg_replace('#^(https?://news\.google\.com)#i', '$1/rss', $url);
        }
        $page = $this->pages->get($url);
        $feed = $this->parse($page['body']);
        if (! $feed) {
            $link = WebsiteReader::document($page['body'])->querySelector('link[rel~="alternate" i][type="application/rss+xml" i], link[rel~="alternate" i][type="application/atom+xml" i]')?->getAttribute('href');
            if (! $link) {
                return $this->unannounced($page) ?: throw new PageUnavailable('This site has no news feed. Add its updates by hand.');
            }
            $page = $this->pages->get((string) UriResolver::resolve(new Uri($page['url']), new Uri(trim($link))));
            $feed = $this->parse($page['body']) ?? throw new PageUnavailable('The news feed of this site could not be read.');
        }

        return $this->items($feed, $page['url']);
    }

    /** The usual places of a feed the page does not mention, else the headlines on the page itself. They have no dates. */
    private function unannounced(array $page): array
    {
        $base = new Uri($page['url']);
        foreach (['/feed', '/rss.xml'] as $path) {
            try {
                $found = $this->pages->get((string) UriResolver::resolve($base, new Uri($path)));
                if ($feed = $this->parse($found['body'])) {
                    return $this->items($feed, $found['url']);
                }
            } catch (PageUnavailable) {
                continue;
            }
        }
        $items = [];
        foreach (WebsiteReader::document($page['body'])->querySelectorAll('article h1 a[href], article h2 a[href], article h3 a[href], main h2 a[href], main h3 a[href], a[href]:has(h2), a[href]:has(h3)') as $link) {
            $title = $this->plain((string) ($link->querySelector('h2, h3') ?? $link)->textContent, 300);
            try {
                $url = (string) UriResolver::resolve($base, new Uri(trim((string) $link->getAttribute('href'))))->withFragment('');
            } catch (Throwable) {
                continue;
            }
            // A headline is a sentence; "Contact" or "Read more" is not.
            if (str_word_count($title) >= 3 && preg_match('#^https?://#i', $url) && strlen($url) <= 500) {
                $items[$url] ??= ['title' => $title, 'url' => $url, 'text' => '', 'at' => null];
            }
        }

        return array_slice(array_values($items), 0, 50);
    }

    private function parse(string $body): ?SimpleXMLElement
    {
        $body = ltrim($body, "\xEF\xBB\xBF \t\r\n");
        // Feeds need no document type; one is only useful for entity tricks.
        if (stripos($body, '<!DOCTYPE') !== false || ! preg_match('/^<(\?xml|rss|feed|rdf)/i', $body)) {
            return null;
        }
        $before = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($before);

        return $xml && in_array(strtolower($xml->getName()), ['rss', 'feed', 'rdf'], true) ? $xml : null;
    }

    private function items(SimpleXMLElement $feed, string $base): array
    {
        $atom = strtolower($feed->getName()) === 'feed';
        $items = [];
        foreach ($atom ? $feed->entry : (isset($feed->channel->item) ? $feed->channel->item : $feed->item) as $item) {
            $link = (string) $item->link;
            if ($atom) {
                foreach ($item->link as $candidate) {
                    if (in_array((string) $candidate['rel'], ['', 'alternate'], true)) {
                        $link = (string) $candidate['href'];
                        break;
                    }
                }
            }
            $title = $this->plain((string) $item->title, 300);
            try {
                $url = (string) UriResolver::resolve(new Uri($base), new Uri(trim($link)));
            } catch (Throwable) {
                continue;
            }
            if ($title === '' || trim($link) === '' || ! preg_match('#^https?://#i', $url) || strlen($url) > 500) {
                continue;
            }
            $items[] = ['title' => $title, 'url' => $url, 'text' => $this->plain((string) ($item->description ?? '') ?: (string) ($item->summary ?? ''), 1500), 'at' => $this->date((string) ($item->pubDate ?? '') ?: (string) ($item->published ?? '') ?: (string) ($item->updated ?? ''))];
            if (count($items) === 50) {
                break;
            }
        }

        return $items;
    }

    private function plain(string $html, int $limit): string
    {
        return mb_substr(Str::squish(html_entity_decode(strip_tags(str_replace('<', ' <', html_entity_decode($html, ENT_QUOTES | ENT_HTML5))), ENT_QUOTES | ENT_HTML5)), 0, $limit);
    }

    private function date(string $value): ?CarbonImmutable
    {
        try {
            return $value === '' ? null : CarbonImmutable::parse($value)->utc()->min(now()->toImmutable());
        } catch (Throwable) {
            return null;
        }
    }
}
