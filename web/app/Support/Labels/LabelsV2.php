<?php

declare(strict_types=1);

namespace App\Support\Labels;

use App\Filament\Support\ConsoleV2;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Lists\LabelLists;
use App\Services\Workspaces\CurrentWorkspace;

/**
 * The console's labels behind the interface flag labels_v2 (contract 2.0.0-ce, docs/API.md "Labels v2"): the sidebar's
 * Labels with their colour, menu and order, the label editor, Delete with Undo, and Settings › Labels. They are drawn
 * in the new design (resources/css/v2/console.css), so the classic console keeps its labels as they are. Off: the
 * console's labels as before 2.0.0-ce, unchanged.
 */
final class LabelsV2
{
    /** The flag's name, as `ui_flags` gives it. */
    public const FLAG = InterfaceFlags::LABELS_V2;

    /** The longest new name while the flag is on (names made before keep their length), as the server holds it. */
    public const MAX_NAME = LabelLists::MAX_NAME_V2;

    /** How long Undo is offered after a delete, in seconds (LABELS.md LB4; the server keeps it for a minute). */
    public const UNDO_SECONDS = 6;

    /** Whether the flag is on for the person signed in, in the workspace they are in, and the new design is theirs. */
    public static function on(?User $user = null): bool
    {
        $user ??= auth()->user();
        if (! $user instanceof User) {
            return false;
        }
        $workspace = CurrentWorkspace::id();

        return ConsoleV2::any() && app(InterfaceFlags::class)->active(self::FLAG, $user, $workspace !== null ? (int) $workspace : null);
    }
}
