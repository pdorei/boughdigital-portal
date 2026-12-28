<?php

namespace App\Services\Integrations;

use App\Enums\ActivityEvent;
use App\Enums\IntegrationStatus;
use App\Enums\PlatformIntegrationProvider;
use App\Models\PlatformIntegration;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Services\Connectors\ConnectionHealth;
use App\Services\Connectors\ServiceConnections;
use App\Services\Upwork\UpworkDriver;
use App\Services\Upwork\UpworkPermissions;
use App\Services\Upwork\UpworkSchemaCheck;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stores platform-level connections (Upwork, Claude) and their encrypted
 * credentials. publicStatus() is the only shape that leaves the backend: it
 * exposes configured flags, never keys or tokens. Activity entries record
 * what changed, never secret values.
 */
class PlatformIntegrationService
{
    /** Upwork: a refresh token lasts two weeks from its last use. */
    public const UPWORK_REFRESH_TOKEN_DAYS = 14;

    /**
     * The Upwork API key (entered on Connections) lives in the same encrypted
     * credentials as the account's tokens, under these keys. Connecting,
     * refreshing and disconnecting replace the tokens and keep the key.
     */
    public const UPWORK_APP_KEYS = ['client_id', 'client_secret'];

    public function __construct(private ActivityLogger $activity) {}

    public function get(PlatformIntegrationProvider $provider): PlatformIntegration
    {
        return PlatformIntegration::for($provider);
    }

    /**
     * @return array<string, mixed>
     */
    public function publicStatus(PlatformIntegrationProvider $provider): array
    {
        $integration = $this->get($provider);

        $status = [
            'provider' => $provider->value,
            'label' => $provider->label(),
            'status' => ($integration->status ?? IntegrationStatus::Disconnected)->value,
            'connected' => $integration->isConnected(),
            'credential_configured' => $integration->hasCredentials(),
            'connected_at' => $integration->connected_at?->toISOString(),
            'last_refreshed_at' => $integration->last_refreshed_at?->toISOString(),
            'last_error' => $integration->last_error,
            'last_success_at' => $integration->last_success_at?->toISOString(),
            'last_error_at' => $integration->last_error ? $integration->last_error_at?->toISOString() : null,
            'last_tested_at' => $integration->last_tested_at?->toISOString(),
            'can_retry' => ConnectionHealth::canRetry($provider),
            'can_test' => in_array($provider->value, ConnectionHealth::TESTS, true),
        ];

        if ($provider === PlatformIntegrationProvider::Upwork) {
            $status['account_name'] = $integration->setting('account_name');
            $status['needs_reconnect'] = $integration->exists && $integration->status === IntegrationStatus::Error;
            $status['last_tested_at'] = $integration->setting('last_tested_at') ?? $status['last_tested_at'];
            $status['refresh_token_expires_at'] = $integration->isConnected() ? $integration->setting('refresh_token_expires_at') : null;
            $app = $this->upworkApp();
            $status['driver'] = UpworkDriver::configured();
            $status['driver_problem'] = UpworkDriver::problem();
            $status['app_client_id_configured'] = filled($app['client_id']);
            $status['app_secret_configured'] = filled($app['client_secret']);
            $status['app_configured'] = UpworkDriver::usesFixtures() || (filled($app['client_id']) && filled($app['client_secret']));
            $status['redirect_uri'] = config('upwork.redirect_uri') ?: route('admin.upwork.oauth.callback');
            // Upwork sends the browser to that address. When it is another site, connecting cannot finish here.
            $status['redirect_elsewhere'] = ! UpworkDriver::usesFixtures() && strcasecmp((string) parse_url($status['redirect_uri'], PHP_URL_HOST), request()->getHost()) !== 0 ? parse_url($status['redirect_uri'], PHP_URL_HOST) : null;
            $status['test_data'] = UpworkDriver::usesFixtures();
            $status['permissions'] = app(UpworkPermissions::class)->list();
            $status['permissions_checked_at'] = $integration->isConnected() ? $integration->setting('permissions.checked_at') : null;
            $status['rate_limited_until'] = $integration->setting('rate_limited_until');
            $status['schema_check'] = $this->publicSchemaCheck($integration->setting('schema_check'));
            $status['apply_identity'] = $integration->setting('apply_identity.organization_title');
        }

        if (ServiceConnections::supports($provider)) {
            $status = [...$status, ...app(ServiceConnections::class)->status($provider)];
        }

        if ($provider === PlatformIntegrationProvider::Anthropic) {
            $status['model'] = $integration->setting('model', config('services.anthropic.default_model'));
            $status['fit_model'] = $integration->setting('fit_model', config('services.anthropic.default_fit_model'));
            $status['monthly_cap_usd'] = (float) $integration->setting('monthly_cap_usd', config('services.anthropic.default_monthly_cap_usd'));
            $usage = $integration->setting('usage.'.now()->format('Y-m'), []);
            $status['usage_this_month'] = [
                'input_tokens' => (int) ($usage['input_tokens'] ?? 0),
                'output_tokens' => (int) ($usage['output_tokens'] ?? 0),
                'cost_usd' => round((float) ($usage['cost_usd'] ?? 0), 4),
            ];
            $status['models'] = collect(config('services.anthropic.models'))
                ->map(fn (array $model, string $id) => ['value' => $id, 'label' => $model['label']])
                ->values()
                ->all();
        }

        return $status;
    }

