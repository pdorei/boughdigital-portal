<?php

namespace App\Services\Claude;

use App\Enums\UpworkClaudeTask;
use App\Services\Integrations\PlatformIntegrationService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Starts a Claude Code cloud scheduled task ("routine") through its API
 * trigger: POST {fire URL} with the task's own bearer token and a short text
 * payload. The answer carries the new Claude session's id and URL.
 *
 * Documented at platform.claude.com/docs/en/api/claude-code/routines-fire
 * (experimental). That endpoint has no idempotency key: every successful
 * request creates a new session. So this client sends exactly one request per
 * call and never retries; callers lock and record state before firing.
 */
class RoutineClient
{
    public function __construct(private PlatformIntegrationService $integrations) {}

    /**
     * Accepts a full fire URL or a bare routine id (trig_...) and returns the
     * canonical fire URL, or null when it is not a routine on api.anthropic.com.
     */
    public static function normaliseFireUrl(string $value): ?string
    {
        $value = trim($value);
        $base = rtrim((string) config('upwork.routines.base_url'), '/');

        if (preg_match('/^trig_[A-Za-z0-9]{8,64}$/', $value)) {
            return "{$base}/{$value}/fire";
        }

        return preg_match('#^'.preg_quote($base, '#').'/trig_[A-Za-z0-9]{8,64}/fire$#', $value) ? $value : null;
    }

    public function configured(UpworkClaudeTask $task): bool
    {
        return $this->integrations->upworkTaskConfigured($task);
    }

    /**
     * @throws RoutineFireException
     */
    public function fire(UpworkClaudeTask $task, string $text): RoutineFireResult
    {
        $config = $this->integrations->upworkTask($task);
        $url = self::normaliseFireUrl((string) $config['fire_url']);

        if ($url === null || blank($config['token'])) {
            throw new RoutineFireException(RoutineFireException::NOT_CONFIGURED, "The {$task->label()} task is not set up. Add its fire URL and token in Connections.");
        }

        $started = microtime(true);

        try {
            $response = Http::withToken((string) $config['token'])
                ->withHeaders([
                    'anthropic-version' => config('services.anthropic.version'),
                    'anthropic-beta' => config('upwork.routines.beta'),
                ])
                ->acceptJson()
                ->asJson()
                ->timeout((int) config('upwork.routines.timeout', 30))
                ->post($url, ['text' => $text]);
        } catch (ConnectionException) {
            return $this->failed($task, $started, new RoutineFireException(
                RoutineFireException::MAYBE_STARTED,
                "No answer from Claude when starting the {$task->label()} task. It may or may not have started; check the task's history in Claude.",
            ));
        }

        if ($response->successful()) {
            $sessionUrl = $response->json('claude_code_session_url');
            // Only a claude.ai link is ever shown as a link in the portal.
            $sessionUrl = is_string($sessionUrl) && str_starts_with($sessionUrl, 'https://claude.ai/') ? mb_substr($sessionUrl, 0, 2048) : null;
            $sessionId = $response->json('claude_code_session_id');
            $sessionId = is_string($sessionId) ? mb_substr($sessionId, 0, 255) : null;

            Log::info('claude.routine_fired', ['task' => $task->value, 'ms' => $this->ms($started), 'session_id' => $sessionId]);
            $this->integrations->recordUpworkFire($task, $sessionUrl, null);

            return new RoutineFireResult($sessionId, $sessionUrl);
        }

        $type = (string) $response->json('error.type', 'error');
        // The API's own message is safe to show; the token is never echoed back.
        $reason = Str::limit((string) $response->json('error.message', ''), 200);
        $detail = trim("HTTP {$response->status()} {$type}".($reason !== '' ? ": {$reason}" : ''));

        $exception = match (true) {
            $response->status() === 429 => new RoutineFireException(
                RoutineFireException::RATE_LIMITED,
                "Claude's routine limit was reached ({$detail}). Nothing was started; the next scheduled time will try again.",
            ),
            $response->serverError() => new RoutineFireException(
                RoutineFireException::MAYBE_STARTED,
                "Claude returned an error when starting the {$task->label()} task ({$detail}). It may or may not have started; check the task's history in Claude.",
            ),
            default => new RoutineFireException(
                RoutineFireException::NOT_STARTED,
                "Claude refused to start the {$task->label()} task ({$detail}). Check the fire URL and token in Connections.",
            ),
        };

        return $this->failed($task, $started, $exception);
    }

    private function failed(UpworkClaudeTask $task, float $started, RoutineFireException $exception): never
    {
        Log::warning('claude.routine_fire_failed', ['task' => $task->value, 'ms' => $this->ms($started), 'kind' => $exception->kind]);
        $this->integrations->recordUpworkFire($task, null, $exception->getMessage());

        throw $exception;
    }

    private function ms(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
