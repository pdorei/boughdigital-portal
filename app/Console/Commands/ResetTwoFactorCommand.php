<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Auth\TwoFactorService;
use Illuminate\Console\Command;

/** For a Super Admin who lost both phone and recovery codes. Whoever can run this already controls the server. */
class ResetTwoFactorCommand extends Command
{
    protected $signature = 'portal:two-factor-reset {email} {--force : do not ask}';

    protected $description = 'Remove two-factor sign-in from one account so it can be set up again';

    public function handle(TwoFactorService $twoFactor): int
    {
        $user = User::query()->where('email', mb_strtolower(trim((string) $this->argument('email'))))->first();
        if (! $user || ! $twoFactor->isEnabled($user)) {
            $this->components->error('No account with that email has two-factor sign-in.');

            return self::FAILURE;
        }
        if (! $this->option('force') && ! $this->confirm("Remove two-factor sign-in from $user->email?")) {
            return self::FAILURE;
        }
        $twoFactor->reset($user);
        $this->components->info('Removed. The password still works, and an Admin must set two-factor up again at the next sign-in.');

        return self::SUCCESS;
    }
}
