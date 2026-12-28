<?php

declare(strict_types=1);

namespace App\Services\Workspaces;

use App\Services\SettingsRepository;

/**
 * A change of what people read or hear starts with our own test account and reaches customers after that. Each such change is
 * one setting with three values, off until somebody chooses: off, the test account only (`workspaces.is_test`), everyone.
 *
 * A new change needs an entry in CHANGES (its row under Settings → Vocabulary comes from there), its OFF in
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

    /** @var array<string, array{0: string, 1: string}> setting => [the name of its row, what it does] */
    public const CHANGES = [
        self::RIYALS => [
            'Write “riyals” where an engine wrote “reals”',
            'Only in new finished English transcripts and only right after a number: “7,500 reals” becomes “7,500 riyals”. The recording’s page shows what the engine wrote. A call about Oman gets “rials”, a call about Brazil stays as it is. Keyterms that are only a currency are then not given to an engine.',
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
