<?php

namespace App\Services\Upwork;

use RuntimeException;

/**
 * Which Upwork client runs: "graphql" (the real API) or "fake" (fixtures).
 *
 * Outside production an unset UPWORK_DRIVER means fixtures. In production it
 * must be set explicitly: resolving the client then fails loudly instead of
 * quietly reading fixtures while the team thinks real jobs are being found.
 */
class UpworkDriver
{
    public const GRAPHQL = 'graphql';

    public const FAKE = 'fake';

    /**
     * The configured value, without failing (for status pages).
     */
    public static function configured(): ?string
    {
        $driver = config('upwork.driver');

        return in_array($driver, [self::GRAPHQL, self::FAKE], true) ? $driver : null;
    }

    /**
     * Why the driver cannot be used, or null when it can.
     */
    public static function problem(): ?string
    {
        $raw = config('upwork.driver');

        if (filled($raw) && self::configured() === null) {
            return 'UPWORK_DRIVER must be "graphql" or "fake".';
        }

        if (blank($raw) && app()->isProduction()) {
            return 'UPWORK_DRIVER is not set. Set UPWORK_DRIVER=graphql in production (fixtures are never used silently).';
        }

        return null;
    }

    /**
     * @throws RuntimeException when the driver is missing in production or invalid
     */
    public static function current(): string
    {
        if ($problem = self::problem()) {
            throw new RuntimeException($problem);
        }

        return self::configured() ?? self::FAKE;
    }

    /**
     * Non-throwing check used by status code: true only when fixtures are
     * really in use (an unusable driver is not "fixtures").
     */
    public static function usesFixtures(): bool
    {
        return self::problem() === null && (self::configured() ?? self::FAKE) === self::FAKE;
    }
}
