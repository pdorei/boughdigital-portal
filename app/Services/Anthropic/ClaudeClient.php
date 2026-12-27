<?php

namespace App\Services\Anthropic;

use App\Enums\PlatformIntegrationProvider;
use App\Models\AiRun;
use App\Services\Ai\AiContext;
use App\Services\Connectors\OutsideCall;
use App\Services\Integrations\PlatformIntegrationService;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Calls the Claude Messages API with plain requests (no beta headers) and the
 * key stored (encrypted) in the
 * Anthropic platform integration. Every call records token usage and an
 * estimated USD cost; calls stop once the month's spend reaches the cap.
 * Logs carry model, purpose and token counts only, never prompts or keys.
 */
class ClaudeClient
{
    public function __construct(private PlatformIntegrationService $integrations) {}

    public function proposalModel(): string
    {
        return (string) $this->integrations->get(PlatformIntegrationProvider::Anthropic)
            ->setting('model', config('services.anthropic.default_model'));
    }

    /** For strategy and audits. */
    public function strongModel(): string
    {
        return (string) $this->integrations->get(PlatformIntegrationProvider::Anthropic)
            ->setting('strong_model', config('services.anthropic.default_strong_model'));
    }

    public function fitModel(): string
    {
        return (string) $this->integrations->get(PlatformIntegrationProvider::Anthropic)
            ->setting('fit_model', config('services.anthropic.default_fit_model'));
    }

    public function isConfigured(): bool
    {
        return $this->integrations->get(PlatformIntegrationProvider::Anthropic)->isConnected();
    }

    public function budgetRemaining(): float
    {
        $cap = (float) $this->integrations->get(PlatformIntegrationProvider::Anthropic)
            ->setting('monthly_cap_usd', config('services.anthropic.default_monthly_cap_usd'));

        return round($cap - $this->integrations->anthropicSpendThisMonth(), 4);
    }

    /**
     * Sends one request. With $schema the answer is constrained to that JSON
     * schema (structured outputs); callers still validate the decoded JSON.
     *
     * @param  array<string, mixed>|null  $schema
     *
     * @throws ClaudeException
     */
    public function message(string $model, string $system, string $prompt, ?array $schema = null, int $maxTokens = 8000, string $purpose = 'general', ?AiContext $context = null, ?int $timeout = null): ClaudeResponse
    {
        try {
            $response = $this->send($model, $system, $prompt, $schema, $maxTokens, $purpose, $usage, $timeout);
        } catch (ClaudeException $exception) {
            $this->record($context, $purpose, $usage ?? ['model' => $model], $exception->reason, $exception->getMessage());

            throw $exception;
        }
        $this->record($context, $purpose, $usage, 'completed');

        return $response;
    }

    /**
     * One row for every call, successful or not. Prompts and answers are not
     * stored: only the prompt version, model, tokens, cost and outcome.
     *
     * @param  array<string, mixed>  $usage
     */
    private function record(?AiContext $context, string $purpose, array $usage, string $status, ?string $error = null): void
    {
        $save = fn () => AiRun::query()->create([
            'workspace_id' => $context?->workspaceId,
            'client_id' => $context?->clientId,
            'article_id' => $context?->articleId,
            'prompt_version_id' => $context?->promptVersionId,
            'user_id' => $context?->userId,
            'job' => $context?->job,
            'purpose' => $purpose,
            'status' => $status,
            'error' => $error ? mb_substr($error, 0, 300) : null,
            ...$usage,
        ]);
        $context?->workspaceId ? DatabaseContext::forWorkspace($context->workspaceId, $save) : DatabaseContext::forPlatform($save);
    }

