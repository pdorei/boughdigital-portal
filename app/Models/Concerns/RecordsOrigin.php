<?php

namespace App\Models\Concerns;

use App\Models\Client;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/** Fills who added a row and which workspace it belongs to, whichever screen, tool or job created it. */
trait RecordsOrigin
{
    protected static function bootRecordsOrigin(): void
    {
        static::creating(function (Model $model): void {
            $model->created_by ??= Auth::id();
            if ($model->client_id && ! $model->workspace_id) {
                $model->workspace_id = Client::query()->whereKey($model->client_id)->value('workspace_id');
            }
        });
    }
}
