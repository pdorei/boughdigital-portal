<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/** Which columns of a kind of file hold which field, remembered for the next import. */
class LeadImportProfile extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['columns' => 'array'];
    }
}
