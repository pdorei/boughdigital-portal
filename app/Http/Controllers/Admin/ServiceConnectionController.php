<?php

namespace App\Http\Controllers\Admin;

use App\Enums\PlatformIntegrationProvider;
use App\Http\Controllers\Controller;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\ServiceConnections;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Signing in to Google and Xero. The state is kept in the session and used once, so a forged callback cannot attach another account. */
class ServiceConnectionController extends Controller
{
    private const RETURN_TO = '/admin/connections';

    public function __construct(private ServiceConnections $connections) {}

    public function connect(Request $request, string $provider): RedirectResponse
    {
        $this->authorize('manage-platform-settings');
        $state = Str::random(40);
        try {
            $url = $this->connections->authorizationUrl(PlatformIntegrationProvider::from($provider), $state);
        } catch (ConnectorException $exception) {
            return redirect(self::RETURN_TO)->with('status', $exception->getMessage());
        }
        $request->session()->put("connector_state.$provider", $state);

        return redirect()->away($url);
    }

    public function callback(Request $request, string $provider): RedirectResponse
    {
        $this->authorize('manage-platform-settings');
        $service = PlatformIntegrationProvider::from($provider);
        $expected = $request->session()->pull("connector_state.$provider");
        if (! $expected || ! hash_equals($expected, (string) $request->query('state'))) {
            return redirect(self::RETURN_TO)->with('status', "{$service->label()} was not connected: the request could not be verified. Try again.");
        }
        if ($request->filled('error') || ! $request->filled('code')) {
            return redirect(self::RETURN_TO)->with('status', "{$service->label()} was not connected: the sign-in was cancelled.");
        }
        try {
            $account = $this->connections->complete($service, (string) $request->query('code'), $request->user());
        } catch (ConnectorException $exception) {
            return redirect(self::RETURN_TO)->with('status', $exception->getMessage());
        }

        return redirect(self::RETURN_TO)->with('status', "{$service->label()} connected as $account.");
    }
}
