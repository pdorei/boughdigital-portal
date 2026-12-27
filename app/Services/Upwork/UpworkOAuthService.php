<?php

namespace App\Services\Upwork;

use App\Enums\PlatformIntegrationProvider;
use App\Models\User;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Upwork\Client\UpworkApiException;
use App\Services\Upwork\Client\UpworkAuthenticationException;
use App\Services\Upwork\Client\UpworkRateLimitedException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Upwork OAuth2 authorization-code flow. The API key (client id/secret) is
 * entered on Admin > Connections; it and the account's tokens are stored
 * encrypted in platform_integrations and never leave the backend.
 *
 * Every request to Upwork here (code exchange, refresh, account lookup)
 * counts towards the daily API budget (UpworkApiBudget).
 */
class UpworkOAuthService
{
    public const FIXTURE_ACCOUNT = 'Fixture data (no Upwork API calls)';

    private const REFRESH_MARGIN_SECONDS = 300;

    private const DEFAULT_ACCESS_TOKEN_SECONDS = 86400;

    public function __construct(
        private PlatformIntegrationService $integrations,
        private UpworkApiBudget $budget,
    ) {}

    public function usesFixtures(): bool
    {
        return UpworkDriver::usesFixtures();
    }

    public function appConfigured(): bool
    {
        $app = $this->integrations->upworkApp();

        return filled($app['client_id']) && filled($app['client_secret']);
    }

    public function redirectUri(): string
    {
        return config('upwork.redirect_uri') ?: route('admin.upwork.oauth.callback');
    }

