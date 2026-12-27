<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Upwork\Client\UpworkApiException;
use App\Services\Upwork\UpworkDriver;
use App\Services\Upwork\UpworkOAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Upwork OAuth2 consent. The state value is kept in the session and checked
 * on the callback so a forged callback cannot attach another account.
 */
class UpworkOAuthController extends Controller
{
    private const RETURN_TO = '/admin/connections';

    public function __construct(private UpworkOAuthService $oauth) {}

    public function connect(Request $request): RedirectResponse
    {
        $this->authorize('manage-platform-settings');

        if ($problem = UpworkDriver::problem()) {
            return redirect(self::RETURN_TO)->with('status', $problem);
        }

        if ($this->oauth->usesFixtures()) {
            $this->oauth->connectFixtures($request->user());

            return redirect(self::RETURN_TO)->with('status', 'Test data is on: Upwork is not really connected and no API calls are made.');
        }

        if (! $this->oauth->appConfigured()) {
            return redirect(self::RETURN_TO)->with('status', 'Enter the Upwork API key (client ID and secret) on this page before connecting Upwork.');
        }

        $state = Str::random(40);
        $request->session()->put('upwork_oauth_state', $state);

        return redirect()->away($this->oauth->authorizationUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $this->authorize('manage-platform-settings');

        $expected = $request->session()->pull('upwork_oauth_state');

        if (! $expected || ! hash_equals($expected, (string) $request->query('state'))) {
            return redirect(self::RETURN_TO)->with('status', 'Upwork connection failed: the request could not be verified. Start from this page with Connect Upwork, stay in the same browser and use the portal address that the callback has: '.$this->oauth->redirectUri());
        }

        if ($request->filled('error') || ! $request->filled('code')) {
            return redirect(self::RETURN_TO)->with('status', $this->refusal((string) $request->query('error')));
        }

        try {
            $this->oauth->completeAuthorization((string) $request->query('code'), $request->user());
        } catch (UpworkApiException $exception) {
            // Covers a refused code (UpworkAuthenticationException) and an unreachable token endpoint.
            report($exception);

            return redirect(self::RETURN_TO)->with('status', 'Upwork connection failed: '.$exception->getMessage());
        }

        return redirect(self::RETURN_TO)->with('status', 'Upwork connected successfully. Now test the connection and check the permissions.');
    }

    /** Only codes we know are explained; the text in the address is never repeated. */
    private function refusal(string $code): string
    {
        return match ($code) {
            '', 'access_denied' => 'Upwork connection was cancelled: permission was refused on the Upwork page. Press Connect Upwork again and allow access.',
            'redirect_uri_mismatch' => 'Upwork connection failed: the callback address is wrong. The Upwork key must have exactly this address: '.$this->oauth->redirectUri(),
            'invalid_client', 'unauthorized_client' => 'Upwork connection failed: the Upwork key is wrong or not active. Check the client ID and secret.',
            'invalid_scope' => 'Upwork connection failed: the key does not have the permissions it asks for. Check them in the Upwork API Center.',
            'server_error', 'temporarily_unavailable' => 'Upwork connection failed: Upwork has a problem at the moment. Try again in a few minutes.',
            default => 'Upwork connection failed: Upwork returned an error. Try again.',
        };
    }
}
