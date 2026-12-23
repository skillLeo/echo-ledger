<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\SourceDevice;
use App\Models\Device;

/**
 * How long the apps' signed audio and screen links last. The phone asks for a fresh link each time one runs out, so it
 * gets the short time (`playback_url_minutes`, 10), as does the connector. The desktop asks only once per open
 * recording, so a desktop app keeps `desktop_media_link_minutes` (30) until a desktop release asks on every expiry;
 * then that setting comes down to the short time.
 */
final class MediaLinks
{
    public static function minutes(mixed $asker): int
    {
        $short = (int) config('echoledger.playback_url_minutes', 10);

        return $asker instanceof Device && $asker->platform->sourceDevice() === SourceDevice::Desktop
            ? max($short, (int) config('echoledger.desktop_media_link_minutes', 30))
            : $short;
    }
}
