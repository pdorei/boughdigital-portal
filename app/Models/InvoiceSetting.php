<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/** What a workspace prints on its invoices. */
class InvoiceSetting extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];
}
