<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum TranscriptKind: string implements HasLabel
{
    case Live = 'live';
    case Final = 'final';
    /** A second engine's version kept for comparison (since v1.1); `Use this version` swaps it with the final one. */
    case Alternate = 'alternate';
    /** One engine's run in a comparison (Compare engines, since v1.1.2): never shown as the recording's transcript. */
    case Trial = 'trial';
    /**
     * The transcript a finished Improve replaced (since 2.1, RTX-01): kept for 30 days (`meta.kept_until`) as a version
     * the person can switch back to, then removed (transcripts:prune-versions).
     */
    case Previous = 'previous';

    public function getLabel(): string
    {
        return match ($this) {
            self::Live => 'Live captions',
            self::Final => 'Final transcript',
            self::Alternate => 'Second version',
            self::Trial => 'Comparison run',
            self::Previous => 'Earlier version',
        };
    }
}