    /**
     * The Upwork API key, for backend OAuth code only. Never returned to the browser.
     *
     * @return array{client_id: ?string, client_secret: ?string}
     */
    public function upworkApp(): array
    {
        $credentials = $this->get(PlatformIntegrationProvider::Upwork)->credentials ?? [];

        return [
            'client_id' => filled($credentials['client_id'] ?? null) ? (string) $credentials['client_id'] : null,
            'client_secret' => filled($credentials['client_secret'] ?? null) ? (string) $credentials['client_secret'] : null,
        ];
    }

    /**
     * Saves the Upwork API key entered on Connections. A blank secret keeps the
     * saved one. Changing the client ID invalidates the account's tokens, so
     * the connection then has to be made again.
     *
     * @param  array{client_id: string, client_secret?: ?string}  $data
     */
    public function updateUpworkApp(User $user, array $data): PlatformIntegration
    {
        $integration = $this->get(PlatformIntegrationProvider::Upwork);
        $credentials = $integration->credentials ?? [];
        $changed = [];

        $clientId = trim($data['client_id']);
        if (($credentials['client_id'] ?? null) !== $clientId) {
            $credentials['client_id'] = $clientId;
            $changed[] = 'client_id';
        }

        $secret = trim((string) ($data['client_secret'] ?? ''));
        if ($secret !== '' && ($credentials['client_secret'] ?? null) !== $secret) {
            $credentials['client_secret'] = $secret;
            $changed[] = 'client_secret';
        }

        if ($changed === []) {
            return $integration;
        }

        $reconnect = in_array('client_id', $changed, true) && $integration->isConnected();

        if ($reconnect) {
            $credentials = array_intersect_key($credentials, array_flip(self::UPWORK_APP_KEYS));
            $integration->status = IntegrationStatus::Disconnected;
            $integration->connected_at = null;
            $integration->last_error = 'The Upwork API key changed. Connect Upwork again.';
        }

        $integration->credentials = $credentials;
        $integration->status ??= IntegrationStatus::Disconnected;
        $integration->save();

        // Field names only, never the values.
        $this->activity->log(ActivityEvent::PlatformIntegrationUpdated, null, $user, $integration, [
            'provider' => 'upwork',
            'fields' => $changed,
            'disconnected' => $reconnect,
        ]);

        return $integration;
    }

