<?php

namespace App\Http\Controllers\Auth;

use App\Enums\ActivityEvent;
use App\Http\Controllers\Controller;
use App\Models\Article;
use App\Models\Client;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Support\Routing\HomePath;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AuthenticatedSessionController extends Controller
{
    private const NO_WORKSPACE_MESSAGE = 'Your account is not assigned to an active workspace. Please contact your administrator.';

    public function home(Request $request): RedirectResponse
    {
        $user = $request->user();

        if (! $user) {
            return redirect()->route('login');
        }

        return $this->redirectHome($request, $user);
    }

    public function create(Request $request): View|RedirectResponse
    {
        if ($request->user()) {
            return $this->redirectHome($request, $request->user());
        }

        return view('welcome', ['page' => 'login']);
    }

    public function store(Request $request, ActivityLogger $activity): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'remember_me' => ['nullable'],
        ]);

        $key = strtolower($credentials['email']).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'email' => __('auth.throttle', [
                    'seconds' => RateLimiter::availableIn($key),
                    'minutes' => ceil(RateLimiter::availableIn($key) / 60),
                ]),
            ]);
        }

        $user = User::query()->where('email', $credentials['email'])->first();

        if (! $user || ! $user->is_active || ! Hash::check($credentials['password'], $user->password)) {
            RateLimiter::hit($key);

            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        RateLimiter::clear($key);

        if (HomePath::for($user) === null) {
            throw ValidationException::withMessages(['email' => self::NO_WORKSPACE_MESSAGE]);
        }

        Auth::login($user, $request->boolean('remember_me'));
        $request->session()->regenerate();
        $user->forceFill(['last_login' => now()])->save();

        $destination = $this->intendedPath($request, $user);
        $workspace = $user->isSuperAdmin() ? null : $user->activeWorkspaces()->where('slug', explode('/', $destination)[1])->first();
        $activity->log(ActivityEvent::UserLogin, $workspace, $user, $user, ['name' => $user->name]);

        return redirect()->to($destination);
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private function redirectHome(Request $request, User $user): RedirectResponse
    {
        $home = HomePath::for($user);

        if ($home) {
            return redirect($home);
        }

        $this->destroy($request);

        return redirect()->route('login')->withErrors(['email' => self::NO_WORKSPACE_MESSAGE]);
    }

    /**
     * Only honour an intended URL inside an area the user can actually open.
     */
    private function intendedPath(Request $request, User $user): string
    {
        $home = HomePath::for($user);
        $intended = $request->session()->pull('url.intended');

        if (! is_string($intended)) {
            return $home;
        }
        $origin = $request->getSchemeAndHttpHost();
        if (str_starts_with($intended, $origin.'/')) {
            $intended = substr($intended, strlen($origin));
        }
        if (! preg_match('~^/([a-z0-9-]+)/[a-zA-Z0-9/_-]+(?:\?[^#]*)?$~D', $intended, $match)
            || str_contains($intended, '\\') || preg_match('/[\x00-\x1f]/', $intended)) {
            return $home;
        }
        if ($user->isSuperAdmin()) {
            return $match[1] === 'admin' ? $intended : $home;
        }
        $workspace = $user->activeWorkspaces()->where('slug', $match[1])->first();
        if (! $workspace) {
            return $home;
        }
        try {
            $route = app('router')->getRoutes()->match(Request::create($intended, 'GET'));
        } catch (HttpExceptionInterface) {
            return $home;
        }
        if (! $route->named('workspace.*') || $route->named('workspace.api.*')) {
            return $home;
        }
        if ($user->hasDirectoryAccess($workspace)) {
            if ($route->named('workspace.clients.show')) {
                return $user->grantedClients($workspace->id)->where('clients.slug', $route->parameter('client'))->exists()
                    ? $intended : $home;
            }

            return $route->named('workspace.dashboard', 'workspace.clients') ? $intended : $home;
        }
        if (! $user->hasInternalAccess($workspace)) {
            return $route->named('workspace.dashboard') ? $intended : $home;
        }
        $required = match (explode('/', parse_url($intended, PHP_URL_PATH))[2] ?? '') {
            'team' => 'workspace.members.view','activity' => 'workspace.activity.view','tasks' => 'operations.tasks.view','clients' => 'workspace.clients.view','documents' => 'operations.documents.view','settings' => 'workspace.settings.view',default => null,
        };
        if ($required && ! $user->hasPermission($required, $workspace)) {
            return $home;
        }

        if ($route->named('workspace.clients.create') && ! $user->can('create', [Client::class, $workspace])) {
            return $home;
        }
        if ($route->hasParameter('user') && ! $workspace->memberships()->where('user_id', $route->parameter('user'))->exists()) {
            return $home;
        }
        if ($route->hasParameter('client')) {
            $client = $workspace->clients()->where('slug', $route->parameter('client'))->first();
            if (! $client || ! $user->can($route->named('workspace.clients.edit') ? 'update' : 'view', $client)) {
                return $home;
            }
            if ($route->named('workspace.articles.create') && ! $user->can('create', [Article::class, $client])) {
                return $home;
            }
            if ($route->hasParameter('article')) {
                $article = $client->articles()->find($route->parameter('article'));
                if (! $article || ! $user->can($route->named('workspace.articles.edit') ? 'update' : 'view', $article)) {
                    return $home;
                }
            }
        }

        return $intended;
    }

    public function choose(Request $request): View|RedirectResponse
    {
        $home = HomePath::for($request->user());

        return $home === '/choose-workspace' ? view('welcome', ['page' => 'choose-workspace']) : $this->redirectHome($request, $request->user());
    }
}
