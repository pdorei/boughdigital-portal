<?php

use App\Http\Middleware\RequireTwoFactorSetup;
use App\Mcp\Servers\WorkspaceServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::web('/mcp/{workspace}', WorkspaceServer::class)
    ->middleware(['auth:sanctum', RequireTwoFactorSetup::class, 'workspace.resolve', 'workspace.access']);
