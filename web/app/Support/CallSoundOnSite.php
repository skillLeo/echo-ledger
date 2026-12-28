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

    public static function shown(): bool
    {
        return self::given() !== [];
    }

    /** The day the page began to say it (the switch that was given first), for the day of the page's last change. */
    public static function since(): ?Carbon
    {
        return collect(self::given())->map(fn (InterfaceFlag $rule): ?Carbon => $rule->updated_at)->filter()->min();
    }

    /** Whether the sound goes to AssemblyAI's servers in Europe: the one setting that says it for all our sound there. */
    public static function inEurope(): bool
    {
        return AssemblyAiDriver::region(app(SettingsRepository::class)) === AssemblyAiDriver::EUROPE;
    }

    /** Whether AssemblyAI neither keeps the sound nor learns from it (config/madad.php, MX-74). */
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
