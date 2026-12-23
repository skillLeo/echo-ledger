<?php

declare(strict_types=1);

namespace App\Services\Titles;

use App\Enums\SourceApp;
use App\Models\CaptureSession;
use App\Services\ConsoleUploads;

/**
 * Titles nobody chose (since v1.6, P5.3): empty, the app's own name for an untitled recording ("Voice note", "WhatsApp
 * call"), "Imported file", or the name a phone or recorder gave the file ("PTT-20261108-WA0012", "WhatsApp Audio
 * 2026-11-08 at 10.15.32 PM", "Voice 001", "New Recording 3"). Such a title is replaced by an automatic one; any other
 * title was set by a person and is never replaced.
 */
final class GenericTitles
{
    /** What apps put where a caller's name goes when they do not know it (since 2.0.0-k): no name at all. */
    private const NO_NAMES = ['unknown', 'unknown caller', 'unknown number', 'private', 'private number', 'no caller id',
        'caller', 'contact', 'user', 'whatsapp user', 'call', 'incoming call', 'outgoing call', 'missed call'];

    /** Names that say nothing about the recording, besides each app's fallback title. */
    private const NAMES = ['imported file', 'recovered recording', 'untitled', 'untitled recording', 'new recording', 'audio', 'voice message', 'voice recording'];

    /** File names phones and recorders give a recording (the console and the apps turn `_` into spaces). */
    private const PATTERNS = [
        '/^(ptt|aud)-\d{8}-wa\d{2,}$/',
        '/^whatsapp (audio|ptt|voice note|voice message) \d{4}-\d{2}-\d{2} at \d{1,2}[.:]\d{2}[.:]\d{2}( ?[ap]\.?m\.?)?( \(\d+\))?$/',
        '/^(voice|recording|new recording|audio|voice note|call recording) ?\d{1,4}$/',
    ];

    /**
     * Whether a caller "name" names nobody (since 2.0.0-k, docs/API.md "Title from the person"): empty, an app's label
     * ("WhatsApp", "WhatsApp Business call"), a generic title, or what apps write for an unknown caller.
     */
    public static function namesNobody(?string $name): bool
    {
        $name = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $name)));
        if ($name === '' || in_array($name, self::NO_NAMES, true) || self::is($name)) {
            return true;
        }
        foreach (SourceApp::cases() as $app) {
            $label = mb_strtolower($app->getLabel());
            if ($name === $label || $name === $label.' call' || $name === $label.' audio call' || $name === $label.' video call') {
                return true;
            }
        }

        return false;
    }

    /**
     * The exact generic titles, lower case, for SQL (TitleSql): the file-name patterns cannot be written there, so a
     * recording titled like a phone's file name sorts by that name until it is renamed.
     *
     * @return list<string>
     */
    public static function exactNames(): array
    {
        return array_values(array_unique([...self::NAMES, ...self::fallbacks()]));
    }

    /**
     * Every exact "name" that names nobody, lower case, for SQL (TitleSql), as namesNobody() decides for one name.
     *
     * @return list<string>
     */
    public static function exactNobodies(): array
    {
        $labels = [];
        foreach (SourceApp::cases() as $app) {
            $label = mb_strtolower($app->getLabel());
            array_push($labels, $label, $label.' call', $label.' audio call', $label.' video call');
        }

        return array_values(array_unique([...self::NO_NAMES, ...self::exactNames(), ...$labels]));
    }

    public static function is(?string $title): bool
    {
        $title = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $title)));
        if ($title === '') {
            return true;
        }
        if (in_array($title, self::NAMES, true) || in_array($title, self::fallbacks(), true)) {
            return true;
        }
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $title) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether [$title] is still the name of the file it was imported as (since 2.0.0-ah, LIST-07): the name itself (the
     * apps send the name without its extension as the title), or the title the console makes of it.
     */
    public static function isFileName(?string $title, ?string $fileName): bool
    {
        $title = trim((string) $title);
        $fileName = trim((string) $fileName);

        return $title !== '' && $fileName !== '' && ($title === $fileName || $title === ConsoleUploads::titleFromFileName($fileName));
    }

    /** @return list<string> every app's title for an untitled recording, lower case, in English as titles are stored */
    private static function fallbacks(): array
    {
        static $fallbacks = null;

        return $fallbacks ??= array_values(array_unique(array_map(
            fn (SourceApp $app): string => mb_strtolower(CaptureSession::fallbackTitleFor($app, 'en')),
            SourceApp::cases(),
        )));
    }
}
