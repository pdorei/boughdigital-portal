<?php

use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\EnsureWorkspaceAccess;
use App\Http\Middleware\RedirectToInstaller;
use App\Http\Middleware\RedirectToPendingMigrations;
use App\Http\Middleware\RequireTwoFactorSetup;
use App\Http\Middleware\ResolveWorkspace;
use App\Support\DatabaseUpdating;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        then: function (): void {
            require __DIR__.'/../routes/api.php';
            require __DIR__.'/../routes/ai.php';
            require __DIR__.'/../routes/collaboration.php';

            // No "web" group: the installer must work before .env and the app key exist.
            Route::prefix('install')->group(base_path('routes/install.php'));
        },
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['middleware' => ['web', 'auth', 'throttle:120,1,broadcasting:']])
    ->withMiddleware(function (Middleware $middleware): void {
        // Sends a fresh, uninstalled copy to /install; a no-op once installed.
        $middleware->prepend(RedirectToInstaller::class);

        // AuthenticateSession signs out other sessions after a password change.
        $middleware->web(append: [AuthenticateSession::class, EnsureUserIsActive::class, RequireTwoFactorSetup::class]);
        // One-click unsubscribe is posted by mail programs, and the webhook by Meta with its own signature. The signed-in session is never used there.
        $middleware->validateCsrfTokens(except: ['unsubscribe', 'webhooks/whatsapp']);

        $middleware->alias([
            'workspace.resolve' => ResolveWorkspace::class,
            'workspace.access' => EnsureWorkspaceAccess::class,
            'admin.migrations' => RedirectToPendingMigrations::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Code deployed before its migration ran: a friendly 503, never a stack trace.
        $exceptions->render(function (Throwable $exception, Request $request) {
            return DatabaseUpdating::undefinedTable($exception) ? DatabaseUpdating::response($request) : null;
        });
        // Text or an impossible number where an address holds an ID: nothing exists there. The error is still logged.
        $exceptions->render(function (QueryException $exception, Request $request) {
            $values = array_map(strval(...), array_filter($request->route()?->originalParameters() ?? [], is_scalar(...)));
            if (in_array($exception->getCode(), ['22P02', '22003'], true) && array_intersect($values, array_map(strval(...), array_filter($exception->getBindings(), is_scalar(...))))) {
                return app(ExceptionHandler::class)->render($request, new NotFoundHttpException);
            }
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create()
    // The hosting document root is public_html rather than Laravel's default public.
    ->usePublicPath(dirname(__DIR__).'/public_html');
