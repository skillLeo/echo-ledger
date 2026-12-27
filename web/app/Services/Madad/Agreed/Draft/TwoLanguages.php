<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\KeyFacts\Doubt;
use App\Services\Madad\KeyFacts\KeyFacts;

/** Both people must read the same prices, days, numbers, and the same "not", "if" and "maybe". */
final class TwoLanguages
{
    /** @return list<string> what is different; empty: nothing */
    public static function differ(string $first, string $firstLang, string $second, string $secondLang): array
    {
        // The last word of یہ قیمت میں شامل نہیں is an answer for the reader, so the "not" is looked for below.
        $different = array_diff(array_map(static fn (Doubt $doubt): string => $doubt->kind, KeyFacts::compare($first, $second, $firstLang, $secondLang)), ['not']);
        foreach (['not' => Said::isNot(...), 'if' => Said::isIf(...), 'maybe' => Said::isMaybe(...), 'about' => Said::isAbout(...)] as $word => $says) {
            if ($says($first, $firstLang) !== $says($second, $secondLang)) {
                $different[] = $word;
            }
        }

        return array_values(array_unique($different));
    }
}