    public function authorizationUrl(string $state): string
    {
        return config('upwork.authorize_url').'?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $this->integrations->upworkApp()['client_id'],
            'redirect_uri' => $this->redirectUri(),
            'state' => $state,
        ]);
    }

    /**
     * Exchanges the consent code for tokens and stores them.
     */
    public function completeAuthorization(string $code, User $user): void
    {
        $tokens = $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
        ]);

        $this->integrations->storeUpworkTokens($tokens, $user, $this->accountName($tokens['access_token']));
    }

    /**
     * Fixture mode has no consent screen: it records a clearly labelled
     * connection so the pipeline can be exercised end to end.
     */
    public function connectFixtures(User $user): void
    {
        $this->integrations->storeUpworkTokens(
            ['access_token' => 'fixture', 'refresh_token' => null, 'expires_at' => null],
            $user,
            self::FIXTURE_ACCOUNT,
        );
    }

    /**
     * A valid access token, refreshed when it is about to expire.
     *
     * @throws UpworkAuthenticationException when the connection is missing or
     *                                       Upwork refused the refresh (marked as needing reconnection)
     * @throws UpworkApiException when Upwork could not be reached (the connection is kept)
     */
    public function accessToken(): string
    {
        $credentials = $this->connectedCredentials();
        $expiresAt = $credentials['expires_at'] ?? null;

        if ($expiresAt !== null && $expiresAt - self::REFRESH_MARGIN_SECONDS <= now()->getTimestamp()) {
            return $this->refresh();
        }

        return (string) $credentials['access_token'];
    }

    /**
     * Upwork refresh tokens expire two weeks after their last use, so an
     * account with automation switched off would silently lapse. Called daily
     * by the scheduler: refreshes when the last refresh is older than
     * $idleDays. Returns whether a refresh happened.
     */
    public function refreshIfIdle(int $idleDays = 7): bool
    {
        $integration = $this->integrations->get(PlatformIntegrationProvider::Upwork);

        if ($this->usesFixtures() || ! $integration->isConnected() || blank($integration->credentials['refresh_token'] ?? null)) {
            return false;
        }

        if ($integration->last_refreshed_at && $integration->last_refreshed_at->gt(now()->subDays($idleDays))) {
            return false;
        }

        $this->refresh();

        return true;
    }

    /**
     * Exchanges the refresh token under a lock, so two workers never spend
     * the same refresh token at once (Upwork may rotate it). A worker that
     * waited for the lock uses the token the other one just stored.
     */
    private function refresh(): string
    {
        return Cache::lock('upwork:token-refresh', 30)->block(15, function (): string {
            $credentials = $this->connectedCredentials();
            $expiresAt = $credentials['expires_at'] ?? null;
            $refreshed = $this->integrations->get(PlatformIntegrationProvider::Upwork)->last_refreshed_at;

            // Another worker refreshed while this one waited.
            if ($refreshed && $refreshed->gt(now()->subMinute()) && ($expiresAt === null || $expiresAt - self::REFRESH_MARGIN_SECONDS > now()->getTimestamp())) {
                return (string) $credentials['access_token'];
            }

            if (blank($credentials['refresh_token'] ?? null)) {
                $message = 'The Upwork access token expired and there is no refresh token. Reconnect Upwork.';
                $this->integrations->markError(PlatformIntegrationProvider::Upwork, $message);

                throw new UpworkAuthenticationException($message);
            }

            try {
                $tokens = $this->tokenRequest([
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $credentials['refresh_token'],
                ]);
            } catch (UpworkAuthenticationException $exception) {
                $message = 'Upwork refused to refresh the connection: '.$exception->getMessage().' Reconnect Upwork.';
                $this->integrations->markError(PlatformIntegrationProvider::Upwork, $message);

                throw new UpworkAuthenticationException($message, previous: $exception);
            }

            $this->integrations->storeUpworkTokens($tokens, refresh: true);

            return $tokens['access_token'];
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function connectedCredentials(): array
    {
        $integration = $this->integrations->get(PlatformIntegrationProvider::Upwork);

        if (! $integration->isConnected()) {
            throw new UpworkAuthenticationException('Upwork is not connected.');
        }

        return $integration->credentials ?? [];
    }

    /**
     * A 4xx answer from the token endpoint (invalid_grant, invalid_client,
     * revoked consent) means the connection must be redone. An unreachable
     * endpoint or a 5xx is temporary and keeps the connection.
     *
     * @param  array<string, string>  $params
     * @return array{access_token: string, refresh_token: ?string, expires_at: int}
     */
    private function tokenRequest(array $params): array
    {
        if (! $this->appConfigured()) {
            throw new UpworkAuthenticationException('The Upwork API key is not set. Enter the client ID and secret on Connections.');
        }

        $app = $this->integrations->upworkApp();
        $this->budget->reserve('token');

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout((int) config('upwork.timeout', 30))
                ->post(config('upwork.token_url'), [
                    ...$params,
                    'client_id' => $app['client_id'],
                    'client_secret' => $app['client_secret'],
                ]);
        } catch (ConnectionException) {
            throw new UpworkApiException('Could not reach Upwork to sign in. Nothing was changed. Check the internet connection and try again in a few minutes.');
        }

        if ($response->status() === 429) {
            // A rate limit is not a refused login: keep the connection and pause.
            $this->budget->cooldown();

            throw new UpworkRateLimitedException('Upwork rate limit reached at the token endpoint (HTTP 429). The connection is kept.');
        }

        if ($response->serverError()) {
            throw new UpworkApiException("Upwork's token endpoint failed (HTTP {$response->status()}). Upwork has a problem at the moment. Nothing was changed; try again in a few minutes.");
        }

        if ($response->failed() || blank($response->json('access_token'))) {
            throw new UpworkAuthenticationException($this->refusal($response, $params['grant_type']));
        }

        $expiresIn = $response->json('expires_in');

        return [
            'access_token' => (string) $response->json('access_token'),
            'refresh_token' => $response->json('refresh_token'),
            // Upwork documents a 24-hour access token; assume that if expires_in is missing.
            'expires_at' => now()->addSeconds(is_numeric($expiresIn) ? (int) $expiresIn : self::DEFAULT_ACCESS_TOKEN_SECONDS)->getTimestamp(),
        ];
    }

    /**
     * What went wrong and what to do, in plain words, with Upwork's own code in brackets. OAuth error codes and
     * descriptions are safe to show; tokens and keys are never repeated.
     */
    private function refusal(Response $response, string $grant): string
    {
        $text = fn (string $key) => is_string($response->json($key)) ? $response->json($key) : '';
        $code = strtolower($text('error'));
        $detail = Str::limit(collect(["HTTP {$response->status()}", implode(': ', array_filter([$text('error'), $text('error_description')]))])->filter()->implode(', '), 220);

        return match (true) {
            str_contains(strtolower($code.' '.$text('error_description')), 'redirect') => "The callback address is wrong. The Upwork key must have exactly this address: {$this->redirectUri()} ($detail).",
            in_array($code, ['invalid_client', 'unauthorized_client'], true), $code === '' && $response->status() === 401 => "The Upwork key is wrong: Upwork does not know this client ID and secret. Enter both again on Connections ($detail).",
            $code === 'invalid_grant' && $grant === 'refresh_token' => "The connection has expired, or access was withdrawn at Upwork ($detail).",
            $code === 'invalid_grant' => "The sign-in code has expired or was already used. Press Connect Upwork again. If it keeps failing, check that the key has exactly this callback address: {$this->redirectUri()} ($detail).",
            $code === 'access_denied', $response->status() === 403 => "Upwork refused permission. Sign in with the account that owns the key and allow access ($detail).",
            default => "Upwork did not issue a token ($detail).",
        };
    }

    /**
     * Best effort: the connection works without a display name. Counted
     * towards the budget; skipped when the budget is used up.
     */
    private function accountName(string $accessToken): ?string
    {
        try {
            $this->budget->reserve('account');

            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->timeout(15)
                // docs: upwork-graphql-docs.html:16405 (query user), :51097 (CurrentUser.name)
                ->post(config('upwork.graphql_url'), ['query' => 'query { user { name } }']);

            return $response->json('data.user.name');
        } catch (Throwable) {
            return null;
        }
    }
}
