<?php

namespace App\Mcp\Tools\Documents;

use App\Enums\McpScope;
use App\Mcp\Tools\Concerns\SerializesModels;
use App\Mcp\Tools\WorkspaceTool;
use App\Models\ClientDocument;
use App\Services\Clients\ClientService;
use App\Services\Documents\DocumentService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_client_documents')]
#[Description('List documents for a client visible in the active workspace.')]
class ListClientDocuments extends WorkspaceTool
{
    use SerializesModels;

    public static function scope(): McpScope
    {
        return McpScope::DocumentsRead;
    }

    public function handle(Request $request, ClientService $clients, DocumentService $documents, TenantContext $tenant)
    {
        $data = $request->validate(['client_id' => ['required', 'integer']]);
        $client = $clients->findInWorkspace($tenant->workspace(), (int) $data['client_id']);
        Gate::authorize('view', $client);
        Gate::authorize('viewAny', [ClientDocument::class, $tenant->workspace()]);

        return Response::structured([
            'documents' => $documents->listForClient($client, auth()->user())->map(fn ($document) => $this->documentPayload($document))->values()->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
        ];
    }
}
