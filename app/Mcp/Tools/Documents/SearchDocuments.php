<?php

namespace App\Mcp\Tools\Documents;

use App\Enums\DocumentFolder;
use App\Enums\McpScope;
use App\Mcp\Tools\Concerns\SerializesModels;
use App\Mcp\Tools\WorkspaceTool;
use App\Models\ClientDocument;
use App\Services\Documents\DocumentService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('search_documents')]
#[Description('Search documents of all clients you may open, by title, file name or type.')]
class SearchDocuments extends WorkspaceTool
{
    use SerializesModels;

    public static function scope(): McpScope
    {
        return McpScope::DocumentsRead;
    }

    public function handle(Request $request, DocumentService $documents, TenantContext $tenant): ResponseFactory
    {
        $data = $request->validate(['search' => ['required', 'string', 'max:200'], 'client_id' => ['nullable', 'integer'], 'folder' => ['nullable', 'string', 'max:40'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'between:1,100']]);
        Gate::authorize('viewAny', [ClientDocument::class, $tenant->workspace()]);
        $page = $documents->list($tenant->workspace(), $request->user(), $data);

        return Response::structured([
            'documents' => collect($page->items())->map(fn (ClientDocument $document) => $this->documentPayload($document))->values()->all(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage()],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->required(),
            'client_id' => $schema->integer()->description('Only this client.'),
            'folder' => $schema->string()->enum(DocumentFolder::class),
            'page' => $schema->integer(),
            'per_page' => $schema->integer(),
        ];
    }
}
