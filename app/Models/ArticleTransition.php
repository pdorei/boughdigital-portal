<?php

namespace App\Models;

use App\Enums\ArticleStage;
use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ArticleTransition extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'from_stage' => ArticleStage::class,
            'to_stage' => ArticleStage::class,
        ];
    }
}
