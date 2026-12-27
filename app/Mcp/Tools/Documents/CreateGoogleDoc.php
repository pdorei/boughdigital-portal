<?php

namespace App\Mcp\Tools\Documents;

use App\Enums\McpScope;
use App\Mcp\Tools\WorkspaceTool;
use App\Services\Connectors\GoogleDocsService;
use App\Services\Content\ArticleService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create_google_doc')]
#[Description('Make a Google Doc from the brief or the text of an article, in the folder of the client.')]
class CreateGoogleDoc extends WorkspaceTool
{
    public static function scope(): McpScope
    {
        return McpScope::DocumentsCreate;
    }

    public function handle(Request $request, GoogleDocsService $docs, ArticleService $articles): ResponseFactory
    {
        $data = $request->validate(['client_id' => ['required', 'integer'], 'article_id' => ['required', 'integer'], 'kind' => ['required', 'in:brief,draft']]);
        $article = $articles->findForClient($this->client((int) $data['client_id']), (int) $data['article_id']);
        Gate::authorize('view', $article);

        return Response::structured(['url' => $docs->create($article, $request->user(), $data['kind'])]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
            'article_id' => $schema->integer()->required(),
            'kind' => $schema->string()->enum(['brief', 'draft'])->required(),
        ];
    }
}
