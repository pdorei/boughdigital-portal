<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Auth\GoogleSignInService;
use App\Services\Auth\SignInService;
use App\Support\Routing\HomePath;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class GoogleSignInController extends Controller
{
    public function __construct(private GoogleSignInService $google) {}

    public function redirect(Request $request): RedirectResponse
    {
        abort_unless(GoogleSignInService::isConfigured(), 404);
        $flow = $this->google->begin();
        $request->session()->put('google.flow', $flow);

        return redirect()->away($flow['url']);
    }

    public function callback(Request $request, SignInService $signIn): RedirectResponse
    {
        abort_unless(GoogleSignInService::isConfigured(), 404);
        $flow = $request->session()->pull('google.flow');
        if (! is_array($flow) || ! hash_equals($flow['state'], (string) $request->query('state')) || ! $request->filled('code')) {
            return redirect()->route('login')->withErrors(['email' => 'Google sign-in was cancelled or expired. Try again.']);
        }
        try {
            $user = $this->google->user((string) $request->query('code'), $flow['verifier'], $flow['nonce']);
        } catch (ValidationException $exception) {
            return redirect()->route('login')->withErrors($exception->errors());
        }
        if (DatabaseContext::forUser($user->id, fn () => HomePath::for($user)) === null) {
            return redirect()->route('login')->withErrors(['email' => 'Your account is not assigned to an active workspace. Please contact your administrator.']);
        }

        return $signIn->start($request, $user);
    }
}
