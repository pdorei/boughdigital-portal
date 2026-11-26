<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * A query against a table that does not exist yet (PostgreSQL SQLSTATE 42P01)
 * means code was deployed before its migration ran. Visitors get a friendly
 * 503 instead of an error page or stack trace; the exception is still
 * reported so the team sees it.
 */
class DatabaseUpdating
{
    public const SQLSTATE_UNDEFINED_TABLE = '42P01';

    public const MESSAGE = 'The portal is being updated, please try again in a few minutes.';

    private const RETRY_AFTER_SECONDS = 120;

    /**
     * The undefined-table error, also when it is wrapped (e.g. in a view exception).
     */
    public static function undefinedTable(Throwable $exception): ?QueryException
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof QueryException
                && (($current->errorInfo[0] ?? null) === self::SQLSTATE_UNDEFINED_TABLE || (string) $current->getCode() === self::SQLSTATE_UNDEFINED_TABLE)) {
                return $current;
            }
        }

        return null;
    }

    public static function response(Request $request): Response|JsonResponse
    {
        $headers = ['Retry-After' => (string) self::RETRY_AFTER_SECONDS];

        if ($request->expectsJson()) {
            return response()->json(['message' => self::MESSAGE], 503, $headers);
        }

        return response()->view('errors.updating', ['message' => self::MESSAGE], 503, $headers);
    }
}
