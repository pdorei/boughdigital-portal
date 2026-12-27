<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/** An invoice or a bill as it stands in Xero. Read only; Xero stays the source. */
class XeroRecord extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['date' => 'date', 'subtotal' => 'decimal:2', 'amount_aud' => 'decimal:2', 'in_portal' => 'boolean'];
    }
}
