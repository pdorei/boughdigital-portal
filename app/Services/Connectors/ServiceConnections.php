<?php

namespace App\Services\Connectors;

use App\Enums\ActivityEvent;
use App\Enums\IntegrationStatus;
use App\Enums\PlatformIntegrationProvider as Provider;
use App\Models\PlatformIntegration;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\ActivityLogger;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Messaging\OutboundMail;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * The outside accounts of the agency. Google, Xero, WhatsApp and Google Places
 * each belong to one workspace, so a client of another workspace can never
 * reach data through them. Semrush, Slack, mail and file storage hold nothing of
 * a workspace and serve the whole portal; .env is their fallback. Keys and tokens are stored encrypted and never leave
 * the backend; status() is the only shape a browser gets.
 */
class ServiceConnections
{
    /** field => [label, secret?, required?]. Everything secret goes to the encrypted credentials, the rest to the settings. */
    public const FIELDS = [
        'google' => ['client_id' => ['Client ID', false, true], 'client_secret' => ['Client secret', true, true]],
        'xero' => ['client_id' => ['Client ID', false, true], 'client_secret' => ['Client secret', true, true], 'sales_account' => ['Sales account code', false, false], 'cost_account' => ['Writer cost account code', false, false]],
        'whatsapp' => ['phone_number_id' => ['Phone number ID', false, true], 'access_token' => ['Access token', true, true], 'app_secret' => ['App secret', true, true], 'verify_token' => ['Verify token for the webhook', true, true]],
        'google_places' => ['api_key' => ['API key', true, true]],
        'semrush' => ['api_key' => ['API key', true, false], 'monthly_units' => ['API units the portal may use a month', false, false]],
        'slack' => ['webhook' => ['Webhook address', true, true]],
        // Set up in the server settings and under Settings. Here they are only watched and tested.
        'mail' => [], 'storage' => [],
    ];

    /** Not tied to one workspace, with the setting in .env that is used while nothing is saved here. */
    private const SHARED = ['semrush' => 'portal.semrush.key', 'slack' => 'portal.slack.webhook', 'mail' => null, 'storage' => null];

    /** What a Google consent may allow, by the last part of the scope. */
    public const GOOGLE_FEATURES = ['gmail.send' => 'Send email', 'gmail.readonly' => 'Read incoming email', 'drive.file' => 'Create documents', 'spreadsheets' => 'Tracker sheets', 'analytics.readonly' => 'Analytics', 'webmasters.readonly' => 'Search Console', 'business.manage' => 'Business Profile reviews'];

    private const MARGIN_SECONDS = 120;

    public function __construct(private PlatformIntegrationService $integrations, private ActivityLogger $activity) {}

    public static function supports(Provider $provider): bool
    {
        return isset(self::FIELDS[$provider->value]);
    }

    public static function isShared(Provider $provider): bool
    {
        return array_key_exists($provider->value, self::SHARED);
    }

    public static function usesOAuth(Provider $provider): bool
    {
        return isset(config("portal.connectors.$provider->value")['authorize_url']);
    }

    /** Writing calls to an outside account ask this first. A staging copy never writes. */
    public static function ensureLive(): void
    {
        if (! config('portal.live_services', true)) {
            throw new ConnectorException('This copy of the portal does not change anything in outside services.');
        }
    }

