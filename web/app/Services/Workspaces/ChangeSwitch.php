<?php

declare(strict_types=1);

namespace App\Services\Workspaces;

use App\Services\SettingsRepository;

/**
 * A change of what people read or hear starts with our own test account and reaches customers after that. Each such change is
 * one setting with three values, off until somebody chooses: off, the test account only (`workspaces.is_test`), everyone.
 *
 * A new change needs an entry in CHANGES (its row on the Settings page comes from there: under Vocabulary, or with the live
 * engines when it is one of LIVE), its OFF in
 * SettingsRepository::DEFAULTS, and asks on() where the two ways differ. Never in a settings file (SettingsTransfer): an old file would open it for customers.
 */
final class ChangeSwitch
{
    public const OFF = 'off';

    public const TEST = 'test';

    public const EVERYONE = 'everyone';

    public const CHOICES = [self::OFF => 'Off', self::TEST => 'Our test account only', self::EVERYONE => 'Everyone'];

    /** "7,500 reals" is written "7,500 riyals", and no engine is given a word that is only a currency (App\Services\RiyalWords). */
    public const RIYALS = 'changes.riyals';

    /** Live captions of a person who chose Urdu are heard by Soniox first (App\Stt\SonioxFirst). */
    public const LIVE_URDU = 'changes.live_urdu_soniox';

    /** The same for Arabic. */
    public const LIVE_ARABIC = 'changes.live_arabic_soniox';

    /** The changes of who hears live captions: their rows stand together, with one way back for all of them. */
    public const LIVE = [self::LIVE_URDU, self::LIVE_ARABIC];

    /** @var array<string, array{0: string, 1: string}> setting => [the name of its row, what it does] */
    public const CHANGES = [
        self::RIYALS => [
            'Write “riyals” where an engine wrote “reals”',
            'Only in new finished English transcripts and only right after a number: “7,500 reals” becomes “7,500 riyals”. The recording’s page shows what the engine wrote. A call about Oman gets “rials”, a call about Brazil stays as it is. Keyterms that are only a currency are then not given to an engine.',
        ],
        self::LIVE_URDU => [
            'Urdu chosen: Soniox hears live captions first',
            'Real people read 180 sentences: 8.7 of 100 words wrong with Soniox, 12.2 with AssemblyAI. Wrong or missing numbers: 20 with Soniox, 21 with AssemblyAI, of 103, so numbers get no better. The Privacy Policy says it by itself while this is on.',
        ],
        self::LIVE_ARABIC => [
            'Arabic chosen: Soniox hears live captions first',
            'Real people read 200 sentences: 3.3 of 100 words wrong with Soniox, 9.0 with AssemblyAI. Wrong or missing numbers: 8 with Soniox, 12 with AssemblyAI, of 110. All of them read written Arabic; nobody from the Gulf was heard yet. Soniox writes a number as it is spoken, “5 and 70,000”: the captions show 75,000 where it can hardly be anything else (computer voices, 532 numbers: 23 wrong this way, 40 without it, 22 with AssemblyAI). The Privacy Policy says it by itself while this is on.',
        ],
    ];

    /** Whether [$change] is on for this workspace. Without a workspace only when it is on for everyone. */
    public static function on(string $change, ?int $workspaceId): bool
    {
        return match (self::choice(app(SettingsRepository::class)->get($change))) {
            self::EVERYONE => true,
            self::TEST => TestWorkspaces::has($workspaceId),
            default => false,
        };
    }

    /** One of CHOICES; anything else that is stored counts as off. */
    public static function choice(mixed $stored): string
    {
        return is_string($stored) && isset(self::CHOICES[$stored]) ? $stored : self::OFF;
    }

    /** The name of the setting's field on the Settings page. */
    public static function field(string $change): string
    {
        return str_replace('.', '_', $change);
    }
}
