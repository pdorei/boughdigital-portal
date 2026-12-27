<?php

namespace App\Support\Tenancy;

use App\Models\Workspace;
use Closure;
use Illuminate\Support\Facades\Auth;

/**
 * Who the database should treat as asking. PostgreSQL uses it to decide which
 * rows exist (see RowLevelSecurity), in addition to Laravel's own checks.
 *
 * Normally it is the signed-in person and the workspace from the address. Work
 * without a person (jobs, schedules, and the few service steps that write for
 * someone else after authorizing) names one workspace. There is deliberately
 * no way to ask for every workspace: only a Super Admin's own account has that.
 */
final class DatabaseContext
{
    /** @var list<array{0: string, 1: ?int, 2: ?int}> */
    private array $stack = [];

    /** @return array{0: string, 1: ?int, 2: ?int} mode, user, workspace */
    public function current(): array
    {
        if ($this->stack) {
            return $this->stack[array_key_last($this->stack)];
        }
        // hasUser() never loads anyone, so asking here cannot start a query of its own.
        $guard = Auth::guard();
        $user = $guard->hasUser() ? $guard->user()->getAuthIdentifier() : null;

        return $user ? ['user', (int) $user, app(TenantContext::class)->maybeWorkspace()?->id] : ['', null, null];
    }

    /** Work for one workspace without a person. The caller has already authorized it. */
    public static function forWorkspace(Workspace|int $workspace, Closure $work): mixed
    {
        return app(self::class)->with(['workspace', null, $workspace instanceof Workspace ? $workspace->id : $workspace], $work);
    }

    /** Someone who has proved who they are, but is not signed in yet. Sees only their own memberships. */
    public static function forUser(int $userId, Closure $work): mixed
    {
        return app(self::class)->with(['user', $userId, null], $work);
    }

    /** Upwork and other platform tables. Reaches no workspace data at all. */
    public static function forPlatform(Closure $work): mixed
    {
        return app(self::class)->with(['platform', null, null], $work);
    }

    /** @param array{0: string, 1: ?int, 2: ?int} $context */
    public function with(array $context, Closure $work): mixed
    {
        $this->stack[] = $context;
        try {
            return $work();
        } finally {
            array_pop($this->stack);
        }
    }

    /** Queue workers bracket each job with these two, so failed() still runs inside the job's context. */
    public function enter(array $context): void
    {
        $this->stack[] = $context;
    }

    public function leave(): void
    {
        array_pop($this->stack);
    }
}
