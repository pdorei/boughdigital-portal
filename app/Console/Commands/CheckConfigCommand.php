<?php

namespace App\Console\Commands;

use App\Services\Messaging\OutboundMail;
use App\Services\Platform\PortalSender;
use App\Services\Security\RowLevelSecurity;
use App\Services\Storage\StorageSettingsService;
use App\Services\Upwork\UpworkDriver;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Checks the settings of a server before a release uses them. It says which
 * setting is wrong and never what it contains.
 */
class CheckConfigCommand extends Command
{
    protected $signature = 'portal:check-config {--before-migration : leave out what the migration is about to fix}';

    protected $description = 'Check the settings of a production or staging server';

    /** @var list<string> */
    private array $errors = [];

    /** @var list<string> */
    private array $warnings = [];

    public function handle(StorageSettingsService $storage): int
    {
        $this->errors = $this->warnings = [];
        $this->portal();
        $this->database();
        $this->background();
        $this->live();
        $this->files($storage);
        $this->outside();
        if (app()->environment('staging')) {
            $this->staging($storage);
        }

        foreach ($this->warnings as $text) {
            $this->components->warn($text);
        }
        foreach ($this->errors as $text) {
            $this->components->error($text);
        }
        if ($this->errors === []) {
            $this->components->info('The settings for '.app()->environment().' are complete.');
        }

        return $this->errors === [] ? self::SUCCESS : self::FAILURE;
    }

    private function portal(): void
    {
        $url = parse_url((string) config('app.url'));
        $key = (string) config('app.key');
        $this->must(app()->environment('production', 'staging'), 'APP_ENV has to be production or staging.');
        $this->must(! config('app.debug'), 'APP_DEBUG is on. Error pages would show settings and code.');
        $this->must(strlen(str_starts_with($key, 'base64:') ? (string) base64_decode(substr($key, 7), true) : $key) === 32, 'APP_KEY is missing or damaged.');
        $this->must(($url['scheme'] ?? '') === 'https', 'APP_URL has to start with https://.');
        $this->must(! in_array($url['host'] ?? '', ['', 'localhost', '127.0.0.1', 'portal.example.com', 'staging.example.com'], true), 'APP_URL is still an example address.');
        $this->must(config('session.secure') === true, 'SESSION_SECURE_COOKIE has to be true.');
        $this->must((bool) config('portal.require_two_factor'), 'PORTAL_REQUIRE_TWO_FACTOR has to be true.');
        $this->should(config('logging.channels.single.level') !== 'debug', 'LOG_LEVEL is debug. Use info or warning.');
        $file = app()->environmentFilePath();
        $this->must(! is_file($file) || (fileperms($file) & 0o007) === 0, 'Every account on this server can read .env. Set its rights to 600.');
    }

    private function database(): void
    {
        $portal = config('database.connections.pgsql');
        $owner = config('database.connections.pgsql_owner');
        $this->must((bool) config('database.rls'), 'DB_RLS is off.');
        $this->must($portal['username'] === config('database.rls_role'), 'DB_USERNAME is not the limited role (DB_RLS_ROLE).');
        $this->must(filled($owner['username']), 'DB_OWNER_USERNAME is missing. Migrations need it.');
        $this->must($owner['username'] !== $portal['username'], 'The portal and the migrations use the same database login.');
        $this->must(blank($owner['password']) || $owner['password'] !== $portal['password'], 'Both database logins have the same password.');

        $this->reach('The database does not accept the login of the portal.', function (): void {
            $problems = RowLevelSecurity::problems(DB::connection());
            if ($this->option('before-migration')) {
                $problems = array_filter($problems, fn (string $text) => ! str_starts_with($text, 'Table '));
            }
            array_push($this->errors, ...array_values($problems));
        });
        if (filled($owner['username'])) {
            $this->reach('The database does not accept the login of the owner.', fn () => DB::connection('pgsql_owner')->scalar('select 1'));
        }
    }

    private function background(): void
    {
        $queue = config('queue.default');
        $cache = config('cache.default');
        $this->must(in_array($queue, ['redis', 'database'], true), 'QUEUE_CONNECTION has to be redis, or database without a worker.');
        $this->must(in_array($cache, ['redis', 'database'], true), 'CACHE_STORE has to be redis or database. Locks need it.');
        $this->should($queue === 'redis' && $cache === 'redis', 'Redis is not used for the queue and the cache, so background work starts within a minute.');
        $this->must(! in_array($queue, ['redis', 'database'], true) || (int) config("queue.connections.$queue.retry_after") > 600, 'The retry time of the queue has to be longer than 600 seconds, or a long job runs twice.');
        if ($queue === 'redis' || $cache === 'redis') {
            $this->should(filled(config('database.redis.default.password')), 'REDIS_PASSWORD is empty.');
            $this->reach('Redis does not answer.', fn () => Redis::connection()->command('ping'));
        }
    }

