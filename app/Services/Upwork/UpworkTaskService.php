<?php

namespace App\Services\Upwork;

use App\Enums\ActivityEvent;
use App\Enums\UpworkClaudeTask;
use App\Models\User;
use App\Services\Audit\ActivityLogger;
use App\Services\Claude\RoutineClient;
use App\Services\Claude\RoutineFireException;
use App\Services\Integrations\PlatformIntegrationService;
use Illuminate\Validation\ValidationException;

/**
 * Setting up the two Claude tasks on Connections, and the "Send test fire"
 * button. A test fire carries no run_id or proposal_id, so the task
 * instructions make it stop at once: it can never submit a proposal.
 */
class UpworkTaskService
{
    public const TEST_PAYLOAD = 'connection_test=1 (a test fire from the Bough portal: there is no run_id or proposal_id, so do nothing and stop)';

    public function __construct(
        private PlatformIntegrationService $integrations,
        private RoutineClient $routines,
        private ActivityLogger $activity,
    ) {}

    public function save(UpworkClaudeTask $task, string $fireUrl, ?string $token, User $user): void
    {
        $url = RoutineClient::normaliseFireUrl($fireUrl);

        if ($url === null) {
            throw ValidationException::withMessages(['fire_url' => 'Paste the fire URL from the task\'s API trigger (https://api.anthropic.com/v1/claude_code/routines/trig_.../fire) or its trig_ id.']);
        }

        if (blank($token) && blank($this->integrations->upworkTask($task)['token'])) {
            throw ValidationException::withMessages(['token' => 'Paste the token generated for this task\'s API trigger.']);
        }

        $this->integrations->saveUpworkTask($task, $url, filled($token) ? trim($token) : null, $user);
    }

    public function clear(UpworkClaudeTask $task, User $user): void
    {
        $this->integrations->clearUpworkTask($task, $user);
    }

    /**
     * @return array{ok: bool, message: string, session_url: ?string}
     */
    public function testFire(UpworkClaudeTask $task, User $user): array
    {
        try {
            $result = $this->routines->fire($task, self::TEST_PAYLOAD);
        } catch (RoutineFireException $exception) {
            return ['ok' => false, 'message' => $exception->getMessage(), 'session_url' => null];
        } finally {
            $this->activity->log(ActivityEvent::UpworkTaskTestFired, null, $user, null, ['task' => $task->value]);
        }

        return [
            'ok' => true,
            'message' => "The {$task->label()} task started. Open the session to check it stopped without doing anything.",
            'session_url' => $result->sessionUrl,
        ];
    }
}
