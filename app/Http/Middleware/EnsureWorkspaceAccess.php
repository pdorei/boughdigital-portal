<?php

namespace App\Http\Middleware;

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
        if ($user->hasDirectoryAccess($workspace)) {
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

        $mcp = $request->route()->uri() === 'mcp/{workspace}';
        if ($mcp) {
            $token = $user->currentAccessToken();
            abort_unless($request->bearerToken() && $token instanceof PersonalAccessToken
                && $user->tokenCan('mcp') && ($token->workspace_id === $workspace->id || ($user->isSuperAdmin() && $token->workspace_id === null)), 403);
        }
        $response = $next($request);
        if (! $user->isSuperAdmin() && $request->isMethod('GET') && ! $mcp && ! $request->is('*/api/*') && $response->isSuccessful() && $user->last_workspace_id !== $workspace->id) {
            $user->forceFill(['last_workspace_id' => $workspace->id])->saveQuietly();
        }

        return $response;
    }
}