    private function live(): void
    {
        $settings = config('broadcasting.connections.reverb');
        if (config('broadcasting.default') === 'reverb') {
            $this->must(filled($settings['app_id']) && filled($settings['key']), 'REVERB_APP_ID or REVERB_APP_KEY is missing.');
            $this->must(strlen((string) $settings['secret']) >= 20, 'REVERB_APP_SECRET is missing or shorter than 20 characters.');
            $this->must($settings['public']['scheme'] === 'https', 'REVERB_PUBLIC_SCHEME has to be https.');
            $this->must($settings['public']['host'] === parse_url((string) config('app.url'), PHP_URL_HOST), 'REVERB_PUBLIC_HOST has to be the address of the portal.');
        } else {
            $this->should(false, 'Live updates are off (BROADCAST_CONNECTION).');
        }

        if (filled($url = config('portal.collaboration.url'))) {
            $this->must(str_starts_with($url, 'wss://'), 'COLLABORATION_URL has to start with wss://.');
            $this->must(strlen((string) config('portal.collaboration.secret')) >= 32, 'COLLABORATION_SECRET needs at least 32 characters.');
        } else {
            $this->should(false, 'Writing together is off (COLLABORATION_URL).');
        }
    }

    private function files(StorageSettingsService $storage): void
    {
        $this->must(config('filesystems.default') !== 'public', 'FILESYSTEM_DISK is public. Private files would be open to everyone.');
        $this->must(! config('filesystems.disks.local.serve') && config('filesystems.disks.s3.visibility') === 'private', 'The disks for private files are not private.');
        $this->must(is_writable(storage_path('app')) && is_writable(storage_path('logs')) && is_writable(storage_path('framework')), 'The storage folder cannot be written to.');
        if (rescue($storage->activeDisk(...), 'local', false) === 's3') {
            $this->must(filled($storage->settings()['s3']['bucket'] ?? null), 'S3 is chosen for files, but no bucket is set.');
        } else {
            $this->should(false, 'Files stay on this server. They have to be in the backup.');
        }
    }

    private function outside(): void
    {
        if ($problem = UpworkDriver::problem()) {
            $this->errors[] = $problem;
        }
        if (app()->environment('production')) {
            $this->should(! in_array(config('mail.default'), ['log', 'array'], true), 'MAIL_MAILER sends nothing. Password resets and sign-in links do not arrive.');
            $this->should(! OutboundMail::isLive() || filled(rescue(PortalSender::address(...), config('portal.sender.address'), false)), 'PORTAL_SENDER_ADDRESS is empty and no address is saved under Settings, so commercial email is refused.');
        }
    }

    /** Nothing may be shared with production. */
    private function staging(StorageSettingsService $storage): void
    {
        $used = [
            'host' => parse_url((string) config('app.url'), PHP_URL_HOST),
            'database' => config('database.connections.pgsql.database'),
            'redis_prefix' => config('database.redis.options.prefix'),
            'bucket' => rescue(fn () => $storage->activeDisk() === 's3' ? $storage->settings()['s3']['bucket'] : null, null, false),
        ];
        foreach (config('portal.production_names') as $name => $production) {
            $setting = 'PORTAL_PRODUCTION_'.strtoupper($name);
            if (blank($production)) {
                $this->should($name === 'bucket', "$setting is empty, so it cannot be compared with staging.");
            } else {
                $this->must($used[$name] !== $production, "Staging uses the same $name as production ($setting).");
            }
        }
        $this->must(config('session.cookie') !== 'bough-digital-portal-session', 'SESSION_COOKIE has to differ from production.');
        $this->must(config('horizon.prefix') !== 'bough_digital_portal_horizon:', 'HORIZON_PREFIX has to differ from production.');
        foreach (config('portal.staging_overrides') as $key => $value) {
            $this->must(config($key) === $value, "Staging protection is not active for $key.");
        }
    }

    private function must(bool $ok, string $text): void
    {
        if (! $ok) {
            $this->errors[] = $text;
        }
    }

    private function should(bool $ok, string $text): void
    {
        if (! $ok) {
            $this->warnings[] = $text;
        }
    }

    /** The error of a driver can contain an address or a login, so only our own text is shown. */
    private function reach(string $text, Closure $try): void
    {
        try {
            $try();
        } catch (Throwable) {
            $this->errors[] = $text;
        }
    }
}
