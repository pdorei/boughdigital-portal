<?php

namespace App\Services\Semrush;

use App\Services\Connectors\ConnectorException;

/** Carries a message that is safe to show: never the key or the address called. */
class SemrushException extends ConnectorException
{
    public const MISSING = 'missing';

    public const KEY = 'key';

    public const PLAN = 'plan';

    public const UNITS = 'units';

    /** The terms on keeping data are not met yet, so nothing is read. */
    public const RETENTION = 'retention';

    /** The limit set in the portal, not the one of the account. */
    public const OWN_LIMIT = 'own_limit';

    public const BUSY = 'busy';

    public const INVALID = 'invalid';

    public const TEMPORARY = 'temporary';

    public const REFUSED = 'refused';

    public function __construct(string $message, public readonly string $reason = self::REFUSED)
    {
        parent::__construct($message);
    }

    /** Whether the next request would fail for the same reason, so there is no point in going on. */
    public function stopsEverything(): bool
    {
        return ! in_array($this->reason, [self::REFUSED, self::INVALID], true);
    }
}
