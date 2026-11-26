<?php

namespace App\Services\Database;

use RuntimeException;

/**
 * A database maintenance request that was refused before anything ran:
 * wrong environment, another operation in progress, a protected migration,
 * a rollback that would lose data, or migration files that aren't ready.
 */
class DatabaseOperationRefused extends RuntimeException
{
    public const ENVIRONMENT = 'environment';

    public const LOCKED = 'locked';

    public const PROTECTED_MIGRATION = 'protected_migration';

    public const DATA_LOSS = 'data_loss';

    public const UNCERTAIN = 'uncertain';

    public const CONFIRMATION = 'confirmation';

    public const PENDING_CHANGED = 'pending_changed';

    public const FILES_NOT_READY = 'files_not_ready';

    public const NOT_ALLOWED = 'not_allowed';

    /**
     * @param  list<string>  $details
     */
    public function __construct(
        string $message,
        public readonly string $reason,
        public readonly int $status = 422,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function environment(string $operation): self
    {
        return new self(
            "{$operation} is disabled in this environment. It is only available in local and testing.",
            self::ENVIRONMENT,
            403,
        );
    }

    public static function locked(): self
    {
        return new self('Another database operation is running. Wait for it to finish, then try again.', self::LOCKED, 409);
    }
}
