<?php

namespace App\Services\Claude;

use RuntimeException;

/**
 * A routine fire that did not return a session.
 *
 * NOT_STARTED means the API refused the request (4xx: bad token, paused or
 * missing routine, rate limit), so no session exists. MAYBE_STARTED means the
 * answer was lost (timeout, network error, 5xx): a session may have been
 * created, so the caller must not fire again on its own.
 */
class RoutineFireException extends RuntimeException
{
    public const NOT_CONFIGURED = 'not_configured';

    public const NOT_STARTED = 'not_started';

    public const RATE_LIMITED = 'rate_limited';

    public const MAYBE_STARTED = 'maybe_started';

    public function __construct(public readonly string $kind, string $message)
    {
        parent::__construct($message);
    }

    public function sessionMayExist(): bool
    {
        return $this->kind === self::MAYBE_STARTED;
    }
}
