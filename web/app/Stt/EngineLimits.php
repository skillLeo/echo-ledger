<?php

declare(strict_types=1);

namespace App\Stt;

use App\Models\CaptureSession;
use App\Services\Workspaces\PlanLimits;
use Illuminate\Http\Client\ConnectionException;

/**
 * How long an engine may take for a finished recording, from the length of its sound (config/engine_limits.php). One that
 * takes the sound and never answers held a recording for ten minutes, and two such pieces for most of an hour, because the
 * job was killed; every other recording waited behind it.
 */
final class EngineLimits
{
    /** Seconds for an answer with the text of [$audioSeconds] of sound; the most when the length is not known. */
    public static function answerSeconds(float $audioSeconds): float
    {
        $most = self::number('answer.most_seconds');

        return $audioSeconds <= 0 ? $most : min($most, round(self::number('answer.base_seconds') + $audioSeconds * self::number('answer.per_audio_second'), 1));
    }

    /**
     * Seconds for sending a file of [$bytes]: what a line carries is bytes, not minutes; the most when the size is not known.
     * [$files] files of one recording, sent one after the other, share what the job has time for.
     */
    public static function sendSeconds(int $bytes, int $files = 1): float
    {
        $most = self::number('send.most_seconds') / max(1, $files);

        return $bytes <= 0 ? $most : min($most, round(self::number('send.base_seconds') + $bytes / max(1.0, self::number('send.bytes_per_second')), 1));
    }

    /** Minutes after which a job for a recording of [$audioMs] that is still not done has failed; the most when the length is not known. */
    public static function finishMinutes(int $audioMs): int
    {
        return self::minutes('finish', $audioMs);
    }

    /** Minutes for all runs of one long recording of [$audioMs] together (App\Stt\Exceptions\RunIsFull). */
    public static function wholeMinutes(int $audioMs): int
    {
        return self::minutes('whole', $audioMs);
    }

    /**
     * Milliseconds of sound in [$session] for the limits above: 0, which gives the most time, when neither the session nor a
     * file says it. The least its files can play (PlanLimits::shortestMs) is far below what a call of hours really lasts.
     */
    public static function soundMs(CaptureSession $session): int
    {
        $told = (int) $session->duration_ms > 0 || $session->recordings()->where('duration_ms', '>', 0)->exists();

        return $told ? PlanLimits::recordingMs($session) : 0;
    }

    public static function connectSeconds(): int
    {
        return (int) self::number('connect_seconds');
    }

    /** Whether a run that began [$ranSeconds] ago has no room for one more request of up to [$nextSeconds]. */
    public static function runIsFull(float $ranSeconds, float $nextSeconds): bool
    {
        return $ranSeconds + $nextSeconds > self::number('run_seconds');
    }

    /** Whether [$e] is a time limit that ran out (curl's error 28), not a refused or broken connection. */
    public static function ranOut(ConnectionException $e): bool
    {
        return preg_match('/\bcURL error 28\b/', $e->getMessage()) === 1;
    }

    /**
     * Whether the time limit [$e] ran out before there was a connection (no address, no line, no TLS), so the engine never got
     * the sound: curl says error 28 for that too. Any other wording counts as an engine that hung.
     */
    public static function neverConnected(ConnectionException $e): bool
    {
        return self::ranOut($e) && preg_match('/Resolving time|Failed to connect|Connection time|SSL connection time/i', $e->getMessage()) === 1;
    }

    private static function minutes(string $limit, int $audioMs): int
    {
        $most = (int) self::number($limit.'.most_minutes');

        return $audioMs <= 0 ? $most : min($most, (int) ceil(self::number($limit.'.base_minutes') + $audioMs / 60_000 * self::number($limit.'.per_audio_minute')));
    }

    /**
     * As configured. A number that is not there is the one in config/engine_limits.php: a config cached before this file
     * existed has none, and curl reads a limit of 0 as no limit at all.
     */
    private static function number(string $key): float
    {
        $value = config('engine_limits.'.$key);
        $rate = str_contains($key, 'per_audio');

        return is_numeric($value) && ($rate ? $value >= 0 : $value > 0) ? (float) $value : (float) data_get(require base_path('config/engine_limits.php'), $key);
    }
}
