<?php

namespace App\Models;

use App\Enums\ArticleStage;
use App\Enums\InboxCategory;
use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What a person decided about a client's message. Rows are added, never changed. */
class MessageDecision extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    protected function casts(): array
    {
        return ['category' => InboxCategory::class, 'from_stage' => ArticleStage::class, 'to_stage' => ArticleStage::class, 'decided_at' => 'datetime'];
    }
}
