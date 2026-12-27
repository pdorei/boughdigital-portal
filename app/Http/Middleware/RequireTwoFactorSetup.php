<?php

namespace App\Http\Middleware;

use App\Services\Auth\SignInService;
use App\Services\Auth\TwoFactorService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps two-factor from being skipped. A session counts only when its code
 * step was passed, and Admins who must set it up reach nothing else once
 * their time is up. Also used for MCP tokens, which have no session.
 */
class RequireTwoFactorSetup
{
    public function __construct(private TwoFactorService $twoFactor, private SignInService $signIn) {}

    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->hasSession();
        $user = $session ? $request->user('web') : $request->user();
        if (! $user) {
            return $next($request);
        }
        if ($session && $this->twoFactor->isEnabled($user) && ! $this->signIn->passed($request, $user)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            abort_if($request->expectsJson(), 401, 'Sign in again with your two-factor code.');

            return redirect()->route('login')->withErrors(['email' => 'Sign in again with your two-factor code.']);
        }
        if ($request->routeIs('two-factor.*', 'logout', 'login') || ! $this->twoFactor->isBlocked($user)) {
            return $next($request);
        }
        abort_if(! $session || $request->expectsJson(), 403, 'Set up two-factor authentication first.');

        return redirect()->route('two-factor.settings');
    }
}
