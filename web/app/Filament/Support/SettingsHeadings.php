<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Closure;
use Illuminate\Contracts\Support\Htmlable;

/**
 * The heading level of a Settings page's section titles. On a page of its own they are level 2, under the page's
 * title. On a settings group's page (two levels, UX-11) each of the group's pages is a section titled at level 2, so
 * the section titles inside it are level 3 and screen readers read group, page, then section.
 */
final class SettingsHeadings
{
    private static int $level = 2;

    /** The level a section title is drawn at now (2 unless inside a titled part of a group's page). */
    public static function level(): int
    {
        return self::$level;
    }

    /**
     * Draws [$render] with its section titles at [$level], then back to the level before.
     *
     * @param  Closure(): (Htmlable|string|null)  $render
     */
    public static function within(int $level, Closure $render): string
    {
        $before = self::$level;
        self::$level = $level;
        try {
            $html = $render();

            return $html instanceof Htmlable ? $html->toHtml() : (string) $html;
        } finally {
            self::$level = $before;
        }
    }
}
