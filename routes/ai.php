<?php

use App\Mcp\Servers\UpworkServer;
use App\Mcp\Servers\WorkspaceServer;
use Laravel\Mcp\Facades\Mcp;

/*
| /mcp/upwork is registered first, and {workspace} below can never be
| "upwork" (it is also a reserved workspace slug). Upwork MCP tokens work
| only here; the workspace endpoint refuses them.
*/
Mcp::web('/mcp/upwork', UpworkServer::class)
    ->middleware(['auth:sanctum', 'upwork.mcp', 'throttle:120,1']);

Mcp::web('/mcp/{workspace}', WorkspaceServer::class)
    ->where('workspace', '(?!upwork$)[a-z0-9]+(?:-[a-z0-9]+)*')
    ->middleware(['auth:sanctum', 'mcp.no-upwork-token', 'workspace.resolve', 'workspace.access']);
