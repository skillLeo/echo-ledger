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
 * own server gets it and AssemblyAI hears every line. It says so from the moment md_ear2_me is on for anybody, a list
 * included, and not one minute later: that switch lets the app send every line (`ears.mode` = all). md_ear2_me alone
 * sends nothing (App\Services\Madad\CallRights), so it goes on before md_ear2 and the page is always the first.
 */
final class CallSoundOnSite
{
    public static function shown(): bool
    {
        $rule = self::rule();

        return $rule !== null && (InterfaceFlags::availabilityOf($rule) !== 'off' || $rule->percent > 0 || ($rule->workspace_ids ?? []) !== [] || ($rule->user_ids ?? []) !== []);
    }

    /** The day the page began to say it, or its switch changed last: the page shows the day of its last change. */
    public static function since(): ?Carbon
    {
        return self::shown() ? self::rule()?->updated_at : null;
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

    private static function rule(): ?InterfaceFlag
    {
        return app(InterfaceFlags::class)->rules()[InterfaceFlags::MD_EAR2_ME] ?? null;
    }
}
