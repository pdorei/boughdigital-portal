<?php

namespace App\Http\Controllers\Admin\Api;

use App\Enums\PlatformIntegrationProvider;
use App\Http\Controllers\Controller;
use App\Services\Connectors\ConnectionHealth;
use App\Services\Connectors\ServiceConnections;
use App\Services\Integrations\PlatformIntegrationService;
use App\Services\Upwork\Client\UpworkApiException;
use App\Services\Upwork\Client\UpworkAuthenticationException;
use App\Services\Upwork\Client\UpworkRateLimitedException;
use App\Services\Upwork\UpworkConnectionTester;
use App\Services\Upwork\UpworkDriver;
use App\Services\Upwork\UpworkPermissions;
use App\Services\Upwork\UpworkSchemaCheck;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin > Connections. Responses carry configured flags only: API keys and
 * OAuth tokens never leave the backend.
 */
class PlatformConnectionController extends Controller
{
    public function __construct(private PlatformIntegrationService $integrations) {}

    public function index(): JsonResponse
    {
        $this->authorize('manage-platform-settings');

        return response()->json(['data' => $this->connections()]);
    }

    public function updateAnthropic(Request $request): JsonResponse
    {
        $this->authorize('manage-platform-settings');

        $models = array_keys(config('services.anthropic.models', []));
        $data = $request->validate([
            'api_key' => ['nullable', 'string', 'min:20', 'max:300', 'regex:/^\S+$/'],
            'model' => ['sometimes', Rule::in($models)],
            'fit_model' => ['sometimes', Rule::in($models)],
            'monthly_cap_usd' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
        ], ['api_key.regex' => 'The API key cannot contain spaces.']);

        $this->integrations->updateAnthropic($request->user(), $data);

        return response()->json(['data' => $this->connections(), 'message' => 'Claude connection saved.']);
    }

    /**
     * The Upwork API key (client ID and secret from Upwork's developer
     * portal). Stored encrypted; a blank secret keeps the saved one.
     */
    public function updateUpworkApp(Request $request): JsonResponse
    {
        $this->authorize('manage-platform-settings');

        $data = $request->validate([
            'client_id' => ['required', 'string', 'min:8', 'max:200', 'regex:/^\S+$/'],
            'client_secret' => ['nullable', 'string', 'min:8', 'max:300', 'regex:/^\S+$/'],
        ], [
            'client_id.regex' => 'The client ID cannot contain spaces.',
            'client_secret.regex' => 'The client secret cannot contain spaces.',
        ]);

        if (blank($data['client_secret'] ?? null) && ! $this->integrations->publicStatus(PlatformIntegrationProvider::Upwork)['app_secret_configured']) {
            return response()->json(['message' => 'Enter the client secret.', 'errors' => ['client_secret' => ['Enter the client secret.']]], 422);
        }

        $this->integrations->updateUpworkApp($request->user(), $data);

        return response()->json(['data' => $this->connections(), 'message' => 'Upwork API key saved.']);
    }

    /**
     * Runs the schema-check lock now (one counted call for every type not
     * confirmed today) and reports which features are open. A failed check is a normal answer, not an HTTP error.
     */
    public function checkUpworkSchema(UpworkSchemaCheck $schema): JsonResponse
    {
        $this->authorize('manage-platform-settings');

        if (UpworkDriver::problem() || UpworkDriver::usesFixtures()) {
            return response()->json(['data' => $this->connections(), 'ok' => false, 'message' => UpworkDriver::problem() ?? 'The portal uses test data and makes no Upwork calls, so there is no schema to check.']);
        }

        if (! $this->integrations->get(PlatformIntegrationProvider::Upwork)->isConnected()) {
            return response()->json(['data' => $this->connections(), 'ok' => false, 'message' => 'Connect Upwork first.']);
        }

        try {
            $result = $schema->check();
        } catch (UpworkRateLimitedException|UpworkAuthenticationException|UpworkApiException $exception) {
            return response()->json(['data' => $this->connections(), 'ok' => false, 'message' => 'The schema check stopped: '.$exception->getMessage().' Confirmed types are kept.']);
        }

        $states = collect($result['groups'])->map(UpworkSchemaCheck::state(...));
        $missing = $states->filter(fn (string $state) => $state === 'missing')->keys()->implode(', ');
        $unchecked = $states->filter(fn (string $state) => $state === 'unchecked')->keys()->implode(', ');
        $passed = $missing === '' && $unchecked === '';

        return response()->json([
            'data' => $this->connections(),
            'ok' => $passed,
            'message' => $passed
                ? 'Upwork schema check passed: searching, sending and the reads switched on here can be used.'
                : 'Upwork schema check: '.($missing ? "fields are missing for $missing. " : '').($unchecked ? "Could not check $unchecked. " : '').'These stay locked. See the Upwork card for the next step.',
        ]);
    }

