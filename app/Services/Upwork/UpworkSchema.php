<?php

namespace App\Services\Upwork;

use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Whether the Upwork tables exist yet. After a deploy and before the
 * migration is run they do not, and shared UI (sidebar badges) must not fail
 * because of it. Bound as a scoped singleton: checked once per request.
 */
class UpworkSchema
{
    private const TABLES = ['upwork_jobs', 'upwork_proposals'];

    private ?bool $ready = null;

    public function ready(): bool
    {
        if ($this->ready !== null) {
            return $this->ready;
        }

        try {
            return $this->ready = collect(self::TABLES)->every(fn (string $table) => Schema::hasTable($table));
        } catch (Throwable $exception) {
            report($exception);

            return $this->ready = false;
        }
    }
}
