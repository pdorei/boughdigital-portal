<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\RecordsOrigin;
use Illuminate\Database\Eloquent\Model;

class WorkspaceContentType extends Model
{
    use BelongsToWorkspace, RecordsOrigin;

    protected $table = 'content_types';

    protected $guarded = ['id'];

    protected $casts = ['is_active' => 'boolean', 'rules' => 'array'];
}
