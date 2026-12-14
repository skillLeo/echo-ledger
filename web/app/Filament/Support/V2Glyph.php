<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;

/**
 * One of the console's own glyphs (resources/views/components/el/v2/icon.blade.php) for a Filament action's icon, where
 * Heroicons has none: the pin and its slashed form, the slashed star, infinity and its slashed form (PIN-01: an on/off
 * action draws what a press does).
 */
final class V2Glyph
{
    public static function html(string $name): HtmlString
    {
        return new HtmlString(Blade::render('<x-el.v2.icon :name="$name" />', ['name' => $name]));
    }
}
