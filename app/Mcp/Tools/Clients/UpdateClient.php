<?php

namespace App\Mcp\Tools\Clients;

use App\Enums\ClientStatus;
use App\Enums\McpScope;
use App\Http\Requests\Clients\ClientRequest;
use App\Mcp\Tools\Concerns\SerializesModels;
use App\Mcp\Tools\WorkspaceTool;
use App\Services\Clients\ClientService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('update_client')]
#[Description('Update a client in the active workspace.')]
class UpdateClient extends WorkspaceTool
{
    use SerializesModels;

    public static function scope(): McpScope
    {
        return McpScope::ClientsWrite;
    }

    public function handle(Request $request, ClientService $clients, TenantContext $tenant)
    {
        $data = Validator::make($request->all(), [
            'client_id' => ['required', 'integer'],
            ...ClientRequest::fieldRules(creating: false),
        ])->validate();

        $client = $clients->findInWorkspace($tenant->workspace(), (int) $data['client_id']);
        Gate::authorize('update', $client);

        unset($data['client_id']);

        return Response::structured(['client' => $this->clientPayload($clients->update($client, $request->user(), $data, 'mcp'))]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('The client.')->required(),
            'name' => $schema->string(),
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
