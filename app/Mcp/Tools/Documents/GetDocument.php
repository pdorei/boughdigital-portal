<?php

namespace App\Mcp\Tools\Documents;

use App\Enums\McpScope;
use App\Mcp\Tools\Concerns\SerializesModels;
use App\Mcp\Tools\WorkspaceTool;
use App\Services\Documents\DocumentService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('get_document')]
#[Description('Get the details and link of one document. A file itself is downloaded in the portal.')]
class GetDocument extends WorkspaceTool
{
    use SerializesModels;

    public static function scope(): McpScope
    {
        return McpScope::DocumentsRead;
    }

    public function handle(Request $request, DocumentService $documents, TenantContext $tenant): ResponseFactory
    {
        $data = $request->validate(['document_id' => ['required', 'integer']]);
        $document = $documents->findInWorkspace($tenant->workspace(), (int) $data['document_id']);
        Gate::authorize('view', $document);

        return Response::structured(['document' => $this->documentPayload($document->load(['workspace:id,slug', 'client:id,name,slug', 'creator:id,name']))]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'document_id' => $schema->integer()->required(),
        ];
    }
}
