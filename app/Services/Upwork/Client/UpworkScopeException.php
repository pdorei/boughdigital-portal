<?php

namespace App\Services\Upwork\Client;

/**
 * The API key or token lacks a scope a requested field needs. The connection
 * itself is valid, so this never marks Upwork as disconnected: the fix is to
 * extend the key's scopes in Upwork's developer portal, then reconnect.
 */
class UpworkScopeException extends UpworkApiException
{
    /**
     * @param  list<string>  $fields  GraphQL paths or field names Upwork reported
     */
    public function __construct(string $message, public readonly array $fields = [])
    {
        parent::__construct($message);
    }
}
