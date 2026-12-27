<?php

namespace App\Http\Resources;

use App\Enums\IntegrationAuthType;
use App\Enums\IntegrationProvider;
use App\Models\ClientIntegration;
use App\Models\User;
use App\Services\Connectors\ClientDataService;
use App\Services\Connectors\ConnectionHealth;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Never includes credentials, only whether one is configured.
 *
 * @mixin ClientIntegration
 */
class ClientIntegrationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $private = $this->isPrivateTo($request->user());

        return [
            'id' => $this->id,
            'client_id' => $this->client_id,
            'provider' => $this->provider->value,
            'provider_label' => $this->provider->label(),
            'name' => $this->name,
            'display_name' => $this->displayName(),
            'auth_type' => $this->auth_type->value,
            'auth_type_label' => $this->auth_type->label(),
            'status' => $this->status->value,
            // A link or ID is not a secret; every other kind of credential is never sent.
            'reference' => ! $private && $this->auth_type === IntegrationAuthType::Reference ? ($this->credentials['reference'] ?? null) : null,
            'extras' => collect($this->provider->extras())->mapWithKeys(fn (array $extra) => [$extra['name'] => $extra['secret'] || $private ? null : ($this->credentials[$extra['name']] ?? null)]),
            'saved_secrets' => collect($this->provider->extras())->where('secret', true)->pluck('name')->filter(fn (string $name) => filled($this->credentials[$name] ?? null))->values(),
            // Read or synced by the portal, rather than only recorded.
            'syncs' => ClientDataService::supports($this->provider),
            'testable' => ConnectionHealth::testsClient($this->provider),
            'credential_configured' => $this->hasCredentials(),
            'private' => $private,
            'available' => $this->provider->isAvailable(),
            'connected_at' => $this->connected_at?->toISOString(),
            'last_verified_at' => $this->last_verified_at?->toISOString(),
            'last_tested_at' => $this->last_tested_at?->toISOString(),
            'last_used_at' => $this->last_used_at?->toISOString(),
            'last_error' => $this->last_error,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'can' => $this->when($request->user() !== null, fn () => [
                'disconnect' => $request->user()->can('disconnect', $this->resource),
                'update' => $request->user()->can('update', $this->resource),
                'delete' => $request->user()->can('delete', $this->resource),
            ]),
        ];
    }

    /** A phone number or an account name says who the client is outside the work. Only people who run that part see it. */
    private function isPrivateTo(?User $user): bool
    {
        $needed = match ($this->provider) {
            IntegrationProvider::WhatsApp, IntegrationProvider::WordPress => 'delivery.workflow.manage',
            IntegrationProvider::Xero => 'money.invoices.view',
            IntegrationProvider::UpworkContract => 'operations.integrations.update',
            default => null,
        };

        return $needed !== null && ! $user?->hasPermission($needed, $this->client->workspace_id);
    }
}