    /**
     * Saves OAuth tokens after a successful consent (or a token refresh).
     *
     * @param  array{access_token: string, refresh_token: ?string, expires_at: ?int}  $tokens
     */
    public function storeUpworkTokens(array $tokens, ?User $user = null, ?string $accountName = null, bool $refresh = false): PlatformIntegration
    {
        $integration = $this->get(PlatformIntegrationProvider::Upwork);
        $wasConnected = $integration->isConnected();

        // Upwork may or may not rotate the refresh token: keep the current one
        // when a refresh response does not include a new one.
        if ($refresh && blank($tokens['refresh_token'] ?? null)) {
            $tokens['refresh_token'] = $integration->credentials['refresh_token'] ?? null;
        }

        $integration->forceFill([
            'credentials' => [...$this->upworkAppCredentials($integration), ...$tokens],
            'status' => IntegrationStatus::Connected,
            'last_refreshed_at' => now(),
            'last_error' => null,
        ]);

        // Upwork documents refresh tokens as valid for two weeks from their
        // last use. Stored as a non-secret estimate for the Connections page.
        $settings = $integration->settings ?? [];
        $settings['refresh_token_expires_at'] = filled($tokens['refresh_token'] ?? null)
            ? now()->addDays(self::UPWORK_REFRESH_TOKEN_DAYS)->toISOString()
            : null;

        if (! $refresh) {
            $integration->connected_at = now();
            $integration->connected_by = $user?->id;
            $settings['account_name'] = $accountName;
        }

        $integration->settings = $settings;

        $integration->save();

        if (! $refresh && $user) {
            $this->activity->log(ActivityEvent::UpworkConnected, null, $user, $integration, [
                'provider' => 'upwork',
                'account_name' => $accountName,
                'reconnected' => $wasConnected,
            ]);
        }

        return $integration;
    }

    /**
     * A blank API key keeps the saved one.
     *
     * @param  array{api_key?: ?string, model?: string, fit_model?: string, monthly_cap_usd?: float|int|string}  $data
     */
    public function updateAnthropic(User $user, array $data): PlatformIntegration
    {
        $integration = $this->get(PlatformIntegrationProvider::Anthropic);
        $changed = [];

        $apiKey = trim((string) ($data['api_key'] ?? ''));
        if ($apiKey !== '') {
            $integration->credentials = ['api_key' => $apiKey];
            $integration->status = IntegrationStatus::Connected;
            $integration->connected_at = now();
            $integration->connected_by = $user->id;
            $integration->last_error = null;
            $changed[] = 'api_key';
        }

        $settings = $integration->settings ?? [];
        foreach (['model', 'fit_model', 'monthly_cap_usd'] as $field) {
            if (array_key_exists($field, $data) && ($settings[$field] ?? null) != $data[$field]) {
                $settings[$field] = $field === 'monthly_cap_usd' ? (float) $data[$field] : $data[$field];
                $changed[] = $field;
            }
        }
        $integration->settings = $settings;
        $integration->status ??= IntegrationStatus::Disconnected;
        $integration->save();

        if ($changed !== []) {
            $this->activity->log(ActivityEvent::PlatformIntegrationUpdated, null, $user, $integration, [
                'provider' => 'anthropic',
                'fields' => $changed,
            ]);
        }

        return $integration;
    }

    /**
     * Clears the credentials but keeps the record (and Claude's usage history).
     */
    public function disconnect(PlatformIntegrationProvider $provider, User $user): PlatformIntegration
    {
        $integration = $this->get($provider);

        // Disconnecting Upwork removes the account's tokens; the API key stays.
        $kept = $provider === PlatformIntegrationProvider::Upwork ? $this->upworkAppCredentials($integration) : [];

        $integration->forceFill([
            'credentials' => $kept ?: null,
            'status' => IntegrationStatus::Disconnected,
            'connected_at' => null,
            'last_error' => null,
        ])->save();

        $this->activity->log(
            $provider === PlatformIntegrationProvider::Upwork ? ActivityEvent::UpworkDisconnected : ActivityEvent::PlatformIntegrationUpdated,
            null,
            $user,
            $integration,
            ['provider' => $provider->value, 'disconnected' => true],
        );

        return $integration;
    }

