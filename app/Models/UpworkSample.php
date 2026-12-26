<?php

namespace App\Models;

use App\Enums\UpworkSampleFormat;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A work sample in the freelancer's Upwork profile (Upwork > Profile). It has
 * a link or a private file (file_disk/file_path, served only through the
 * authorized download route). Only client_safe samples are offered to Claude
 * or suggested for attaching to a proposal.
 */
#[Fillable(['title', 'format', 'tags', 'url', 'result', 'client_safe'])]
#[Hidden(['file_disk', 'file_path'])]
class UpworkSample extends Model
{
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function hasFile(): bool
    {
        return filled($this->file_disk) && filled($this->file_path);
    }

    /**
     * Tags in lower case, for matching against a category's sample_tags.
     *
     * @return list<string>
     */
    public function normalisedTags(): array
    {
        return array_values(array_unique(array_map(fn ($tag) => mb_strtolower(trim((string) $tag)), $this->tags ?? [])));
    }

    protected function casts(): array
    {
        return [
            'format' => UpworkSampleFormat::class,
            'tags' => 'array',
            'client_safe' => 'boolean',
            'file_size' => 'integer',
        ];
    }
}
