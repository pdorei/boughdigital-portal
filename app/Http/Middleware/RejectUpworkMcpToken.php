<?php

namespace App\Http\Middleware;

use App\Support\UpworkMcpToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An Upwork MCP token works on /mcp/upwork only. Any other token-authenticated
 * endpoint (such as /mcp/{workspace}) refuses it with 403.
 */
class RejectUpworkMcpToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();

        if (UpworkMcpToken::carriesAbility($token)) {
            return response()->json(['message' => 'An Upwork MCP token can only be used on /mcp/upwork.'], 403);
        }

        return $next($request);
    }
}
