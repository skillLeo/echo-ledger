<?php

declare(strict_types=1);

namespace App\Stt;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * How Soniox's real-time key reaches Soniox (MA-01, API 2.0.0-ck). From 15 January 2027 Soniox refuses a live
 * connection that sends its key only inside the first message (`api_key`, a 401 error frame once the socket opens): the
 * key must go with the connection, as `Authorization: Bearer <key>` or in the WebSocket protocols list
 * (docs.soniox.com/guides/authentication/migrate-websocket-authentication). Apps that do so list ON_CONNECT in
 * `protocols` of `POST /api/stt/token` and `POST /api/live-translate/token`; apps before them put the key in the first
 * message, which works only until the cutoff (config echoledger.soniox_key_in_message_until).
 */
final class SonioxKey
{
    /** The `protocols` value of an app that sends Soniox's key with the connection, never in a message. */
    public const ON_CONNECT = 'soniox_rt_header';

    /**
     * When config names no moment: Soniox names a day and no time zone, and 15 January begins at 14 January, 10:00 UTC
     * (UTC+14). Earlier than Soniox costs older apps Live Translate only, in proper words; later would give them keys
     * that are refused once the stream opens.
     */
    public const DEFAULT_CUTOFF = '2027-01-14T10:00:00Z';

    /** A whole moment: date, time and time zone. `now`, a year or a day alone would be read as some other time. */
    private const MOMENT = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(Z|[+-]\d{2}:\d{2})$/D';

    /** Whether the app sends Soniox's key with the connection: ON_CONNECT is in its `protocols`. */
    public static function sentWithConnection(mixed $protocols): bool
    {
        return is_array($protocols) && in_array(self::ON_CONNECT, $protocols, true);
    }

    /** When a key sent only in the first message stops working (config, else DEFAULT_CUTOFF; also when config can't be read). */
    public static function cutoff(): CarbonImmutable
    {
        $configured = config('echoledger.soniox_key_in_message_until');
        if (is_string($configured) && $configured !== '') {
            try {
                if (preg_match(self::MOMENT, $configured) === 1) {
                    return CarbonImmutable::parse($configured);
                }
            } catch (Throwable) {
                // No such day or hour: said below.
            }
            Log::warning('A cutoff in the configuration is not a date with a time and a time zone; the default is used', ['config' => 'echoledger.soniox_key_in_message_until']);
        }

        return CarbonImmutable::parse(self::DEFAULT_CUTOFF);
    }

    /** Whether a key in the first message still opens a stream at [$at] (now when null): before the cutoff only. */
    public static function inMessageWorks(?DateTimeInterface $at = null): bool
    {
        return CarbonImmutable::instance($at ?? now())->lessThan(self::cutoff());
    }
}
