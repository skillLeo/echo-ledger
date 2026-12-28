<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\SettingsRepository;
use App\Services\Workspaces\ChangeSwitch;
use App\Stt\SonioxFirst;
use Illuminate\Support\Carbon;

/**
 * What the Privacy Policy says about live captions that Soniox hears first (resources/views/legal/privacy.blade.php). It
 * reads the switches of App\Stt\SonioxFirst themselves: the page says it from the moment one of them is on for anybody, our
 * test account included, and not one minute later.
 */
final class SonioxFirstOnSite
{
    private const NAMES = ['ur' => 'Urdu', 'ar' => 'Arabic'];

    /** The setting that holds the day of changedOn(). */
    private const CHANGED_ON = 'privacy.soniox_first_changed_on';

    /** The languages whose live captions can go to Soniox first, in words: "Arabic", "Urdu or Arabic"; empty: none. */
    public static function languages(): string
    {
        $settings = app(SettingsRepository::class);
        $on = array_filter(SonioxFirst::SWITCHES, static fn (string $switch): bool => ChangeSwitch::choice($settings->get($switch)) !== ChangeSwitch::OFF);

        return implode(' or ', array_intersect_key(self::NAMES, $on));
    }

    /**
     * The sentences behind "to Soniox when AssemblyAI is busy", with a space in front; empty when no language goes there
     * first. The United States: that is where SonioxFallback::WS_URL stands.
     */
    public static function sentence(): string
    {
        $languages = self::languages();
        $them = str_contains($languages, ' or ') ? 'them' : $languages;

        return $languages === '' ? '' : " When you choose {$languages} as the spoken language, live captions can go to Soniox first, because it hears {$them} better, "
            .'and to AssemblyAI when Soniox is busy or down. Soniox hears them on servers in the United States.';
    }

    /** The last day on which the page began or stopped to say it, for the day of the page's last change; null: never. */
    public static function changedOn(): ?Carbon
    {
        $day = app(SettingsRepository::class)->get(self::CHANGED_ON);

        return is_string($day) ? Carbon::parse($day) : null;
    }

    /** Keeps today as that day when a save of the switches made the page say something else than [$before] (languages()). */
    public static function remember(string $before): void
    {
        if (self::languages() !== $before) {
            app(SettingsRepository::class)->set(self::CHANGED_ON, today()->toDateString());
        }
    }
}
