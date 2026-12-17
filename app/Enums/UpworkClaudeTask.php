<?php

namespace App\Enums;

/**
 * The two Claude cloud scheduled tasks (routines) that do the Upwork work.
 * Each has its own fire URL and token, stored on the "upwork" platform
 * integration.
 */
enum UpworkClaudeTask: string
{
    case Discovery = 'discovery';
    case Apply = 'apply';

    public function label(): string
    {
        return match ($this) {
            self::Discovery => 'Upwork discovery',
            self::Apply => 'Upwork apply',
        };
    }
}
