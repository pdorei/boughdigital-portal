<?php

namespace App\Services\Connectors;

use App\Enums\PlatformIntegrationProvider as Provider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** One request to a Google API as the connected account of a workspace. */
class GoogleApi
{
    private const NAMES = ['gmail.googleapis.com' => 'Gmail', 'analyticsdata.googleapis.com' => 'Google Analytics', 'sheets.googleapis.com' => 'Google Sheets', 'mybusiness.googleapis.com' => 'Google Business Profile'];

    public function __construct(private ServiceConnections $connections) {}

    /**
     * @param  array{query?: array, json?: array, body?: string, type?: string}  $options
     * @param  bool  $waits  false when somebody waits for the answer on a page: ask once, and not for long
     */
    public function call(int $workspaceId, string $scope, string $method, string $url, array $options = [], bool $writes = false, bool $waits = true): array
    {
        $this->connections->require(Provider::Google, $workspaceId);
        if (! $this->connections->allows($scope, $workspaceId)) {
            throw new ConnectorException('The connected Google account did not allow "'.ServiceConnections::GOOGLE_FEATURES[$scope].'". Connect Google again and accept it.');
        }
        if ($writes) {
            ServiceConnections::ensureLive();
        }
        $name = str_contains($url, '/webmasters/') ? 'Search Console' : (self::NAMES[parse_url($url, PHP_URL_HOST)] ?? 'Google Drive');
        $request = fn (string $token) => Http::withToken($token)->acceptJson()->timeout($waits ? 60 : 10)->connectTimeout($waits ? 10 : 5)
            ->when(isset($options['query']), fn (PendingRequest $request) => $request->withQueryParameters($options['query']))
            ->when(isset($options['body']), fn (PendingRequest $request) => $request->withBody($options['body'], $options['type']))
            ->send($method, $url, isset($options['json']) ? ['json' => $options['json']] : []);
        try {
            $response = $this->connections->withToken(Provider::Google, $request, reads: ! $writes && $waits);
        } catch (ConnectionException) {
            throw new ConnectorException("$name did not answer. Try again later.");
        }
        if ($response->successful()) {
            return (array) $response->json();
        }
        // Google uses 403 for two things: not allowed, and too fast.
        $busy = in_array($response->json('error.errors.0.reason'), ['rateLimitExceeded', 'userRateLimitExceeded', 'dailyLimitExceeded', 'quotaExceeded'], true);
        $reason = preg_replace('/[^A-Z_]/', '', mb_substr((string) $response->json('error.status'), 0, 60));

        throw new ConnectorException(match ($busy ? 429 : $response->status()) {
            401 => 'Google no longer accepts the connection. Connect Google again.',
            403 => "$name refused access. Check that the connected account may open this, and that the API is switched on.",
            404 => "$name could not find this. Check the address or ID.",
            429, 500, 502, 503, 504 => "$name is busy. Try again later.",
            default => "$name could not do this (error {$response->status()}".($reason ? ", $reason" : '').').',
        });
    }
}
