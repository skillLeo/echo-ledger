<?php

declare(strict_types=1);

namespace App\Services\Madad\Papers;

use Illuminate\Http\Request;

/** In which language somebody without an account reads: the one they asked for, else their browser's, else the first one. */
final class PaperLanguage
{
    /** @param  non-empty-list<string>  $all */
    public static function of(Request $request, array $all): string
    {
        $asked = $request->input('lang');
        $wanted = [is_string($asked) ? $asked : '', ...array_map(static fn (string $one): string => strtolower(substr($one, 0, 2)), $request->getLanguages())];

        return array_values(array_intersect($wanted, $all))[0] ?? $all[0];
    }
}
