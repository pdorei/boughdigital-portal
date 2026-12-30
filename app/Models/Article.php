<?php

namespace App\Models;

use App\Enums\ArticleScoreType;
use App\Enums\ArticleStage;
use App\Enums\ArticleStatus;
use App\Enums\SearchIntent;
use App\Support\Content\AsContentType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['workspace_id', 'client_id', 'content_pillar_id', 'assigned_writer_id', 'title', 'slug', 'primary_keyword', 'secondary_keywords', 'search_intent', 'status', 'word_count', 'content_body', 'excerpt', 'meta_title', 'meta_description', 'canonical_url', 'published_url', 'published_at', 'tags', 'metadata', 'stage', 'content_type', 'word_target', 'due_date', 'brief', 'writer_rate', 'writer_rate_type', 'submitted_at', 'client_approved_at', 'client_approved_by', 'delivered_at', 'created_by', 'brief_doc_url', 'draft_doc_url', 'expected_volume', 'delivery_method', 'tracking_started_at', 'type_rules', 'review_checks'])]
class Article extends Model
{
    protected static function booted(): void
    {
        // The revision lets two editors notice each other, whichever screen or tool saved the text.
        static::saving(function (Article $article): void {
            if ($article->isDirty(['content_body', 'title'])) {
                $article->revision = (int) $article->revision + 1;
            }
        });
    }

    /** Pieces in delivery that the client's Team Leader has shown. Every read for a client goes through this. */
    #[Scope]
    protected function shownToClient(Builder $query): void
    {
        $query->whereNotNull('stage')->where('visible_to_client', true);
    }

    /** In delivery, but the client does not know about it yet. */
    #[Scope]
    protected function awaitingRelease(Builder $query): void
    {
        $query->whereNotNull('stage')->where('visible_to_client', false);
    }

    public function transitions(): HasMany
    {
        return $this->hasMany(ArticleTransition::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(ArticleVersion::class);
    }

    public function generations(): HasMany
    {
        return $this->hasMany(ContentGeneration::class);
    }

    public function briefVersions(): HasMany
    {
        return $this->hasMany(BriefVersion::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(ArticleComment::class);
    }

    /** Words the writer is paid for: what was written, capped at the brief's target. */
    public function billableWords(): int
    {
        return $this->word_target ? min((int) $this->word_count, $this->word_target) : (int) $this->word_count;
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function pillar(): BelongsTo
    {
        return $this->belongsTo(ContentPillar::class, 'content_pillar_id');
    }

    public function writer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_writer_id');
    }

    public function calendarEntry(): HasOne
    {
        return $this->hasOne(ContentCalendarEntry::class);
    }

    public function scores(): HasMany
    {
        return $this->hasMany(ArticleScore::class);
    }

    public function latestAiScore(): HasOne
    {
        return $this->latestScoreOf(ArticleScoreType::Ai);
    }

    public function latestHumanScore(): HasOne
    {
        return $this->latestScoreOf(ArticleScoreType::Human);
    }

    private function latestScoreOf(ArticleScoreType $type): HasOne
    {
        return $this->hasOne(ArticleScore::class)->ofMany(['created_at' => 'max', 'id' => 'max'], fn ($query) => $query->where('score_type', $type));
    }

    protected function casts(): array
    {
        return [
            'visible_to_client' => 'boolean',
            'status' => ArticleStatus::class,
            'search_intent' => SearchIntent::class,
            'secondary_keywords' => 'array',
            'tags' => 'array',
            'metadata' => 'array',
            'type_rules' => 'array',
            'review_checks' => 'array',
            'word_count' => 'integer',
            'published_at' => 'datetime',
            'stage' => ArticleStage::class,
            'content_type' => AsContentType::class,
            'brief' => 'array',
            'due_date' => 'date',
            'writer_rate' => 'decimal:4',
            'submitted_at' => 'datetime',
            'client_approved_at' => 'datetime',
            'delivered_at' => 'datetime',
            'tracking_started_at' => 'datetime',
        ];
    }
}
