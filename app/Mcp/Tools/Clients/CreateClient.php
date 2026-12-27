<?php

namespace App\Mcp\Tools\Clients;

use App\Enums\ClientStatus;
use App\Enums\McpScope;
use App\Http\Requests\Clients\ClientRequest;
use App\Mcp\Tools\Concerns\SerializesModels;
use App\Mcp\Tools\WorkspaceTool;
use App\Models\Client;
use App\Services\Clients\ClientService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create_client')]
#[Description('Create a client in the active workspace.')]
class CreateClient extends WorkspaceTool
{
    use SerializesModels;

    public static function scope(): McpScope
    {
        return McpScope::ClientsWrite;
    }

    public function handle(Request $request, ClientService $clients, TenantContext $tenant)
    {
        $workspace = $tenant->workspace();
        $user = $request->user();
        abort_unless($user, 401);
        Gate::authorize('create', [Client::class, $workspace]);

        $data = Validator::make($request->all(), ClientRequest::fieldRules(creating: true))->validate();

        return Response::structured(['client' => $this->clientPayload($clients->create($workspace, $user, $data, 'mcp'))]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required(),
            'website_url' => $schema->string(),
            'status' => $schema->string()->enum(ClientStatus::class),
            'country' => $schema->string(),
            'industry' => $schema->string(),
            'start_date' => $schema->string()->description('As 2027-01-31.'),
            'team_leader_id' => $schema->integer(),
            'lead_writer_id' => $schema->integer(),
            'monthly_word_allowance' => $schema->integer()->description('Words a month in the retainer.'),
            'show_writer_names' => $schema->boolean(),
        ];
    }
}
