<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\SettingsRepository;
use App\Stt\Drivers\AssemblyAiDriver;

/**
 * What the Privacy Policy promises about AssemblyAI, and whether the setting keeps it (Settings, Recording, "Data region").
 * The page names one place, the same for everybody, whatever is stored. So the page is changed here first, with its release,
 * and the setting after it; until both agree, Admin warns (Settings) and shows a red line (filament.admin.region-problem).
 */
final class SoundInEurope
{
    /** The company and the place of its servers, in the page's list of processors. */
    public const ON_PAGE = 'AssemblyAI (servers in Europe)';

    /** What somebody reads who chooses another place: what the page says, and what becomes of it. */
    public const PAGE_SAYS = 'Our privacy page says that AssemblyAI processes calls in Europe.';

    public const THEN_WRONG = 'If you go on, that page is wrong until we change it.';

    /** Whether new sound for AssemblyAI goes where the page says. */
    public static function isTrue(): bool
    {
        return AssemblyAiDriver::region(app(SettingsRepository::class)) === AssemblyAiDriver::EUROPE;
    }
}
