<?php

namespace App\Mcp\Tools\Content;

use App\Enums\ArticleStatus;
use App\Enums\McpScope;
use App\Enums\SearchIntent;
use App\Http\Resources\ArticleResource;
use App\Mcp\Tools\WorkspaceTool;
use App\Services\Content\ArticleService;
use App\Services\Delivery\DeliveryWorkflowService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('save_article_draft')]
#[Description('Save the title and text of a draft you may edit now. For a piece in delivery, send the revision from get_article, so nobody loses work.')]
class SaveArticleDraft extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::ArticlesWrite;
    }

    public function handle(Request $request, ArticleService $articles, DeliveryWorkflowService $delivery): ResponseFactory
    {
        $data = Validator::make($request->all(), ['client_id' => ['required', 'integer'], 'article_id' => ['required', 'integer'], 'revision' => ['required', 'integer'], ...CreateArticle::rules(creating: false)])->validate();
        $article = $articles->findForClient($this->client((int) $data['client_id']), (int) $data['article_id']);
        Gate::authorize('update', $article);
        $fields = Arr::except($data, ['client_id', 'article_id', 'revision']);
        if ($article->stage) {
            if (array_diff(array_keys($fields), ['title', 'content_body'])) {
                throw ValidationException::withMessages(['revision' => 'This piece is in delivery. Send only the title and the text.']);
            }
            $delivery->saveDraft($request->user(), $article, $fields['title'] ?? $article->title, $fields['content_body'] ?? (string) $article->content_body, (int) $data['revision']);
        } else {
            if ($article->status !== ArticleStatus::Draft) {
                throw ValidationException::withMessages(['article_id' => 'Only a draft can be changed here.']);
            }
            $articles->update($article, $request->user(), $fields, 'mcp', (int) $data['revision']);
        }
        $saved = $articles->findForClient($article->client, $article->id);

        return Response::structured(['article' => [...(new ArticleResource($saved))->resolve(), 'revision' => $saved->revision]]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
            'article_id' => $schema->integer()->required(),
            'revision' => $schema->integer()->description('The revision from get_article. Refused when someone changed the text since.')->required(),
            'title' => $schema->string(),
            'content_body' => $schema->string()->description('Plain text with the simple marks of the editor.'),
            'primary_keyword' => $schema->string(),
            'secondary_keywords' => $schema->array()->items($schema->string()),
            'search_intent' => $schema->string()->enum(SearchIntent::class),
            'meta_title' => $schema->string(),
            'meta_description' => $schema->string(),
            'excerpt' => $schema->string(),
            'tags' => $schema->array()->items($schema->string()),
            'content_pillar_id' => $schema->integer(),
        ];
    }
}
