<?php

use App\Http\Middleware\EnsureUpworkMcpToken;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\EnsureWorkspaceAccess;
use App\Http\Middleware\RedirectToInstaller;
use App\Http\Middleware\RedirectToPendingMigrations;
use App\Http\Middleware\RejectUpworkMcpToken;
use App\Http\Middleware\ResolveWorkspace;
use App\Support\DatabaseUpdating;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        then: function (): void {
            require __DIR__.'/../routes/api.php';
            require __DIR__.'/../routes/ai.php';

            // No "web" group: the installer must work before .env and the app key exist.
            Route::prefix('install')->group(base_path('routes/install.php'));
        },
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Sends a fresh, uninstalled copy to /install; a no-op once installed.
        $middleware->prepend(RedirectToInstaller::class);

        // AuthenticateSession signs out other sessions after a password change.
        $middleware->web(append: [AuthenticateSession::class, EnsureUserIsActive::class]);

        $middleware->alias([
            'workspace.resolve' => ResolveWorkspace::class,
            'workspace.access' => EnsureWorkspaceAccess::class,
            'admin.migrations' => RedirectToPendingMigrations::class,
            'upwork.mcp' => EnsureUpworkMcpToken::class,
            'mcp.no-upwork-token' => RejectUpworkMcpToken::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Code deployed before its migration ran: a friendly 503, never a stack trace.
        $exceptions->render(function (Throwable $exception, Request $request) {
            return DatabaseUpdating::undefinedTable($exception) ? DatabaseUpdating::response($request) : null;
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create()
    // The hosting document root is public_html rather than Laravel's default public.
    ->usePublicPath(dirname(__DIR__).'/public_html');
