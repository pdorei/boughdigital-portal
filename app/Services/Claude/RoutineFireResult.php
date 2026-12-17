<?php

namespace App\Services\Claude;

final readonly class RoutineFireResult
{
    public function __construct(
        public ?string $sessionId,
        public ?string $sessionUrl,
    ) {}
}
