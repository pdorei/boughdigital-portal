<?php

namespace App\Services\Delivery;

use App\Enums\IntegrationProvider;
use App\Jobs\Connectors\ReadSearchFigures;
use App\Jobs\Reporting\CheckKeywordPositions;
use App\Models\Article;
use App\Models\TrackedKeyword;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** From the moment a piece is live its keywords are followed and its page is measured. */
class PublicationTracking
{
    public function start(Article $article, User $user): void
    {
        $keywords = array_unique(array_filter(array_map(fn ($word) => mb_substr(mb_strtolower(trim((string) $word)), 0, 200), [$article->primary_keyword, ...$article->secondary_keywords ?? []])));
        DB::transaction(function () use ($article, $user, $keywords): void {
            foreach ($keywords as $keyword) {
                $tracked = TrackedKeyword::query()->createOrFirst(['client_id' => $article->client_id, 'keyword' => $keyword], ['workspace_id' => $article->workspace_id, 'created_by' => $user->id]);
                // The page a keyword already ranks with is a measurement and stays.
                if (! $tracked->url) {
                    $tracked->update(['url' => mb_substr($article->published_url, 0, 500)]);
                }
            }
        });
        // These steps also run every day. Without a connection they do nothing.
        if ($article->client->integrations()->whereIn('provider', [IntegrationProvider::GoogleAnalytics, IntegrationProvider::GoogleSearchConsole])->exists()) {
            ReadSearchFigures::dispatch($article->workspace_id)->afterCommit();
        }
        if ($keywords) {
            CheckKeywordPositions::dispatch($article->workspace_id)->afterCommit();
        }
    }
}
