<?php

namespace App\Http\Middleware;

use App\Support\UpworkMcpToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /mcp/upwork: an active Super Admin's Sanctum token whose abilities are
 * exactly ["upwork-mcp"]. A session login, a token without that ability, or a
 * wildcard ("*") token is refused with 403. Runs after auth:sanctum.
 */
class EnsureUpworkMcpToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->isSuperAdmin() || ! $user->is_active || ! UpworkMcpToken::isUpworkToken($user->currentAccessToken())) {
            return response()->json(['message' => 'This endpoint needs an Upwork MCP token created by a Super Admin.'], 403);
        }

        return $next($request);
    }
}
