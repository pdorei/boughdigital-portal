<?php

namespace App\Services\Integrations;

use App\Enums\ActivityEvent;
use App\Enums\IntegrationAuthType;
use App\Enums\IntegrationProvider;
use App\Enums\IntegrationStatus;
use App\Models\Client;
use App\Models\ClientIntegration;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stores client integrations and their encrypted credentials. No provider API
 * is called here; App\Services\Connectors reads $integration->credentials.
 * Activity entries record which integration changed, never secret values.
 */
class ClientIntegrationService
{
    public function __construct(private ActivityLogger $activity) {}

    public function listForClient(Client $client): Collection
    {
        return $client->integrations()
            ->orderBy('provider')
            ->orderBy('name')
            ->get()
            ->each->setRelation('client', $client);
    }

    public function findForClient(Client $client, int $id): ClientIntegration
    {
        return $client->integrations()->findOrFail($id)->setRelation('client', $client);
    }

    public function create(Client $client, User $user, array $data, string $source = 'portal'): ClientIntegration
    {
        $provider = IntegrationProvider::from($data['provider']);

        if (! $provider->isAvailable()) {
            throw ValidationException::withMessages(['provider' => "{$provider->label()} connections are not available yet."]);
        }

        $integration = DB::transaction(function () use ($client, $provider, $data): ClientIntegration {
            // Serialises concurrent creates so the duplicate check below holds.
            Client::query()->whereKey($client->id)->lockForUpdate()->first();

            if ($client->integrations()->where('provider', $provider)->exists()) {
                throw ValidationException::withMessages(['provider' => "This client already has a {$provider->label()} integration. Edit it instead."]);
            }

            return $client->integrations()->create([
                'provider' => $provider,
                'auth_type' => $provider->authType(),
                'name' => $this->name($data['name'] ?? null),
                'credentials' => $this->credentials($provider, $provider->authType(), $data['credentials'] ?? []),
                'status' => IntegrationStatus::Connected,
                'connected_at' => now(),
            ])->setRelation('client', $client);
        });

        $this->log(ActivityEvent::IntegrationConnected, $integration, $user, $source);

        return $integration;
    }

    /**
     * A blank credential keeps the saved one. Entering a credential for a
     * disconnected integration reconnects it.
     */
    public function update(ClientIntegration $integration, User $user, array $data, string $source = 'portal'): ClientIntegration
    {
        $changed = [];
        $before = $integration->credentials ?? [];

        if (array_key_exists('name', $data)) {
            $integration->name = $this->name($data['name']);
            $changed = $integration->isDirty('name') ? ['name'] : [];
        }

        $enteredCredential = array_filter($data['credentials'] ?? [], fn ($value) => filled($value)) !== [];

        if ($enteredCredential) {
            if ($integration->auth_type !== $integration->provider->authType()) {
                // The provider is set up in another way since this was saved, so the old key is of no use.
                $integration->fill(['auth_type' => $integration->provider->authType(), 'credentials' => null]);
            }
            $integration->credentials = $this->credentials($integration->provider, $integration->auth_type, $data['credentials'], $integration->credentials ?? []);
            $changed[] = 'credentials';
        }

        // A rename alone does not clear an error or disconnected state; a new credential does.
        $reconnected = $integration->status !== IntegrationStatus::Connected && $enteredCredential;
        if ($enteredCredential && ($before['reference'] ?? null) !== ($integration->credentials['reference'] ?? null)) {
            // What the old sheet looked like says nothing about the new one.
            $integration->settings = array_diff_key($integration->settings ?? [], ['snapshot' => true, 'result' => true]);
        }

        if ($reconnected) {
            $integration->forceFill(['status' => IntegrationStatus::Connected, 'connected_at' => now(), 'last_error' => null]);
        }

        $integration->save();

        if ($reconnected) {
            $this->log(ActivityEvent::IntegrationConnected, $integration, $user, $source);
        } elseif ($changed !== []) {
            $this->log(ActivityEvent::IntegrationUpdated, $integration, $user, $source, ['fields' => $changed]);
        }

        return $integration;
    }

    /**
     * Removes the stored credentials but keeps the record so it can be reconnected.
     */
    public function disconnect(ClientIntegration $integration, User $user, string $source = 'portal'): ClientIntegration
    {
        $integration->forceFill([
            'credentials' => null,
            'status' => IntegrationStatus::Disconnected,
            'connected_at' => null,
            'last_error' => null,
        ])->save();

        $this->log(ActivityEvent::IntegrationDisconnected, $integration, $user, $source);

        return $integration;
    }

    public function delete(ClientIntegration $integration, User $user, string $source = 'portal'): void
    {
        DB::transaction(function () use ($integration, $user, $source): void {
            $this->log(ActivityEvent::IntegrationDeleted, $integration, $user, $source);

            $integration->delete();
        });
    }

    private function name(?string $name): ?string
    {
        return trim((string) $name) ?: null;
    }

    private function credentials(IntegrationProvider $provider, IntegrationAuthType $authType, array $input, array $saved = []): array
    {
        $field = $authType->credentialField();
        $value = trim((string) ($input[$field] ?? '')) ?: ($saved[$field] ?? null);

        if ($value === null) {
            throw ValidationException::withMessages(["credentials.{$field}" => 'Enter the '.$authType->label().'.']);
        }

        if (($provider->reference()['link'] ?? false) && ! (filter_var($value, FILTER_VALIDATE_URL) && str_starts_with(mb_strtolower($value), 'https://'))) {
            throw ValidationException::withMessages(["credentials.{$field}" => 'Enter a link that starts with https://.']);
        }

        // An ID is shown to the team, so a key pasted by mistake is refused.
        if (($provider->reference()['digits'] ?? false) && ! ctype_digit($value)) {
            throw ValidationException::withMessages(["credentials.{$field}" => 'Enter the number of the project only, not a key.']);
        }

        $result = [$field => $value];
        foreach ($provider->extras() as $extra) {
            $entered = trim((string) ($input[$extra['name']] ?? ''));
            // Blank keeps a secret, and clears what can be seen in the form.
            $result[$extra['name']] = $entered !== '' ? $entered : ($extra['secret'] ? $saved[$extra['name']] ?? null : (array_key_exists($extra['name'], $input) ? null : $saved[$extra['name']] ?? null));
        }

        return array_filter($result, fn ($part) => $part !== null);
    }

    private function log(ActivityEvent $event, ClientIntegration $integration, User $user, string $source, array $details = []): void
    {
        $this->activity->log($event, $integration->client->workspace, $user, $integration, [
            'name' => $integration->displayName(),
            'provider' => $integration->provider->value,
            'auth_type' => $integration->auth_type->value,
            ...$details,
        ], $source);
    }
}