    /** Google, Xero, WhatsApp and Google Places. A blank secret keeps the saved one. */
    public function updateService(Request $request, ServiceConnections $services, string $provider): JsonResponse
    {
        $this->authorize('manage-platform-settings');
        $provider = PlatformIntegrationProvider::from($provider);
        $fields = array_keys(ServiceConnections::FIELDS[$provider->value]);
        $shared = ServiceConnections::isShared($provider);
        $data = $request->validate([...($shared ? [] : ['workspace_id' => ['required', 'integer']]), ...array_fill_keys($fields, ['nullable', 'string', 'max:2000', 'regex:/^\S+$/'])], array_fill_keys(array_map(fn ($field) => "$field.regex", $fields), 'This cannot contain spaces.'));
        if ($shared) {
            $request->validate(['monthly_units' => ['nullable', 'integer', 'between:100,100000000'], 'webhook' => ['nullable', 'starts_with:https://hooks.slack.com/']], ['webhook.starts_with' => 'Enter the address as Slack shows it. It starts with https://hooks.slack.com/.']);
        }
        $services->save($provider, $request->user(), $data);

        return response()->json(['data' => $this->connections(), 'message' => "{$provider->label()} settings saved."]);
    }

    public function disconnect(Request $request, ServiceConnections $services, string $provider): JsonResponse
    {
        $this->authorize('manage-platform-settings');

        $provider = PlatformIntegrationProvider::tryFrom($provider) ?? abort(404);
        ServiceConnections::supports($provider) ? $services->disconnect($provider, $request->user()) : $this->integrations->disconnect($provider, $request->user());

        return response()->json(['data' => $this->connections(), 'message' => "{$provider->label()} disconnected."]);
    }

    /** One small question to a service. A refusal is a normal answer (ok: false), with what to do about it. */
    public function test(Request $request, ConnectionHealth $health, string $provider): JsonResponse
    {
        $this->authorize('manage-platform-settings');
        $result = $health->test(PlatformIntegrationProvider::from($provider), $request->user());

        return response()->json(['data' => $this->connections(), ...$result]);
    }

    /** Runs the sync of a service now instead of at its next turn. */
    public function retry(ConnectionHealth $health, string $provider): JsonResponse
    {
        $this->authorize('manage-platform-settings');
        $provider = PlatformIntegrationProvider::from($provider);
        abort_unless($health->retry($provider), 422, "{$provider->label()} is not connected.");

        return response()->json(['message' => 'Started. The result appears here in a few minutes.'], 202);
    }

    public function history(ConnectionHealth $health, string $provider): JsonResponse
    {
        $this->authorize('manage-platform-settings');

        return response()->json(['data' => $health->history($this->integrations->get(PlatformIntegrationProvider::from($provider)))]);
    }

    /**
     * One small read-only Upwork call. A failed test is a normal answer
     * (ok: false with the exact reason), not an HTTP error.
     */
    public function testUpwork(Request $request, UpworkConnectionTester $tester): JsonResponse
    {
        $this->authorize('manage-platform-settings');

        $result = $tester->test($request->user());

        return response()->json(['data' => $this->connections(), 'ok' => $result['ok'], 'message' => $result['message']]);
    }

    /** Which permissions the Upwork key has. At most four small read-only calls. */
    public function checkUpworkPermissions(Request $request, UpworkPermissions $permissions): JsonResponse
    {
        $this->authorize('manage-platform-settings');
        $result = $permissions->check($request->user());

        return response()->json(['data' => $this->connections(), ...$result]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function connections(): array
    {
        return collect(PlatformIntegrationProvider::cases())
            ->mapWithKeys(fn (PlatformIntegrationProvider $provider) => [$provider->value => $this->integrations->publicStatus($provider)])
            ->all();
    }
}
