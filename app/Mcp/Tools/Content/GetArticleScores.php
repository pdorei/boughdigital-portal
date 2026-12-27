<?php

namespace App\Mcp\Tools\Content;

use App\Enums\McpScope;
use App\Http\Resources\ArticleScoreResource;
use App\Mcp\Tools\WorkspaceTool;
use App\Models\ArticleScore;
use App\Services\Content\ArticleService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('get_article_scores')]
#[Description('Read the score history of an article: AI and Team Leader scores by area, with feedback.')]
class GetArticleScores extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::ScoresRead;
    }

    public function handle(Request $request, ArticleService $articles): ResponseFactory
    {
        $data = $request->validate(['client_id' => ['required', 'integer'], 'article_id' => ['required', 'integer']]);
        $article = $articles->findForClient($this->client((int) $data['client_id']), (int) $data['article_id']);
        Gate::authorize('view', $article);
        abort_unless($request->user()->hasPermission('delivery.scores.view', $article->workspace_id), 403);

        return Response::structured(['scores' => $articles->scores($article)->map(fn (ArticleScore $score) => (new ArticleScoreResource($score))->resolve())->values()->all()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
            'article_id' => $schema->integer()->required(),
        ];
    }
}
