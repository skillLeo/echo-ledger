<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Services\AuditLog;
use Filament\Actions\Action;

/**
 * A file staff take out of the admin panel. One with people's addresses in it asks "Confirm it's you" first
 * (ConfirmItsYou::confirm stands in its action), and every file leaves a line in the activity log.
 */
final class StaffDownload
{
    /**
     * [$button] with the window that asks for the code. While this browser's last code counts there is no window: the
     * file comes at once.
     *
     * @template T of Action
     *
     * @param  T  $button
     * @return T
     */
    public static function confirmed(Action $button): Action
    {
        return $button
            ->modalHidden(fn (): bool => ConfirmItsYou::done())
            ->modalDescription(fn (): string => ConfirmItsYou::withLine(__('The file has people\'s names and email addresses in it.')))
            ->modalSubmitActionLabel(__('Download'))
            ->beforeFormFilled(fn () => ConfirmItsYou::sendCode())
            ->schema([ConfirmItsYou::field()]);
    }

    /** A line about [$file]: which one it was, never what stands in it. */
    public static function note(string $file): void
    {
        app(AuditLog::class)->record('staff_download', (int) auth()->id(), null, $file);
    }
}
