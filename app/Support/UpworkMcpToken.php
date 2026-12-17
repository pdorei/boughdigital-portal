<?php

namespace App\Support;

use Laravel\Sanctum\PersonalAccessToken;

/**
 * The Sanctum ability that marks a token for /mcp/upwork, and the checks
 * both sides of that boundary use.
 */
final class UpworkMcpToken
{
    public const ABILITY = 'upwork-mcp';

    public const NAME = 'Upwork MCP (Claude)';

    /**
     * A stored personal access token whose abilities are exactly this one.
     * Sanctum's tokenCan() would also accept "*", which is not enough here.
     */
    public static function isUpworkToken(mixed $token): bool
    {
        return $token instanceof PersonalAccessToken && array_values((array) $token->abilities) === [self::ABILITY];
    }

    public static function carriesAbility(mixed $token): bool
    {
        return $token instanceof PersonalAccessToken && in_array(self::ABILITY, (array) $token->abilities, true);
    }
}
