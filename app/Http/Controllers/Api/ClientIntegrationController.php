<?php

namespace App\Http\Controllers\Api;

use App\Enums\IntegrationProvider;
use App\Enums\PlatformIntegrationProvider;
use App\Http\Controllers\Controller;
use App\Http\Requests\Integrations\IntegrationRequest;
use App\Http\Resources\ClientIntegrationResource;
use App\Jobs\Connectors\RefreshIntegration;
use App\Models\Client;
use App\Models\ClientIntegration;
use App\Services\Clients\ClientService;
use App\Services\Connectors\ClientDataService;
use App\Services\Connectors\ConnectionHealth;
use App\Services\Connectors\ServiceConnections;
use App\Services\Integrations\ClientIntegrationService;
use App\Services\Semrush\SemrushClient;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class ClientIntegrationController extends Controller
{
    public function __construct(
        private ClientIntegrationService $integrations,
        private ClientService $clients,
        private TenantContext $tenant,
    ) {}

    public function index(Request $request, string $workspace, int $client): AnonymousResourceCollection
    {
        $client = $this->client($client);
        $this->authorize('viewAny', [ClientIntegration::class, $client]);

        return ClientIntegrationResource::collection($this->integrations->listForClient($client))->additional(['meta' => [
            'can_create' => $request->user()->can('create', [ClientIntegration::class, $client]),
        ]]);
    }

    public function store(IntegrationRequest $request, string $workspace, int $client): ClientIntegrationResource
    {
        $client = $this->client($client);
        $this->authorize('create', [ClientIntegration::class, $client]);

        return new ClientIntegrationResource($this->integrations->create($client, $request->user(), $request->validated()));
    }

    public function show(string $workspace, int $client, int $integration): ClientIntegrationResource
    {
        return new ClientIntegrationResource($this->integration('view', $client, $integration));
    }

    public function update(IntegrationRequest $request, string $workspace, int $client, int $integration): ClientIntegrationResource
    {
        $integration = $this->integration('update', $client, $integration);

        return new ClientIntegrationResource($this->integrations->update($integration, $request->user(), $request->validated()));
    }

    public function disconnect(Request $request, string $workspace, int $client, int $integration): ClientIntegrationResource
    {
        $integration = $this->integration('disconnect', $client, $integration);

        return new ClientIntegrationResource($this->integrations->disconnect($integration, $request->user()));
    }

    /** Reads or syncs it now instead of at its next turn. */
    public function sync(Request $request, string $workspace, int $client, int $integration): JsonResponse
    {
        $integration = $this->integration('update', $client, $integration);
        abort_unless(ClientDataService::supports($integration->provider) && $integration->hasCredentials(), 404);
        if ($integration->provider === IntegrationProvider::Semrush) {
            if (! app(SemrushClient::class)->isConfigured()) {
                return response()->json(['message' => 'Semrush is not connected. A Super Admin adds the key under Connections.'], 422);
            }
        } elseif (! app(ServiceConnections::class)->for(PlatformIntegrationProvider::Google, $this->tenant->workspace()->id)) {
            return response()->json(['message' => 'The Google account of the agency is not connected for this workspace. A Super Admin connects it under Connections.'], 422);
        }
        RefreshIntegration::dispatch($this->tenant->workspace()->id, $integration->id);

        return response()->json(['message' => 'Started. The result appears here in a minute.'], 202);
    }

    /** Asks the service one small question. A refusal is a normal answer, with what to do about it. */
    public function test(Request $request, ConnectionHealth $health, string $workspace, int $client, int $integration): JsonResponse
    {
        $integration = $this->integration('update', $client, $integration);
        abort_unless(ConnectionHealth::testsClient($integration->provider) && $integration->hasCredentials(), 404);

        return response()->json([...$health->testClient($integration, $request->user()), 'data' => new ClientIntegrationResource($integration)]);
    }

    public function history(ConnectionHealth $health, string $workspace, int $client, int $integration): JsonResponse
    {
        return response()->json(['data' => $health->history($this->integration('update', $client, $integration))]);
    }

    public function destroy(Request $request, string $workspace, int $client, int $integration): Response
    {
        $this->integrations->delete($this->integration('delete', $client, $integration), $request->user());

        return response()->noContent();
    }

    /**
     * The client is resolved inside the current workspace, so integrations of
     * another workspace or client are simply not found.
     */
    private function client(int $id): Client
    {
        return $this->clients->findInWorkspace($this->tenant->workspace(), $id);
    }

    private function integration(string $ability, int $clientId, int $id): ClientIntegration
    {
        $integration = $this->integrations->findForClient($this->client($clientId), $id);
        $this->authorize($ability, $integration);

        return $integration;
    }
}
