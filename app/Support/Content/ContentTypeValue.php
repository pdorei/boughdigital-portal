<?php

namespace App\Support\Content;

use App\Services\Content\ContentTypeService;
use JsonSerializable;

/** The type of a piece: a stored key and the name its workspace uses for it. */
final readonly class ContentTypeValue implements JsonSerializable
{
    public function __construct(public string $value, private ?int $workspaceId) {}

    public function label(): string
    {
        return app(ContentTypeService::class)->label($this->workspaceId, $this->value);
    }

    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
