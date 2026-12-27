<?php

namespace App\Services\Connectors;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Sleep;

/**
 * One request to an outside service, repeated when that is safe: the service said it is busy, or a
 * read got no answer. Anything that creates or sends is never repeated after silence, because it can
 * have arrived.
 */
final class OutsideCall
{
    private const TRIES = 3;

    /** Longer waits belong to the next run of the job, not to this one. */
    private const LONGEST_PAUSE = 10;

    /** @param Closure(): Response $call */
    public static function send(Closure $call, bool $reads = false): Response
    {
        for ($try = 1; ; $try++) {
            try {
                $response = $call();
            } catch (ConnectionException $exception) {
                if (! $reads || $try >= self::TRIES) {
                    throw $exception;
                }
                Sleep::for($try)->seconds();

                continue;
            }
            // 429 and 529 mean it was not done. Other server errors leave that open.
            $again = in_array($response->status(), [429, 529], true) || ($reads && $response->serverError());
            $pause = (int) ($response->header('Retry-After') ?: $try);
            if (! $again || $try >= self::TRIES || $pause > self::LONGEST_PAUSE) {
                return $response;
            }
            Sleep::for(max(1, $pause))->seconds();
        }
    }
}
