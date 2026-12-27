<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/** The state of the shared editor (Yjs, base64). Read and written only by CollaborationService. */
class ArticleCollaboration extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    protected $hidden = ['state'];
}
