<?php

namespace App\Services\Database;

/**
 * What happened when a maintenance command ran: shown on the Database page
 * and summarised in the activity log.
 */
final readonly class MaintenanceResult
{
    /**
     * @param  list<string>  $affected  migrations or seeder the command acted on
     */
    public function __construct(
        public bool $succeeded,
        public string $status,
        public string $command,
        public string $output,
        public array $affected = [],
        public int $durationMs = 0,
    ) {}

    /**
     * @return array{succeeded: bool, status: string, console: array{command: string, output: string, succeeded: bool}, affected: list<string>, duration_ms: int}
     */
    public function toArray(): array
    {
        return [
            'succeeded' => $this->succeeded,
            'status' => $this->status,
            'console' => [
                'command' => $this->command,
                'output' => $this->output,
                'succeeded' => $this->succeeded,
            ],
            'affected' => $this->affected,
            'duration_ms' => $this->durationMs,
        ];
    }
}
