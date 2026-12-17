<?php

namespace App\Services\Integrations;

use App\Enums\ActivityEvent;
use App\Enums\IntegrationStatus;
use App\Enums\PlatformIntegrationProvider;
use App\Enums\UpworkClaudeTask;
use App\Models\PlatformIntegration;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use Illuminate\Support\Facades\DB;

/**
 * Stores platform-level connections (the Upwork Claude tasks, the Claude API
 * key) and their encrypted credentials. publicStatus() is the only shape that leaves the backend: it
 * exposes configured flags, never keys or tokens. Activity entries record
 * what changed, never secret values.
 */
class PlatformIntegrationService
{
    public function __construct(private ActivityLogger $activity) {}

    public function get(PlatformIntegrationProvider $provider): PlatformIntegration
    {
        return PlatformIntegration::for($provider);
    }

    /**
     * @return array<string, mixed>
     */
    public function publicStatus(PlatformIntegrationProvider $provider): array
    {
        $integration = $this->get($provider);

        $status = [
            'provider' => $provider->value,
            'label' => $provider->label(),
            'status' => ($integration->status ?? IntegrationStatus::Disconnected)->value,
            'connected' => $integration->isConnected(),
            'credential_configured' => $integration->hasCredentials(),
            'connected_at' => $integration->connected_at?->toISOString(),
            'last_refreshed_at' => $integration->last_refreshed_at?->toISOString(),
            'last_error' => $integration->last_error,
        ];

        if ($provider === PlatformIntegrationProvider::Upwork) {
            // Fire URLs are shown so they can be checked; tokens never are.
            $status['tasks'] = collect(UpworkClaudeTask::cases())->mapWithKeys(fn (UpworkClaudeTask $task) => [$task->value => [
                'label' => $task->label(),
                'fire_url' => $integration->setting("tasks.{$task->value}.fire_url"),
                'token_configured' => filled($this->upworkTask($task)['token']),
                'configured' => $this->upworkTaskConfigured($task),
                'last_fired_at' => $integration->setting("tasks.{$task->value}.last_fired_at"),
                'last_session_url' => $integration->setting("tasks.{$task->value}.last_session_url"),
                'last_fire_error' => $integration->setting("tasks.{$task->value}.last_fire_error"),
            ]])->all();
        }

        if ($provider === PlatformIntegrationProvider::Anthropic) {
            $status['model'] = $integration->setting('model', config('services.anthropic.default_model'));
            $status['fit_model'] = $integration->setting('fit_model', config('services.anthropic.default_fit_model'));
            $status['monthly_cap_usd'] = (float) $integration->setting('monthly_cap_usd', config('services.anthropic.default_monthly_cap_usd'));
            $usage = $integration->setting('usage.'.now()->format('Y-m'), []);
            $status['usage_this_month'] = [
                'input_tokens' => (int) ($usage['input_tokens'] ?? 0),
                'output_tokens' => (int) ($usage['output_tokens'] ?? 0),
                'cost_usd' => round((float) ($usage['cost_usd'] ?? 0), 4),
            ];
            $status['models'] = collect(config('services.anthropic.models'))
                ->map(fn (array $model, string $id) => ['value' => $id, 'label' => $model['label']])
                ->values()
                ->all();
        }

        return $status;
    }

    /**
     * The fire URL and token of one Claude task. Backend use only (RoutineClient).
     *
     * @return array{fire_url: ?string, token: ?string}
     */
    public function upworkTask(UpworkClaudeTask $task): array
    {
        $integration = $this->get(PlatformIntegrationProvider::Upwork);

        return [
            'fire_url' => $integration->setting("tasks.{$task->value}.fire_url"),
            'token' => $integration->hasCredentials() ? ($integration->credentials["{$task->value}_token"] ?? null) : null,
        ];
    }

    public function upworkTaskConfigured(UpworkClaudeTask $task): bool
    {
        $config = $this->upworkTask($task);

        return filled($config['fire_url']) && filled($config['token']);
    }

    /**
     * Saves a task's fire URL; a blank token keeps the saved one. The token is
     * write-only: it is never returned by any response.
     */
    public function saveUpworkTask(UpworkClaudeTask $task, string $fireUrl, ?string $token, User $user): PlatformIntegration
    {
        $integration = $this->get(PlatformIntegrationProvider::Upwork);
        $credentials = $integration->hasCredentials() ? ($integration->credentials ?? []) : [];
        $changed = [];

        if (filled($token)) {
            $credentials["{$task->value}_token"] = $token;
            $changed[] = 'token';
        }

        $settings = $integration->settings ?? [];
        if (data_get($settings, "tasks.{$task->value}.fire_url") !== $fireUrl) {
            data_set($settings, "tasks.{$task->value}.fire_url", $fireUrl);
            $changed[] = 'fire_url';
        }

        $integration->forceFill([
            'credentials' => $credentials ?: null,
            'settings' => $settings,
            'last_error' => null,
        ]);
        $this->refreshUpworkStatus($integration, $user);
        $integration->save();

        if ($changed !== []) {
            $this->activity->log(ActivityEvent::PlatformIntegrationUpdated, null, $user, $integration, [
                'provider' => 'upwork',
                'task' => $task->value,
                'fields' => $changed,
            ]);
        }

        return $integration;
    }

