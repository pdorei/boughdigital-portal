<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/** Who approved the exact text of one email to a lead. Added and read, never changed. */
class OutreachApproval extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['approved_at' => 'datetime', 'page' => 'array', 'live' => 'boolean'];
    }
}
