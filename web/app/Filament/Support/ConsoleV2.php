<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\User;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;

/**
 * The v2.0 console (docs/v2/DESIGN_SYSTEM.md, IA.md) for the person signed in, decided once a request: the new frame
 * (ui_v2.shell: the five-module sidebar, the top bar, the bottom bar, the design values from tokens/ and the console
 * language) and the new Library and recording page (ui_v2.library). With both off the console is exactly as before
 * (tests/Feature/V2/ClassicGoldenTest.php). A person's "Switch back to classic" turns both off.
 */
final class ConsoleV2
{
    /** The console languages under ui_v2.shell, in the words each speaker reads. */
    public const LANGUAGES = ['en' => 'English', 'ur' => 'اردو'];

    /** The new frame, for the person signed in to the customer console. */
    public static function shell(): bool
    {
        return self::flag('ui_v2.shell');
    }

    /** The new Library and recording page. */
    public static function library(): bool
    {
        return self::flag('ui_v2.library');
    }

    /**
     * The three levels of navigation (docs/PLAN_NAV_3_LEVELS.md): the rail, the place's panel and the page's tabs, in
     * place of the sidebar, with the new frame and the new Library together (NavFrame).
     */
    public static function frame(): bool
    {
        return self::shell() && self::library();
    }

    /**
     * Since 2.0.0-cj (projects_v2, PROJECTS_REDESIGN): the redesigned Projects: the panel's projects with each one's
     * newest items, All projects as cards, a project's page with Overview and Settings, and the simpler New project
     * dialog. Only in the three-level frame; off, Projects is as before.
     */
    public static function projectsV2(): bool
    {
        return self::frame() && self::flag(InterfaceFlags::PROJECTS_V2);
    }

    /** The admin panel on the design values (ui_v2.admin), for the member of staff signed in to it. */
    public static function admin(): bool
    {
        $user = auth()->user();

        return $user instanceof User && Filament::getCurrentPanel()?->getId() === 'admin' && app(InterfaceFlags::class)->active('ui_v2.admin', $user);
    }

    /**
     * UX-07 and UX-18 (v21_zoom): the account menu's Zoom row. On the web the browser zooms the page (its own keys, which
     * move every menu and the layout's breakpoints with it); a page can't set that zoom, so the row gives the keys.
     */
    public static function zoom(): bool
    {
        return self::shell() && self::flag('v21_zoom');
    }

    /**
     * UX-02 (v21_panel_flyout): the panel docked from 1200 px (240 wide), a flyout over the page with a scrim from 760 to
     * 1199 px (the rail stays there) unless pinned, ⊟ at the start of the top bar while it is hidden, and ⌃⌘S. Off, the
     * frame is as before.
     */
    public static function panelFlyout(): bool
    {
        return self::frame() && self::flag('v21_panel_flyout');
    }

    /**
     * Since 2.0.0-cf (row_menu_v2, ROW_MENU.md): the Library's rows like a chat app's: no hover buttons or box, one arrow
     * under the time opening the row's menu (also a right-click, Shift+F10 or the Menu key), every menu kept 8 px inside
     * the window, the row's state drawn on it, and selection mode. Only with the new Library; off, the rows are as before.
     */
    public static function rowMenu(): bool
    {
        return self::library() && self::flag(InterfaceFlags::ROW_MENU_V2);
    }

    /** Whether any of the console's v2.0 parts is on: the design values load then. */
    public static function any(): bool
    {
        return self::shell() || self::library();
    }

    /** The console language under the new frame ('en' without it). */
    public static function language(): string
    {
        if (! self::shell()) {
            return 'en';
        }
        $user = auth()->user();
        $chosen = $user instanceof User && is_array($user->console_preferences['shell'] ?? null) ? ($user->console_preferences['shell']['app_language'] ?? 'en') : 'en';

        return is_string($chosen) && isset(self::LANGUAGES[$chosen]) ? $chosen : 'en';
    }

    /** Whether the console reads right to left. */
    public static function rtl(): bool
    {
        return self::language() === 'ur';
    }

    private static function flag(string $flag): bool
    {
        $user = auth()->user();
        if (! $user instanceof User || Filament::getCurrentPanel()?->getId() !== 'app') {
            return false;
        }

        // Pennant keeps the answer for the rest of the request.
        return app(InterfaceFlags::class)->active($flag, $user);
    }
}
