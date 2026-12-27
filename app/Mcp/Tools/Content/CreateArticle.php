<?php

namespace App\Mcp\Tools\Content;

use App\Enums\McpScope;
use App\Enums\SearchIntent;
use App\Http\Requests\Content\ArticleRequest;
use App\Http\Resources\ArticleResource;
use App\Mcp\Tools\WorkspaceTool;
use App\Models\Article;
use App\Services\Content\ArticleService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create_article')]
#[Description('Add a draft article to a client. It stays a draft until a person moves it on.')]
class CreateArticle extends WorkspaceTool
{
    /** What Claude may fill in. State, writer, dates and live addresses are for a person. */
    public const FIELDS = ['title', 'content_body', 'primary_keyword', 'secondary_keywords', 'search_intent', 'meta_title', 'meta_description', 'excerpt', 'tags', 'content_pillar_id'];

    /** @return array<string, array> */
    public static function rules(bool $creating): array
    {
        return array_filter(ArticleRequest::fieldRules($creating), fn (string $field) => in_array(explode('.', $field)[0], self::FIELDS, true), ARRAY_FILTER_USE_KEY);
    }

    public static function scope(): McpScope
    {
        return McpScope::ArticlesWrite;
    }

    public function handle(Request $request, ArticleService $articles): ResponseFactory
    {
        $data = Validator::make($request->all(), ['client_id' => ['required', 'integer'], 'calendar_entry_id' => ['nullable', 'integer'], ...self::rules(creating: true)])->validate();
        $client = $this->client((int) $data['client_id']);
        Gate::authorize('create', [Article::class, $client]);

        $article = $articles->create($client, $request->user(), Arr::except($data, 'client_id'), 'mcp');

        return Response::structured(['article' => [...(new ArticleResource($article))->resolve(), 'revision' => $article->revision]]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
            'title' => $schema->string()->required(),
            'calendar_entry_id' => $schema->integer()->description('The planned entry this is written for.'),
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