    /**
     * Removes a task's fire URL and token. Fire history is kept.
     */
    public function clearUpworkTask(UpworkClaudeTask $task, User $user): PlatformIntegration
    {
        $integration = $this->get(PlatformIntegrationProvider::Upwork);
        $credentials = $integration->hasCredentials() ? ($integration->credentials ?? []) : [];
        unset($credentials["{$task->value}_token"]);

        $settings = $integration->settings ?? [];
        data_set($settings, "tasks.{$task->value}.fire_url", null);

        $integration->forceFill(['credentials' => $credentials ?: null, 'settings' => $settings]);
        $this->refreshUpworkStatus($integration, $user);
        $integration->save();

        $this->activity->log(ActivityEvent::PlatformIntegrationUpdated, null, $user, $integration, [
            'provider' => 'upwork',
            'task' => $task->value,
            'removed' => true,
        ]);

        return $integration;
    }

    /**
     * Records a fire attempt (time, session link, error) for the Connections page.
     */
    public function recordUpworkFire(UpworkClaudeTask $task, ?string $sessionUrl, ?string $error): void
    {
        $integration = $this->get(PlatformIntegrationProvider::Upwork);

        if (! $integration->exists) {
            return;
        }

        $settings = $integration->settings ?? [];
        data_set($settings, "tasks.{$task->value}.last_fired_at", now()->toISOString());
        data_set($settings, "tasks.{$task->value}.last_fire_error", $error === null ? null : mb_substr($error, 0, 500));

        if ($sessionUrl !== null) {
            data_set($settings, "tasks.{$task->value}.last_session_url", $sessionUrl);
        }

        $integration->forceFill(['settings' => $settings])->save();
    }

    private function refreshUpworkStatus(PlatformIntegration $integration, User $user): void
    {
        $configured = collect(UpworkClaudeTask::cases())->contains(fn (UpworkClaudeTask $task) => filled(data_get($integration->settings, "tasks.{$task->value}.fire_url"))
            && filled(($integration->credentials ?? [])["{$task->value}_token"] ?? null));

        if ($configured && $integration->status !== IntegrationStatus::Connected) {
            $integration->status = IntegrationStatus::Connected;
            $integration->connected_at = now();
            $integration->connected_by = $user->id;
        } elseif (! $configured) {
            $integration->status = IntegrationStatus::Disconnected;
            $integration->connected_at = null;
        }
    }

    /**
     * A blank API key keeps the saved one.
     *
     * @param  array{api_key?: ?string, model?: string, fit_model?: string, monthly_cap_usd?: float|int|string}  $data
     */
    public function updateAnthropic(User $user, array $data): PlatformIntegration
    {
        $integration = $this->get(PlatformIntegrationProvider::Anthropic);
        $changed = [];

        $apiKey = trim((string) ($data['api_key'] ?? ''));
        if ($apiKey !== '') {
            $integration->credentials = ['api_key' => $apiKey];
            $integration->status = IntegrationStatus::Connected;
            $integration->connected_at = now();
            $integration->connected_by = $user->id;
            $integration->last_error = null;
            $changed[] = 'api_key';
        }

        $settings = $integration->settings ?? [];
        foreach (['model', 'fit_model', 'monthly_cap_usd'] as $field) {
            if (array_key_exists($field, $data) && ($settings[$field] ?? null) != $data[$field]) {
                $settings[$field] = $field === 'monthly_cap_usd' ? (float) $data[$field] : $data[$field];
                $changed[] = $field;
            }
        }
        $integration->settings = $settings;
        $integration->status ??= IntegrationStatus::Disconnected;
        $integration->save();

        if ($changed !== []) {
            $this->activity->log(ActivityEvent::PlatformIntegrationUpdated, null, $user, $integration, [
                'provider' => 'anthropic',
                'fields' => $changed,
            ]);
        }

        return $integration;
    }

    /**
     * Clears the credentials but keeps the record (and Claude's usage history).
     */
    public function disconnect(PlatformIntegrationProvider $provider, User $user): PlatformIntegration
    {
        $integration = $this->get($provider);

        $integration->forceFill([
            'credentials' => null,
            'status' => IntegrationStatus::Disconnected,
            'connected_at' => null,
            'last_error' => null,
        ])->save();

        $this->activity->log(
            $provider === PlatformIntegrationProvider::Upwork ? ActivityEvent::UpworkDisconnected : ActivityEvent::PlatformIntegrationUpdated,
            null,
            $user,
            $integration,
            ['provider' => $provider->value, 'disconnected' => true],
        );

        return $integration;
    }

    public function markError(PlatformIntegrationProvider $provider, string $message): void
    {
        $integration = $this->get($provider);

        if (! $integration->exists) {
            return;
        }

        $integration->forceFill(['status' => IntegrationStatus::Error, 'last_error' => mb_substr($message, 0, 500)])->save();
    }

    /**
     * Adds token usage to the month's total under a row lock, so parallel
     * queue workers do not overwrite each other's counts.
     */
    public function recordAnthropicUsage(int $inputTokens, int $outputTokens, float $costUsd): void
    {
        DB::transaction(function () use ($inputTokens, $outputTokens, $costUsd): void {
            $integration = PlatformIntegration::query()
                ->where('provider', PlatformIntegrationProvider::Anthropic->value)
                ->lockForUpdate()
                ->first();

            if (! $integration) {
                return;
            }

            $month = now()->format('Y-m');
            $settings = $integration->settings ?? [];
            $usage = $settings['usage'][$month] ?? [];

            $settings['usage'][$month] = [
                'input_tokens' => (int) ($usage['input_tokens'] ?? 0) + $inputTokens,
                'output_tokens' => (int) ($usage['output_tokens'] ?? 0) + $outputTokens,
                'cost_usd' => round((float) ($usage['cost_usd'] ?? 0) + $costUsd, 6),
            ];

            $integration->settings = $settings;
            $integration->save();
        });
    }

    public function anthropicSpendThisMonth(): float
    {
        return (float) $this->get(PlatformIntegrationProvider::Anthropic)->setting('usage.'.now()->format('Y-m').'.cost_usd', 0);
    }
}
