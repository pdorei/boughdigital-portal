<?php

namespace App\Mcp\Tools\Content;

use App\Enums\McpScope;
use App\Http\Resources\ArticleResource;
use App\Mcp\Tools\WorkspaceTool;
use App\Models\Article;
use App\Services\Clients\ClientService;
use App\Services\Content\ArticleService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_articles')]
#[Description('List the articles of a client, without their text.')]
class ListArticles extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::ArticlesRead;
    }

    public function handle(Request $request, ClientService $clients, ArticleService $articles, TenantContext $tenant)
    {
        $data = $request->validate(['client_id' => ['required', 'integer'], 'search' => ['nullable', 'string', 'max:200'], 'status' => ['nullable', 'string', 'max:40'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'between:1,100']]);
        $client = $clients->findInWorkspace($tenant->workspace(), (int) $data['client_id']);
        Gate::authorize('viewAny', [Article::class, $client]);
        $page = $articles->list($client, $request->user(), $data);

        return Response::structured([
            'articles' => collect($page->items())->map(fn (Article $article) => array_diff_key((new ArticleResource($article))->resolve(), ['content_body' => 1]))->values()->all(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage()],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
            'search' => $schema->string(),
            'status' => $schema->string(),
            'page' => $schema->integer(),
            'per_page' => $schema->integer(),
        ];
    }
}
