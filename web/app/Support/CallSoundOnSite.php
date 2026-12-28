<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\InterfaceFlag;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Stt\Drivers\AssemblyAiDriver;
use Illuminate\Support\Carbon;

/**
 * What the Privacy Policy says about the sound of a checked call (resources/views/legal/privacy.blade.php): that our
 * own server gets it and AssemblyAI hears every line. It says so from the moment one of the switches that let an app
 * send that sound (App\Services\Madad\CallRights) is on for anybody, a list included, and not one minute later. While
 * md_ear2_me is off, less is sent than the page says, never more.
 */
final class CallSoundOnSite
{
    /** The switches of the rights with which a call's sound leaves the app for our server: ear2, ear2_me and again. */
    public const SWITCHES = [InterfaceFlags::MD_EAR2, InterfaceFlags::MD_EAR2_ME, InterfaceFlags::GT_DOUBT];

    /** The setting that holds the day of changedOn(). */
    private const CHANGED_ON = 'privacy.call_sound_changed_on';

    public static function shown(): bool
    {
        return self::given() !== [];
    }

    /** The last day on which the page began or stopped to say it, for the day of the page's last change; null: never. */
    public static function changedOn(): ?Carbon
    {
        $day = app(SettingsRepository::class)->get(self::CHANGED_ON);

        return is_string($day) ? Carbon::parse($day) : null;
    }

    /** Keeps today as that day when a change of the switches (InterfaceFlags::set()) made the page say more or less than [$before]. */
    public static function remember(bool $before): void
    {
        if (self::shown() !== $before) {
            app(SettingsRepository::class)->set(self::CHANGED_ON, today()->toDateString());
        }
    }

    /** Whether the sound goes to AssemblyAI's servers in Europe: the one setting that says it for all our sound there. */
    public static function inEurope(): bool
    {
        return AssemblyAiDriver::region(app(SettingsRepository::class)) === AssemblyAiDriver::EUROPE;
    }

    /** Whether the part about checked calls says that AssemblyAI may not train with new sound from us (config/madad.php, MX-74). */
    public static function learningOff(): bool
    {
        return config('madad.MX-74.assemblyai_learning_off') === true;
    }

    /** @return list<InterfaceFlag> those of SWITCHES that are on for anybody */
    private static function given(): array
    {
        $rules = array_intersect_key(app(InterfaceFlags::class)->rules(), array_flip(self::SWITCHES));

        return array_values(array_filter($rules, static fn (InterfaceFlag $rule): bool => InterfaceFlags::availabilityOf($rule) !== 'off'
            || $rule->percent > 0 || ($rule->workspace_ids ?? []) !== [] || ($rule->user_ids ?? []) !== []));
    }
}