    public function status(Provider $provider): array
    {
        $integration = $this->integrations->get($provider);
        $credentials = $integration->hasCredentials() ? $integration->credentials ?? [] : [];
        $server = match ($provider) {
            Provider::Mail => OutboundMail::isLive(),
            Provider::Storage => true,
            default => filled(config(self::SHARED[$provider->value] ?? '')),
        };

        return [
            'shared' => self::isShared($provider),
            // The key in the server settings is used until one is saved here.
            'server_setting' => self::isShared($provider) && $server,
            ...self::isShared($provider) ? ['connected' => $integration->isConnected() || $server] : [],
            'fields' => collect(self::FIELDS[$provider->value])->map(fn (array $field, string $name) => [
                'name' => $name, 'label' => $field[0], 'secret' => $field[1], 'required' => $field[2],
                'saved' => $field[1] ? filled($credentials[$name] ?? null) : filled($integration->setting($name)),
                'value' => $field[1] ? null : $integration->setting($name),
            ])->values()->all(),
            'oauth' => self::usesOAuth($provider), 'can_connect' => $this->appConfigured($integration),
            'callback_url' => self::usesOAuth($provider) ? $this->callback($provider) : ($provider === Provider::WhatsApp ? route('webhooks.whatsapp') : null),
            'needs_reconnect' => $integration->exists && $integration->status === IntegrationStatus::Error,
            'account_name' => $name = $integration->setting('account_name'),
            // Documents and email belong to the shared account of the agency, not to whoever happened to sign in.
            'expected_account' => $provider === Provider::Google && $name && ($expected = config('portal.connectors.google.account')) && strcasecmp($name, $expected) !== 0 ? $expected : null,
            'workspace_id' => $integration->setting('workspace_id'),
            'workspaces' => self::isShared($provider) ? [] : Workspace::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn (Workspace $workspace) => ['value' => $workspace->id, 'label' => $workspace->name])->all(),
            'features' => $provider === Provider::Google && $integration->isConnected() ? array_map(fn (string $scope, string $label) => ['label' => $label, 'allowed' => $this->allows($scope)], array_keys(self::GOOGLE_FEATURES), self::GOOGLE_FEATURES) : [],
        ];
    }

    /** Saves the keys and the workspace. A blank secret keeps the saved one; other keys of an OAuth app end its sign-in. */
    public function save(Provider $provider, User $user, array $data): PlatformIntegration
    {
        $integration = $this->integrations->get($provider);
        $credentials = $integration->credentials ?? [];
        $settings = $integration->settings ?? [];
        $changed = [];
        foreach (self::FIELDS[$provider->value] as $name => [$label, $secret, $required]) {
            $value = trim((string) ($data[$name] ?? ''));
            $target = $secret ? 'credentials' : 'settings';
            if ($value === '' && ($secret || $required)) {
                if ($required && blank($$target[$name] ?? null)) {
                    throw ValidationException::withMessages([$name => "Enter the $label."]);
                }

                continue;
            }
            if (($$target[$name] ?? null) !== ($value ?: null)) {
                $$target[$name] = $value ?: null;
                $changed[] = $name;
            }
        }
        $workspace = self::isShared($provider) ? null : Workspace::query()->where('is_active', true)->find($data['workspace_id'] ?? null) ?? throw ValidationException::withMessages(['workspace_id' => 'Choose the workspace this account belongs to.']);
        if ($workspace && ($settings['workspace_id'] ?? null) !== $workspace->id) {
            $settings['workspace_id'] = $workspace->id;
            // Another workspace starts reading from now, not from where the old one stopped.
            unset($settings['mail_since']);
            $changed[] = 'workspace_id';
        }
        if (self::usesOAuth($provider)) {
            if (array_intersect($changed, ['client_id', 'client_secret']) && isset($credentials['access_token'])) {
                $credentials = Arr::only($credentials, ['client_secret']);
                $integration->status = IntegrationStatus::Disconnected;
                $integration->connected_at = null;
            }
        } elseif ($credentials) {
            $integration->fill(['status' => IntegrationStatus::Connected, 'connected_at' => $integration->connected_at ?? now(), 'connected_by' => $integration->connected_by ?? $user->id, 'last_error' => null]);
        }
        $integration->status ??= IntegrationStatus::Disconnected;
        $integration->fill(['credentials' => $credentials ?: null, 'settings' => $settings]);
        if (array_intersect($changed, array_keys(array_filter(self::FIELDS[$provider->value], fn (array $field) => $field[1])))) {
            // What the old key could do says nothing about the new one.
            $integration->forceFill(['last_success_at' => null, 'last_tested_at' => null]);
        }
        $integration->save();
        if ($changed) {
            $this->activity->log(ActivityEvent::PlatformIntegrationUpdated, null, $user, $integration, ['provider' => $provider->value, 'fields' => $changed]);
        }

        return $integration;
    }

    /** Removes the sign-in, or for a service without one its keys. */
    public function disconnect(Provider $provider, User $user): void
    {
        $integration = $this->integrations->get($provider);
        $keep = self::usesOAuth($provider) ? Arr::only($integration->credentials ?? [], ['client_secret']) : [];
        $integration->forceFill(['credentials' => $keep ?: null, 'status' => IntegrationStatus::Disconnected, 'connected_at' => null, 'last_error' => null, 'last_success_at' => null, 'last_tested_at' => null, 'settings' => Arr::except($integration->settings ?? [], ['account_name', 'tenant_id', 'scope', 'mail_since'])])->save();
        $this->activity->log(ActivityEvent::PlatformIntegrationUpdated, null, $user, $integration, ['provider' => $provider->value, 'disconnected' => true]);
    }

    public function authorizationUrl(Provider $provider, string $state): string
    {
        $integration = $this->integrations->get($provider);
        if (! $this->appConfigured($integration)) {
            throw new ConnectorException('Save the client ID, the client secret and the workspace first.');
        }

        return config("portal.connectors.$provider->value.authorize_url").'?'.http_build_query([
            'response_type' => 'code', 'client_id' => $integration->setting('client_id'), 'redirect_uri' => $this->callback($provider), 'scope' => config("portal.connectors.$provider->value.scopes"), 'state' => $state,
            // Google only hands out a refresh token when it is asked for and consent is given again.
            ...$provider === Provider::Google ? ['access_type' => 'offline', 'prompt' => 'consent', 'include_granted_scopes' => 'false'] : [],
        ]);
    }

    public function complete(Provider $provider, string $code, User $user): string
    {
        $integration = $this->integrations->get($provider);
        $answer = $this->tokenRequest($integration, ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $this->callback($provider)]);
        if (blank($answer['refresh_token'] ?? null)) {
            throw new ConnectorException("{$provider->label()} did not allow lasting access. Connect again and accept every step.");
        }
        $account = $provider === Provider::Google ? $this->googleAccount($answer['access_token']) : $this->xeroOrganisation($answer['access_token']);
        $integration->fill([
            'credentials' => [...Arr::only($integration->credentials ?? [], ['client_secret']), ...$this->tokens($answer)], 'status' => IntegrationStatus::Connected, 'connected_at' => now(), 'last_refreshed_at' => now(), 'connected_by' => $user->id, 'last_error' => null,
            'settings' => [...Arr::except($integration->settings ?? [], ['mail_since']), ...$account, 'scope' => (string) ($answer['scope'] ?? config("portal.connectors.$provider->value.scopes"))],
        ])->save();
        $this->activity->log(ActivityEvent::PlatformIntegrationUpdated, null, $user, $integration, ['provider' => $provider->value, 'connected' => true, 'account_name' => $account['account_name']]);

        return $account['account_name'];
    }

    /** The connection, if this workspace owns it. Every use of an outside account starts here. */
    public function for(Provider $provider, int $workspaceId): ?PlatformIntegration
    {
        $integration = $this->integrations->get($provider);

        return $integration->isConnected() && (int) $integration->setting('workspace_id') === $workspaceId && (! self::usesOAuth($provider) || isset($integration->credentials['access_token'])) ? $integration : null;
    }

    public function require(Provider $provider, int $workspaceId): PlatformIntegration
    {
        return $this->for($provider, $workspaceId) ?? throw new ConnectorException("{$provider->label()} is not connected for this workspace.");
    }

    /** Whether the Google consent covers a feature. People can untick parts of it. */
    public function allows(string $scope, ?int $workspaceId = null): bool
    {
        $integration = $workspaceId === null ? $this->integrations->get(Provider::Google) : $this->for(Provider::Google, $workspaceId);

        return $integration !== null && in_array("https://www.googleapis.com/auth/$scope", explode(' ', (string) $integration->setting('scope')), true);
    }

    /** The workspace that owns a connected account, for the scheduler. */
    public function owner(Provider $provider): ?int
    {
        $integration = $this->integrations->get($provider);

        return $integration->isConnected() ? (int) $integration->setting('workspace_id') ?: null : null;
    }

    /**
     * A valid access token. Refreshed under a lock, because a refresh token may only be used once.
     *
     * @param  ?string  $refused  a token the service did not accept although its time was not over
     */
    public function token(Provider $provider, ?string $refused = null): string
    {
        $fresh = function () use ($provider, $refused): array {
            $integration = $this->integrations->get($provider);
            if (! $integration->isConnected() || blank($integration->credentials['access_token'] ?? null)) {
                throw new ConnectorException("{$provider->label()} is not connected.");
            }

            return [$integration, $integration->credentials, $integration->credentials['access_token'] !== $refused && ($integration->credentials['expires_at'] ?? 0) > now()->getTimestamp() + self::MARGIN_SECONDS];
        };
        [, $credentials, $valid] = $fresh();
        if ($valid) {
            return $credentials['access_token'];
        }

        return Cache::lock("connector:$provider->value:refresh", 60)->block(30, function () use ($fresh, $provider): string {
            [$integration, $credentials, $valid] = $fresh();
            if ($valid) {
                return $credentials['access_token'];
            }
            $answer = $this->tokenRequest($integration, ['grant_type' => 'refresh_token', 'refresh_token' => $credentials['refresh_token']], $provider);
            $integration->fill(['credentials' => [...$credentials, ...array_filter($this->tokens($answer))], 'last_refreshed_at' => now()])->save();

            return $answer['access_token'];
        });
    }

    /** Shows a problem on the connection, or that it is over. A connection that has to be made again keeps its message. */
    public function note(Provider $provider, ?string $problem, ?string $from = null): void
    {
        if ($this->integrations->get($provider)->isConnected()) {
            $this->integrations->answered($provider, $problem, from: $from);
        }
    }

    /**
     * A request with the current token. A token that is refused before its time is refreshed once; when the
     * new one is refused too, somebody has to connect again.
     *
     * @param  Closure(string): Response  $call  gets the token
     */
    public function withToken(Provider $provider, Closure $call, bool $reads = false): Response
    {
        $token = $this->token($provider);
        $response = OutsideCall::send(fn () => $call($token), $reads);
        if ($response->status() === 401) {
            $token = $this->token($provider, refused: $token);
            $response = OutsideCall::send(fn () => $call($token), $reads);
            if ($response->status() === 401) {
                $this->integrations->markError($provider, "{$provider->label()} no longer accepts the connection. Connect it again.");
            }
        }

        return $response;
    }

    /** The account behind the sign-in, asked again now. */
    public function identify(Provider $provider): array
    {
        return $provider === Provider::Google ? $this->googleAccount($this->token($provider)) : $this->xeroOrganisation($this->token($provider));
    }

    public function remember(Provider $provider, array $settings): void
    {
        $integration = $this->integrations->get($provider);
        $integration->fill(['settings' => [...$integration->settings ?? [], ...$settings]])->save();
    }

    private function callback(Provider $provider): string
    {
        return route('admin.connections.callback', ['provider' => $provider->value]);
    }

    private function appConfigured(PlatformIntegration $integration): bool
    {
        return filled($integration->setting('client_id')) && filled($integration->setting('workspace_id')) && $integration->hasCredentials() && filled($integration->credentials['client_secret'] ?? null);
    }

    private function tokens(array $answer): array
    {
        return ['access_token' => $answer['access_token'], 'refresh_token' => $answer['refresh_token'] ?? null, 'expires_at' => now()->addSeconds((int) ($answer['expires_in'] ?? 1800))->getTimestamp()];
    }

    /** A refused request means signing in again; an unreachable service keeps the connection. */
    private function tokenRequest(PlatformIntegration $integration, array $parameters, ?Provider $refreshing = null): array
    {
        $provider = $integration->provider;
        try {
            $response = Http::asForm()->acceptJson()->timeout(20)->connectTimeout(8)->withBasicAuth($integration->setting('client_id'), $integration->credentials['client_secret'])->post(config("portal.connectors.$provider->value.token_url"), $parameters);
        } catch (ConnectionException) {
            throw new ConnectorException("{$provider->label()} could not be reached. Try again later.");
        }
        if ($response->successful() && filled($response->json('access_token'))) {
            return $response->json();
        }
        if ($response->serverError() || $response->status() === 429) {
            throw new ConnectorException("{$provider->label()} is busy. Try again later.");
        }
        $code = preg_replace('/[^a-z_]/', '', mb_substr((string) $response->json('error'), 0, 60));
        $message = "{$provider->label()} refused the sign-in".($code ? " ($code)" : '').'. Connect it again.';
        if ($refreshing) {
            $this->integrations->markError($refreshing, $message);
        }

        throw new ConnectorException($message);
    }

    private function googleAccount(string $token): array
    {
        $email = $this->read('https://openidconnect.googleapis.com/v1/userinfo', $token)['email'] ?? null;

        return ['account_name' => $email ?: throw new ConnectorException('Google did not say which account was connected. Allow the email address.')];
    }

    private function xeroOrganisation(string $token): array
    {
        $organisations = array_values(array_filter($this->read('https://api.xero.com/connections', $token), fn ($row) => ($row['tenantType'] ?? null) === 'ORGANISATION'));
        if (count($organisations) !== 1) {
            throw new ConnectorException($organisations ? 'More than one Xero organisation is connected to this app. Disconnect the others in Xero, so invoices cannot go to the wrong one.' : 'No Xero organisation was chosen.');
        }

        return ['tenant_id' => $organisations[0]['tenantId'], 'account_name' => $organisations[0]['tenantName']];
    }

    private function read(string $url, string $token): array
    {
        try {
            $response = Http::withToken($token)->acceptJson()->timeout(20)->get($url);
        } catch (ConnectionException) {
            throw new ConnectorException('The service could not be reached. Try again later.');
        }

        return $response->successful() ? (array) $response->json() : throw new ConnectorException('The account could not be read. Connect again.');
    }
}
