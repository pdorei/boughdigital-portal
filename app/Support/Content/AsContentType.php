<?php

namespace App\Support\Content;

use BackedEnum;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/** @implements CastsAttributes<ContentTypeValue, mixed> */
class AsContentType implements CastsAttributes
{
    public bool $withoutObjectCaching = true;

    public function get(Model $model, string $key, mixed $value, array $attributes): ?ContentTypeValue
    {
        return $value === null ? null : new ContentTypeValue($value, $attributes['workspace_id'] ?? null);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value instanceof ContentTypeValue || $value instanceof BackedEnum ? $value->value : $value;
    }
}
