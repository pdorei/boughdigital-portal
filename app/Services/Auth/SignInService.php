<?php

namespace App\Services\Auth;

use App\Enums\ActivityEvent;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Support\Routing\IntendedPath;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The last step of every way to sign in. With two-factor on, nobody is signed
 * in until the code is right: the session holds only who is being checked.
 */
class SignInService
{
    private const PENDING = 'two_factor.pending';

    private const MINUTES = 10;

    private const PASSED = 'two_factor.passed';

    private const FRESH = 'signed_in_at';

    public function __construct(private TwoFactorService $twoFactor, private ActivityLogger $activity) {}

    public function start(Request $request, User $user, bool $remember = false): RedirectResponse
    {
        if ($this->twoFactor->isEnabled($user)) {
            $request->session()->regenerate();
            $request->session()->put(self::PENDING, ['user' => $user->id, 'remember' => $remember, 'until' => now()->addMinutes(self::MINUTES)->timestamp]);

            return redirect()->route('two-factor.challenge');
        }

        return $this->complete($request, $user, $remember);
    }

    /** @return array{0: User, 1: bool}|null */
    public function pending(Request $request): ?array
    {
        $pending = $request->session()->get(self::PENDING);
        $user = is_array($pending) && $pending['until'] > now()->timestamp ? User::query()->find($pending['user']) : null;

        return $user?->is_active ? [$user, (bool) $pending['remember']] : null;
    }

    public function complete(Request $request, User $user, bool $remember): RedirectResponse
    {
        $request->session()->forget(self::PENDING);
        Auth::login($user, $remember);
        $request->session()->regenerate();
        $request->session()->put(self::FRESH, now()->timestamp);
        $this->markPassed($request, $user);
        $user->forceFill(['last_login' => now()])->save();

        $destination = IntendedPath::for($request, $user);
        $workspace = $user->isSuperAdmin() ? null : $user->activeWorkspaces()->where('slug', explode('/', $destination)[1])->first();
        $this->activity->log(ActivityEvent::UserLogin, $workspace, $user, $user, ['name' => $user->name]);

        return redirect()->to($destination);
    }

    /** Ties the session to this two-factor setup, so a reset or a new setup ends older sessions. */
    public function markPassed(Request $request, User $user): void
    {
        $request->session()->put(self::PASSED, $user->two_factor_confirmed_at?->timestamp);
    }

    public function passed(Request $request, User $user): bool
    {
        // The remember-me cookie is only given out after the code step, and is replaced when two-factor is set up.
        if (Auth::guard('web')->viaRemember()) {
            $this->markPassed($request, $user);
        }

        return $request->session()->get(self::PASSED) === $user->two_factor_confirmed_at->timestamp;
    }

    /** A sign-in moments ago proves as much as typing the password again. Google accounts may not know one. */
    public function isFresh(Request $request): bool
    {
        return $request->session()->get(self::FRESH, 0) > now()->subMinutes(self::MINUTES)->timestamp;
    }
}