    /**
     * @param  array<string, mixed>|null  $schema
     * @param  array<string, mixed>|null  $usage  filled once the API has reported usage, even if the answer is then refused
     */
    private function send(string $model, string $system, string $prompt, ?array $schema, int $maxTokens, string $purpose, ?array &$usage = null, ?int $timeout = null): ClaudeResponse
    {
        $integration = $this->integrations->get(PlatformIntegrationProvider::Anthropic);
        $apiKey = $integration->isConnected() ? ($integration->credentials['api_key'] ?? null) : null;

        if (blank($apiKey)) {
            throw new ClaudeException(ClaudeException::NOT_CONFIGURED, 'Claude is not connected. Add the API key in Connections.');
        }

        if ($this->budgetRemaining() <= 0) {
            throw new ClaudeException(ClaudeException::BUDGET_EXCEEDED, 'The monthly Claude spending cap has been reached.');
        }

        $body = [
            'model' => $model,
            'max_tokens' => $maxTokens,
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $prompt]],
        ];

        if ($schema !== null) {
            $body['output_config'] = ['format' => ['type' => 'json_schema', 'schema' => $schema]];
        }

        $headers = [
            'x-api-key' => $apiKey,
            'anthropic-version' => config('services.anthropic.version'),
        ];

        try {
            // Repeated only when Claude is too busy to start: nothing was written or charged then.
            $response = OutsideCall::send(fn () => Http::withHeaders($headers)
                ->acceptJson()
                ->timeout($timeout ?? (int) config('services.anthropic.timeout', 120))
                ->post(rtrim(config('services.anthropic.base_url'), '/').'/messages', $body));
        } catch (ConnectionException) {
            $this->integrations->answered(PlatformIntegrationProvider::Anthropic, 'Claude did not answer. Try again later.');

            throw new ClaudeException(ClaudeException::REQUEST_FAILED, 'Could not reach the Claude API.');
        }

        if ($response->failed()) {
            $type = (string) $response->json('error.type', 'error');
            Log::warning('claude.request_failed', ['purpose' => $purpose, 'model' => $model, 'status' => $response->status(), 'type' => $type]);

            if ($response->status() === 401) {
                $this->integrations->markError(PlatformIntegrationProvider::Anthropic, 'The Claude API key was rejected.');
            } elseif ($problem = self::problem($response->status())) {
                $this->integrations->answered(PlatformIntegrationProvider::Anthropic, $problem);
            }

            throw new ClaudeException(ClaudeException::REQUEST_FAILED, trim((self::problem($response->status()) ?? '')." Claude API error ({$response->status()} {$type})."));
        }

        $payload = $response->json();
        $servedBy = (string) ($payload['model'] ?? $model);
        $inputTokens = (int) data_get($payload, 'usage.input_tokens', 0)
            + (int) data_get($payload, 'usage.cache_creation_input_tokens', 0)
            + (int) data_get($payload, 'usage.cache_read_input_tokens', 0);
        $outputTokens = (int) data_get($payload, 'usage.output_tokens', 0);
        $cost = $this->estimateCost($servedBy, $inputTokens, $outputTokens);

        $this->integrations->recordAnthropicUsage($inputTokens, $outputTokens, $cost);
        $this->integrations->answered(PlatformIntegrationProvider::Anthropic, null);
        $usage = ['model' => $servedBy, 'input_tokens' => $inputTokens, 'output_tokens' => $outputTokens, 'cost_usd' => $cost];

        Log::info('claude.request', [
            'purpose' => $purpose,
            'model' => $servedBy,
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'cost_usd' => $cost,
            'stop_reason' => $payload['stop_reason'] ?? null,
        ]);

        $stopReason = $payload['stop_reason'] ?? null;

        if ($stopReason === 'refusal') {
            throw new ClaudeException(ClaudeException::REFUSED, 'Claude declined this request.');
        }

        if ($stopReason === 'max_tokens') {
            throw new ClaudeException(ClaudeException::TRUNCATED, 'Claude ran out of output tokens before finishing.');
        }

        $text = collect($payload['content'] ?? [])
            ->where('type', 'text')
            ->pluck('text')
            ->implode('');

        return new ClaudeResponse($text, $servedBy, $inputTokens, $outputTokens, $cost);
    }

    /** What to do about a refusal, or null when only this one question was wrong. */
    public static function problem(int $status): ?string
    {
        return match (true) {
            $status === 401 => 'Claude does not accept the API key. Enter the right key.',
            $status === 402 => 'There is a problem with the payment of the Claude account. Check the billing at Anthropic.',
            $status === 403 => 'The Claude API key may not do this. Check what the key is allowed to use at Anthropic.',
            $status === 429 => 'Claude gets too many requests at the moment. Try again in a few minutes.',
            $status >= 500 => 'Claude is overloaded at the moment. Try again in a few minutes.',
            default => null,
        };
    }

    /** Asks which models the key may use. This costs nothing. */
    public function check(): string
    {
        $key = $this->integrations->get(PlatformIntegrationProvider::Anthropic)->credentials['api_key'] ?? null;
        if (blank($key)) {
            throw new ClaudeException(ClaudeException::NOT_CONFIGURED, 'Claude is not connected. Add the API key first.');
        }
        try {
            $response = OutsideCall::send(fn () => Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => config('services.anthropic.version')])->acceptJson()->timeout(20)->get(rtrim(config('services.anthropic.base_url'), '/').'/models', ['limit' => 1]), reads: true);
        } catch (ConnectionException) {
            throw new ClaudeException(ClaudeException::REQUEST_FAILED, 'Claude did not answer. Try again later.');
        }
        if ($response->failed()) {
            throw new ClaudeException(ClaudeException::REQUEST_FAILED, self::problem($response->status()) ?? "Claude could not answer (error {$response->status()}).");
        }

        return 'Claude accepts the key.';
    }

    public function estimateCost(string $model, int $inputTokens, int $outputTokens): float
    {
        $models = config('services.anthropic.models', []);
        // Unknown models are priced as the most expensive configured one, so the cap stays conservative.
        $price = $models[$model] ?? collect($models)->sortByDesc('output')->first() ?? ['input' => 0, 'output' => 0];

        return round(($inputTokens * $price['input'] + $outputTokens * $price['output']) / 1_000_000, 6);
    }
}
