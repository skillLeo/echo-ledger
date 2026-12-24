<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Exceptions\ApiError;
use App\Services\SettingsRepository;

/**
 * Admin › Settings › Storage › Monthly limit › Turn off now (since launch, 2.3; docs/runbooks/AI_SPEND_SWITCHES.md): the paid features
 * an admin can stop at once, whatever the budget says, where no switch of their own existed. Each is asked when a new
 * paid action starts, as AiPause is: what is already on its way finishes. The others have their own: the Call Assistant
 * (the live_assist flag), screen help (ca_screen_help), live captions (Live caption channels: Off) and screen
 * descriptions (Describe screens).
 */
final class AiOff
{
    public const SETTING = 'ai.off';

    /** `403 turned_off` (contract 2.0.0-bv): the admin turned this feature off for now; `feature` says which. */
    public const CODE = 'turned_off';

    /** Final transcripts (uploads, retries, re-transcribes, voice notes) and the second engine's checks. */
    public const TRANSCRIPTION = 'transcription';

    public const DICTATION = 'dictation';

    public const LIVE_TRANSLATE = 'live_translate';

    /** Project AI: Ask, notes, the brief, memory, suggested fixes and reading PDFs. */
    public const PROJECT_AI = 'project_ai';

    public const VIEWS = 'views';

    public const TITLES = 'titles';

    /** Each feature: its line on the admin page, and what people see while it is off (titles say nothing). */
    public const FEATURES = [
        self::TRANSCRIPTION => ['Transcription: final transcripts, retries, voice notes and the second engine', 'Transcription is turned off for now. Your audio is safe: try again later.'],
        self::DICTATION => ['Dictation', 'Dictation is turned off for now. Try again later.'],
        self::LIVE_TRANSLATE => ['Live Translate', 'Live Translate is turned off for now. Try again later.'],
        self::PROJECT_AI => ['Project AI: Ask, notes, briefs, memory, suggested fixes and reading PDFs', 'AI is turned off for now. Try again later.'],
        self::VIEWS => ['Views: Roman Urdu, translations and the other views', 'Views are turned off for now. Try again later.'],
        self::TITLES => ['Automatic titles (a recording keeps its first words)', null],
    ];

    /** Whether the admin turned [$feature] off. */
    public static function is(string $feature): bool
    {
        return in_array($feature, self::off(), true);
    }

    /**
     * The features turned off now, known ones only.
     *
     * @return list<string>
     */
    public static function off(): array
    {
        $value = app(SettingsRepository::class)->get(self::SETTING, []);

        return array_values(array_intersect(array_keys(self::FEATURES), is_array($value) ? $value : []));
    }

    /** What people see while [$feature] is off, in their language. */
    public static function message(string $feature): string
    {
        return __((string) (self::FEATURES[$feature][1] ?? 'This is turned off for now. Try again later.'));
    }

    /** Refuses a new paid action of [$feature] while it is off: `403 turned_off`. */
    public static function refuse(string $feature): void
    {
        if (self::is($feature)) {
            throw new ApiError(403, self::CODE, self::message($feature), ['feature' => $feature]);
        }
    }
}
