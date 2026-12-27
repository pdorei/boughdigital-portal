<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\Client;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureWorkspaceAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $workspace = app(TenantContext::class)->workspace();

        abort_unless($user?->belongsToWorkspace($workspace), 403);
        $role = $user->roleInWorkspace($workspace);
        $personal = $request->routeIs('workspace.api.notifications.*');
        if ($role === UserRole::Client && ($personal || $request->routeIs('workspace.portal.*', 'workspace.api.portal.*'))) {
            // Client portal. Each page and request also needs its own portal permission and the client's grant.
            $request->attributes->set('client_portal', true);
        } elseif ($role === UserRole::Sales && ($personal || $request->routeIs('workspace.dashboard', 'workspace.features.*', 'workspace.api.features.*', 'workspace.profile*', 'workspace.password.update'))) {
            // Sales works on leads only: no client, document, team or settings route is listed here.
            if ($request->routeIs('workspace.dashboard') && ! $user->hasPermission('sales.leads.view', $workspace)) {
                $request->attributes->set('workspace_landing', true);
            }
        } elseif ($user->hasDirectoryAccess($workspace)) {
            abort_unless($request->isMethod('GET') && $request->routeIs(
                'workspace.dashboard', 'workspace.clients', 'workspace.clients.show',
                'workspace.api.clients.index', 'workspace.api.clients.show'
            ), 403);
            $request->attributes->set('client_directory', true);
        } elseif (! $user->hasInternalAccess($workspace)) {
            // A valid membership without enabled features opens a landing page with no business data.
            abort_unless($request->isMethod('GET') && $request->routeIs('workspace.dashboard'), 403);
            $request->attributes->set('workspace_landing', true);
        }

        // A client of another workspace does not exist here, whatever the rest of the request says.
        $client = $request->route('client');
        abort_if(is_numeric($client) && ! Client::query()->whereKey((int) $client)->where('workspace_id', $workspace->id)->exists(), 404);

        $mcp = $request->route()->uri() === 'mcp/{workspace}';
        if ($mcp) {
            $token = $user->currentAccessToken();
            abort_unless($request->bearerToken() && $token instanceof PersonalAccessToken
                && $user->tokenCan('mcp') && ($token->workspace_id === $workspace->id || ($user->isSuperAdmin() && $token->workspace_id === null)), 403);
        }
        $response = $request->isMethod('GET') && ! $mcp ? $user->rememberingAccess(fn () => $next($request)) : $next($request);
        if (! $user->isSuperAdmin() && $request->isMethod('GET') && ! $mcp && ! $request->is('*/api/*') && $response->isSuccessful() && $user->last_workspace_id !== $workspace->id) {
            $user->forceFill(['last_workspace_id' => $workspace->id])->saveQuietly();
        }

        return $response;
    }
}
