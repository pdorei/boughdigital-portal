<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Auth\SignInService;
use App\Services\Auth\TwoFactorService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class TwoFactorController extends Controller
{
    public function __construct(private TwoFactorService $twoFactor, private SignInService $signIn) {}

    public function challenge(Request $request): View|RedirectResponse
    {
        return $this->signIn->pending($request) ? view('welcome', ['page' => 'two-factor-challenge']) : redirect()->route('login');
    }

    public function verify(Request $request): RedirectResponse
    {
        [$user, $remember] = $this->signIn->pending($request) ?? [null, false];
        if (! $user) {
            return redirect()->route('login')->withErrors(['email' => 'Sign in again. The code step expired.']);
        }
        $code = $request->validate(['code' => ['required', 'string', 'max:20']])['code'];
        // Counted per account, so changing address does not give more guesses.
        $key = "two-factor:$user->id";
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['code' => 'Too many attempts. Wait a few minutes and try again.']);
        }
        if (! $this->twoFactor->verify($user, $code)) {
            RateLimiter::hit($key, 300);
            throw ValidationException::withMessages(['code' => 'That code is not right.']);
        }
        RateLimiter::clear($key);

        return $this->signIn->complete($request, $user, $remember);
    }

    /** The setup page. It opens even when two-factor is required and not yet set up. */
    public function settings(Request $request): View
    {
        return view('welcome', ['page' => 'two-factor-settings', 'pageData' => $this->state($request)]);
    }

    public function begin(Request $request): JsonResponse
    {
        if (! $this->signIn->isFresh($request)) {
            $this->confirmPassword($request);
        }

        return $this->secret($this->twoFactor->begin($request->user()));
    }

    public function confirm(Request $request): JsonResponse
    {
        $codes = $this->twoFactor->confirm($request->user(), $request->validate(['code' => ['required', 'string', 'max:20']])['code']);
        $this->signIn->markPassed($request, $request->user());

        return $this->secret(['recovery_codes' => $codes]);
    }

    public function recoveryCodes(Request $request): JsonResponse
    {
        $this->confirmPassword($request);

        return $this->secret(['recovery_codes' => $this->twoFactor->regenerateRecoveryCodes($request->user())]);
    }

    public function disable(Request $request): JsonResponse
    {
        $this->confirmPassword($request);
        $this->twoFactor->disable($request->user());

        return response()->json(['data' => $this->state($request)]);
    }

    private function state(Request $request): array
    {
        $user = $request->user();

        return [
            'enabled' => $this->twoFactor->isEnabled($user),
            'required' => $this->twoFactor->isRequiredFor($user),
            'blocked' => $this->twoFactor->isBlocked($user),
            'reminder' => $this->twoFactor->reminder($user),
            'needs_password' => ! $this->signIn->isFresh($request),
            'recovery_codes_left' => $this->twoFactor->recoveryCodesLeft($user),
        ];
    }

    private function confirmPassword(Request $request): void
    {
        $request->validate(['password' => ['required', 'current_password']], ['password.current_password' => 'That password is not right.']);
    }

    private function secret(array $data): JsonResponse
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'no-store, private');
    }
}