    /**
     * Stores a non-secret Upwork setting (schema check result, identity,
     * cooldown) without touching credentials.
     */
    public function putUpworkSetting(string $key, mixed $value): void
    {
        // Locked, so a cooldown saved at the same moment is not written over.
        DB::transaction(function () use ($key, $value): void {
            $integration = PlatformIntegration::query()->where('provider', PlatformIntegrationProvider::Upwork->value)->lockForUpdate()->first();
            if (! $integration) {
                return;
            }
            $settings = $integration->settings ?? [];
            data_set($settings, $key, $value);
            $integration->forceFill(['settings' => $settings])->save();
        });
    }

    public function markError(PlatformIntegrationProvider $provider, string $message): void
    {
        $integration = $this->get($provider);

        if (! $integration->exists) {
            return;
        }

        $known = $integration->status === IntegrationStatus::Error;
        $integration->forceFill(['status' => IntegrationStatus::Error, 'last_error' => mb_substr($message, 0, 500), 'last_error_at' => now()])->save();
        if (! $known) {
            $this->activity->log(ActivityEvent::PlatformIntegrationChecked, null, null, $integration, ['provider' => $provider->value, 'ok' => false, 'message' => $integration->last_error, 'test' => false], $provider->value);
        }
    }

    /**
     * Shows a problem on the connection (e.g. a missing API scope) without
     * changing its status: the credentials still work.
     */
    public function recordProblem(PlatformIntegrationProvider $provider, string $message): void
    {
        $integration = $this->get($provider);

        if (! $integration->exists) {
            return;
        }

        $integration->forceFill(['last_error' => mb_substr($message, 0, 500)])->save();
    }

    /**
     * Removes a shown problem that starts with one of $starts, once the work that reported it succeeds. Others stay.
     *
     * @param  list<string>  $starts
     */
    public function clearProblem(PlatformIntegrationProvider $provider, array $starts): void
    {
        $integration = $this->get($provider);

        if ($integration->exists && Str::startsWith((string) $integration->last_error, $starts)) {
            $integration->forceFill(['last_error' => null])->save();
        }
    }

    /**
     * What a service answered, during its work or to a test somebody started.
     * The history gets every test, and otherwise only the moment something
     * broke or worked again. The message never holds a key or an address.
     *
     * @param  ?string  $from  the work that asks; a problem with a name is only cleared by the same work or by a test
     */
    public function answered(PlatformIntegrationProvider $provider, ?string $problem, ?User $tester = null, ?string $from = null): void
    {
        $integration = $this->get($provider);
        if (! $integration->exists) {
            if (! ServiceConnections::isShared($provider)) {
                return;
            }
            // Set up on the server only, so nothing was saved here yet.
            $integration = PlatformIntegration::query()->createOrFirst(['provider' => $provider->value], ['status' => IntegrationStatus::Disconnected]);
        }
        $before = $integration->last_error;
        $problem = $problem === null ? null : mb_substr($problem, 0, 500);
        // What was refused stays refused until somebody connects again, or a test proves it works.
        $refused = $integration->status === IntegrationStatus::Error;
        $ofOther = $before !== null && $integration->last_error_from !== null && $integration->last_error_from !== $from;
        $keep = $problem === null && ! $tester && ($refused || $ofOther);
        $integration->forceFill([
            ...$refused && $problem === null && $tester ? ['status' => IntegrationStatus::Connected] : [],
            ...$keep ? [] : ['last_error' => $problem, 'last_error_from' => $problem === null ? null : $from],
            ...$problem !== null ? ['last_error_at' => now()] : ($tester ? [] : ['last_success_at' => now()]),
            ...$tester ? ['last_tested_at' => now()] : [],
        ])->save();

        if ($tester || (! $keep && ($problem === null) !== ($before === null))) {
            $this->activity->log(ActivityEvent::PlatformIntegrationChecked, null, $tester, $integration, ['provider' => $provider->value, 'ok' => $problem === null, 'message' => $problem ?? 'It works.', 'test' => $tester !== null], $tester ? 'portal' : $provider->value);
        }
    }

