<?php

namespace App\Support;

use Illuminate\Contracts\Foundation\Application;

/**
 * Keeps a staging copy harmless, whatever its .env says: nothing is sent to a
 * client, nothing is written in an outside account. The list is
 * portal.staging_overrides, so a new service only needs a line there.
 */
final class StagingSafety
{
    public static function apply(Application $app): void
    {
        if (! $app->environment('staging')) {
            return;
        }

        config(config('portal.staging_overrides'));
        if (! self::mailStaysHere()) {
            config(['mail.default' => 'log']);
        }
    }

    /** Sign-in links and password resets are real mail too, so they may only go to a catcher on this server. */
    private static function mailStaysHere(): bool
    {
        $mailer = config('mail.default');

        return in_array($mailer, ['log', 'array'], true)
            || ($mailer === 'smtp' && blank(config('mail.mailers.smtp.url')) && in_array(config('mail.mailers.smtp.host'), config('portal.mail_catchers'), true));
    }
}
