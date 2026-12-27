<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One link a website gave to a client. */
class LinkRecord extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function prospect(): BelongsTo
    {
        return $this->belongsTo(LinkProspect::class, 'link_prospect_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    protected function casts(): array
    {
        return ['obtained_on' => 'date'];
    }
}
