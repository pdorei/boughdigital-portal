<?php

namespace App\Mcp\Tools\Content;

use App\Enums\McpScope;
use App\Http\Resources\ArticleResource;
use App\Mcp\Tools\WorkspaceTool;
use App\Services\Clients\ClientService;
use App\Services\Content\ArticleService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('get_article')]
#[Description('Get one article of a client with its text and scores.')]
class GetArticle extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::ArticlesRead;
    }

    public function handle(Request $request, ClientService $clients, ArticleService $articles, TenantContext $tenant)
    {
        $data = $request->validate(['client_id' => ['required', 'integer'], 'article_id' => ['required', 'integer']]);
        $article = $articles->findForClient($clients->findInWorkspace($tenant->workspace(), (int) $data['client_id']), (int) $data['article_id']);
        Gate::authorize('view', $article);

        return Response::structured(['article' => [...(new ArticleResource($article))->resolve(), 'revision' => $article->revision]]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
            'article_id' => $schema->integer()->required(),
        ];
    }
}
