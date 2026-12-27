<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One uploaded crawl of the website of a client or of a competitor. */
#[Hidden(['storage_disk', 'storage_path'])]
class SiteCrawl extends Model
{
    use BelongsToWorkspace;

    protected $guarded = ['id'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function competitor(): BelongsTo
    {
        return $this->belongsTo(ClientCompetitor::class, 'client_competitor_id');
    }

    public function crawlPages(): HasMany
    {
        return $this->hasMany(CrawlPage::class);
    }

    protected function casts(): array
    {
        return ['crawled_on' => 'date', 'totals' => 'array', 'issues' => 'array', 'tasks' => 'array', 'finished_at' => 'datetime'];
    }
}
