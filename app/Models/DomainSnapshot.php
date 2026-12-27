<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/** The search figures of one domain in one month: the client's own, or a competitor's. For staff only. */
class DomainSnapshot extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['month' => 'date', 'is_client' => 'boolean', 'branded_share' => 'float'];
    }
}
