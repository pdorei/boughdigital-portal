<?php

namespace App\Services\Web;

use Closure;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Reads one page of the public internet at an address somebody typed. Only
 * public addresses on the normal web ports are contacted, the address that was
 * checked is the one connected to, and every redirect is checked again, so
 * this can never be used to reach the server itself or its network.
 */
class PublicPage
{
    private const MAX_BYTES = 2 * 1024 * 1024;

    private const MAX_REDIRECTS = 3;

    /** @param ?Closure(string): list<string> $resolver host name => IPv4 addresses */
    public function __construct(private ?Closure $resolver = null) {}

    /**
     * @return array{url: string, body: string}
     *
     * @throws PageUnavailable
     */
    public function get(string $url): array
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            [$host, $port, $address] = $this->check($url);
            try {
                $response = $this->request($host, $port, $address)->get($url);
            } catch (ConnectionException) {
                throw new PageUnavailable("$host did not answer.");
            }
            if ($response->redirect() && $response->header('Location') !== '') {
                $url = (string) UriResolver::resolve(new Uri($url), new Uri($response->header('Location')));

                continue;
            }
            if ($response->failed()) {
                throw new PageUnavailable("$host answered with error {$response->status()}.");
            }

            return ['url' => $url, 'body' => substr($response->body(), 0, self::MAX_BYTES)];
        }

        throw new PageUnavailable('The address redirects too often.');
    }

    /**
     * Sends JSON with a sign-in to a site a person entered, under the same checks.
     * Only over https, and never on to another address: that would hand over the password.
     *
     * @throws PageUnavailable
     */
    public function post(string $url, array $data, string $user, string $password): array
    {
        return $this->signedIn('POST', $url, ['json' => $data], $user, $password);
    }

    /** Reads JSON with the same sign-in and the same checks. */
    public function read(string $url, string $user, string $password): array
    {
        return $this->signedIn('GET', $url, [], $user, $password);
    }

    private function signedIn(string $method, string $url, array $options, string $user, string $password): array
    {
        [$host, $port, $address] = $this->check($url);
        if ($port !== 443) {
            throw new PageUnavailable('The address must start with https://.');
        }
        try {
            $response = $this->request($host, $port, $address)->withBasicAuth($user, $password)->acceptJson()->send($method, $url, $options);
        } catch (ConnectionException) {
            throw new PageUnavailable("$host did not answer.");
        }
        if (! $response->successful()) {
            throw new PageUnavailable(in_array($response->status(), [401, 403], true) ? "$host did not accept the user name and password." : "$host answered with error {$response->status()}.");
        }

        return (array) $response->json();
    }

    private function request(string $host, int $port, string $address): PendingRequest
    {
        return Http::withUserAgent('Mozilla/5.0 (compatible; PageReader/1.0)')->timeout(20)->connectTimeout(8)->withOptions([
            'allow_redirects' => false, 'proxy' => '',
            'curl' => [
                CURLOPT_RESOLVE => ["$host:$port:$address"], CURLOPT_NOPROGRESS => false,
                CURLOPT_PROGRESSFUNCTION => fn ($handle, $total, $received) => $received > self::MAX_BYTES ? 1 : 0,
            ],
        ]);
    }

    /** @return array{string, int, string} host, port and the address to connect to */
    private function check(string $url): array
    {
        $parts = parse_url($url) ?: [];
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || ! in_array($port, [80, 443], true)) {
            throw new PageUnavailable('This is not a normal web address.');
        }
        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ($this->resolver ? ($this->resolver)($host) : (gethostbynamel($host) ?: []));
        if ($addresses === []) {
            throw new PageUnavailable("$host could not be found.");
        }
        foreach ($addresses as $address) {
            // One private address is enough to refuse the name.
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
                throw new PageUnavailable('This address is not on the public internet.');
            }
        }

        return [$host, $port, $addresses[0]];
    }
}
