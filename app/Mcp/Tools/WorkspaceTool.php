<?php

namespace App\Mcp\Tools;

use App\Enums\McpScope;
use App\Models\Client;
use App\Services\Clients\ClientService;
use App\Support\Tenancy\TenantContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Sanctum\PersonalAccessToken;

/** A tool the token must have been issued for. What the person may do is checked by the tool itself. */
abstract class WorkspaceTool extends Tool
{
    abstract public static function scope(): McpScope;

    /** A client of this workspace. What the person may do with it is for the tool to check. */
    protected function client(int $id): Client
    {
        return app(ClientService::class)->findInWorkspace(app(TenantContext::class)->workspace(), $id);
    }

    /** Asked for the list of tools and again before each call. */
    public function shouldRegister(): bool
    {
        $token = auth()->user()?->currentAccessToken();

        return $token instanceof PersonalAccessToken && in_array(static::scope(), McpScope::on($token->abilities ?? []), true);
    }
}
