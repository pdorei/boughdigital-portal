<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\RecordsOrigin;
use Illuminate\Database\Eloquent\Model;

class EmailSuppression extends Model
{
    use BelongsToWorkspace, RecordsOrigin;

    protected $guarded = ['id'];
}
