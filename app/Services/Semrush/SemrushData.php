<?php

namespace App\Services\Semrush;

use App\Models\KeywordPosition;
use App\Models\TrackedKeyword;
use App\Services\Retention\ProviderRetention;
use Illuminate\Database\Eloquent\Collection;

/** Which figures of a keyword came from Semrush, so that they can be removed in time and kept away from Claude. */
class SemrushData
{
    /** semrush_file: somebody imported a file and said it is an export of Semrush. */
    public const SOURCES = ['semrush', PositionTrackingService::SOURCE, self::FILE];

    public const FILE = 'semrush_file';

    /** Fields of a keyword that Semrush can fill. A competitor position is noted as "at:" and the domain. */
    private const FIELDS = ['volume', 'difficulty', 'cpc', 'intent', 'url', 'traffic_share', 'gap_type'];

    /**
     * Notes that Semrush gave these fields today. "keyword" stands for the keyword itself.
     *
     * @param  list<string>  $fields
     */
    public static function received(TrackedKeyword $keyword, array $fields): TrackedKeyword
    {
        return self::note($keyword, [...$keyword->semrush_fields ?? [], ...array_fill_keys($fields, now()->toISOString())]);
    }

    /** Notes that a person gave these fields, so they stay. */
    public static function own(TrackedKeyword $keyword, array $fields): TrackedKeyword
    {
        return self::note($keyword->fill(['from_semrush' => false]), array_diff_key($keyword->semrush_fields ?? [], array_flip([...$fields, 'keyword'])));
    }

    /** Empties what was received before the given moment. */
    public static function expire(TrackedKeyword $keyword, \DateTimeInterface $before): TrackedKeyword
    {
        $old = array_filter($keyword->semrush_fields ?? [], fn (string $at) => new \DateTimeImmutable($at) < $before);

        return self::note(self::without($keyword, array_keys($old)), array_diff_key($keyword->semrush_fields ?? [], $old));
    }

    /**
     * What Claude may see of these keywords: nothing Semrush gave, unless its consent is on record. A keyword nobody
     * typed, imported or chose to follow is left out.
     *
     * @param  Collection<int, TrackedKeyword>  $keywords
     * @return Collection<int, TrackedKeyword>
     */
    public static function forAi(Collection $keywords): Collection
    {
        if (ProviderRetention::aiMayReadSemrush()) {
            return $keywords;
        }

        return $keywords->reject(fn (TrackedKeyword $keyword) => $keyword->from_semrush && ! $keyword->is_tracked)->map(function (TrackedKeyword $keyword) {
            $copy = self::without(clone $keyword, array_keys($keyword->semrush_fields ?? []));

            return $keyword->relationLoaded('positions') ? $copy->setRelation('positions', $keyword->positions->reject(fn (KeywordPosition $position) => in_array($position->source, self::SOURCES, true))->values()) : $copy;
        })->values();
    }

    private static function without(TrackedKeyword $keyword, array $fields): TrackedKeyword
    {
        $domains = array_map(fn (string $field) => substr($field, 3), array_filter($fields, fn (string $field) => str_starts_with($field, 'at:')));
        $keyword->forceFill(array_fill_keys(array_intersect(self::FIELDS, $fields), null));

        return $domains ? $keyword->forceFill(['competitor_positions' => array_diff_key($keyword->competitor_positions ?? [], array_flip($domains)) ?: null]) : $keyword;
    }

    private static function note(TrackedKeyword $keyword, array $fields): TrackedKeyword
    {
        return $keyword->forceFill(['semrush_fields' => $fields ?: null, 'semrush_at' => $fields ? min($fields) : null]);
    }
}