    /** A test somebody ran, in the history of the connection. The message never holds a key. */
    public function logTest(PlatformIntegrationProvider $provider, User $user, bool $ok, string $message): void
    {
        $this->activity->log(ActivityEvent::PlatformIntegrationChecked, null, $user, $this->get($provider), ['provider' => $provider->value, 'ok' => $ok, 'message' => mb_substr($message, 0, 500), 'test' => true]);
    }

    /**
     * A successful connection test: clears any earlier problem and records
     * when it passed (and the account name Upwork reported).
     */
    public function recordSuccessfulTest(PlatformIntegrationProvider $provider, ?string $accountName = null): void
    {
        $integration = $this->get($provider);

        if (! $integration->exists) {
            return;
        }

        $settings = [...($integration->settings ?? []), 'last_tested_at' => now()->toISOString()];

        if (filled($accountName)) {
            $settings['account_name'] = $accountName;
        }

        $integration->forceFill(['last_error' => null, 'settings' => $settings])->save();
    }

    /**
     * Adds token usage to the month's total under a row lock, so parallel
     * queue workers do not overwrite each other's counts.
     */
    public function recordAnthropicUsage(int $inputTokens, int $outputTokens, float $costUsd): void
    {
        DB::transaction(function () use ($inputTokens, $outputTokens, $costUsd): void {
            $integration = PlatformIntegration::query()
                ->where('provider', PlatformIntegrationProvider::Anthropic->value)
                ->lockForUpdate()
                ->first();

            if (! $integration) {
                return;
            }

            $month = now()->format('Y-m');
            $settings = $integration->settings ?? [];
            $usage = $settings['usage'][$month] ?? [];

            $settings['usage'][$month] = [
                'input_tokens' => (int) ($usage['input_tokens'] ?? 0) + $inputTokens,
                'output_tokens' => (int) ($usage['output_tokens'] ?? 0) + $outputTokens,
                'cost_usd' => round((float) ($usage['cost_usd'] ?? 0) + $costUsd, 6),
            ];

            $integration->settings = $settings;
            $integration->save();
        });
    }

    /**
     * @return array<string, string>
     */
    private function upworkAppCredentials(PlatformIntegration $integration): array
    {
        return array_filter(
            array_intersect_key($integration->credentials ?? [], array_flip(self::UPWORK_APP_KEYS)),
            fn ($value) => filled($value),
        );
    }

    /**
     * @param  array<string, mixed>|null  $check
     * @return array<string, mixed>|null
     */
    private function publicSchemaCheck(?array $check): ?array
    {
        if (! $check) {
            return null;
        }

        return [
            'checked_at' => $check['checked_at'] ?? null,
            'error' => $check['error'] ?? null,
            'groups' => collect($check['groups'] ?? [])->map(fn (array $group) => [
                'ok' => (bool) ($group['ok'] ?? false),
                'state' => UpworkSchemaCheck::state($group),
                'missing' => array_values($group['missing'] ?? []),
                'failed_type' => $group['failed_type'] ?? null,
                'problem' => $group['problem'] ?? null,
                'next_step' => $group['next_step'] ?? null,
                'checked' => $group['checked'] ?? null,
                'total' => $group['total'] ?? null,
            ])->all(),
        ];
    }

    public function anthropicSpendThisMonth(): float
    {
        return (float) $this->get(PlatformIntegrationProvider::Anthropic)->setting('usage.'.now()->format('Y-m').'.cost_usd', 0);
    }
}
