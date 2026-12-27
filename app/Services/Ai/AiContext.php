<?php

namespace App\Services\Ai;

/** Who and what an AI call was for, so its cost can be traced. */
final readonly class AiContext
{
    public function __construct(
        public ?int $workspaceId = null,
        public ?int $clientId = null,
        public ?int $userId = null,
        public ?int $promptVersionId = null,
        public ?string $job = null,
        public ?int $articleId = null,
    ) {}
}
