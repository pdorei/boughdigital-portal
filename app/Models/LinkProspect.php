<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A website that may link to clients of the workspace. */
class LinkProspect extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function links(): HasMany
    {
        return $this->hasMany(LinkRecord::class);
    }
}
