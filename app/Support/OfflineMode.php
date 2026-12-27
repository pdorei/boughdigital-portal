<?php

namespace App\Support;

use GuzzleHttp\Promise\Create;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

/**
 * For browser tests and work without a network: with PORTAL_OFFLINE=true the portal reaches nothing but this computer.
 * No key, connection or setting changes that. PHPUnit has its own guard in tests/TestCase.php.
 */
final class OfflineMode
{
    private const HERE = ['127.0.0.1', 'localhost', '[::1]'];

    public static function apply(): void
    {
        if (! config('portal.offline')) {
            return;
        }
        config([...config('portal.staging_overrides'), 'mail.default' => 'array', 'filesystems.disks.s3.http_handler' => self::refuseStorage(...)]);
        Http::globalRequestMiddleware(function (RequestInterface $request): RequestInterface {
            if (! in_array($request->getUri()->getHost(), self::HERE, true)) {
                throw new ConnectionException('This copy of the portal works offline. Nothing was sent to '.$request->getUri()->getHost().'.');
            }

            return $request;
        });
    }

    /** The storage client of Amazon does not use Laravel's HTTP client. */
    public static function refuseStorage(RequestInterface $request): mixed
    {
        return Create::rejectionFor(['exception' => new ConnectionException('This copy of the portal works offline. Nothing was sent to '.$request->getUri()->getHost().'.'), 'connection_error' => false]);
    }
}
