<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/** A text for emails to leads, with variables such as {{first_name|there}}. */
class EmailTemplate extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];
}
