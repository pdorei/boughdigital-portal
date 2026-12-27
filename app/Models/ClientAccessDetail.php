<?php

namespace App\Models;

use App\Enums\AccessStatus;
use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Hidden(['login', 'secret'])]
class ClientAccessDetail extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    protected function casts(): array
    {
        return [
            'status' => AccessStatus::class,
            'login' => 'encrypted',
            'secret' => 'encrypted',
        ];
    }
}
