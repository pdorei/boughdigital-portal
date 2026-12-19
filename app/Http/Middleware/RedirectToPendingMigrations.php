<?php

namespace App\Http\Middleware;

use App\Services\Database\PendingMigrations;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * After a deploy that adds migrations, sends Super Admins to Admin > Database
 * to run them before using pages that may need the new tables. The Database
 * page, its API and logout are always allowed; if the migrations table cannot
 * be read at all, nothing is blocked here.
 */
class RedirectToPendingMigrations
{
    public function __construct(private PendingMigrations $pending) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->isSuperAdmin() || $this->allowed($request)) {
            return $next($request);
        }

        $count = $this->pending->count();

        if (! $count) {
            return $next($request);
        }

        $message = $count.' pending '.Str::plural('migration', $count).' — run them to finish the update.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'pending_migrations' => $count, 'redirect' => route('admin.database')], 409);
        }

        return redirect()->route('admin.database')->with('status', $message);
    }

    private function allowed(Request $request): bool
    {
        return $request->routeIs('admin.database', 'admin.api.database.*', 'logout')
            || $request->is('build/*', 'storage/*', 'favicon.ico', 'up');
    }
}
