<?php

declare(strict_types=1);

namespace App\Services\Madad\Checking;

/** The words of "What now?" and "Check" (views/madad/check/words.php), in the three languages of a page. */
final class CheckWords
{
    public const LANGUAGES = ['en', 'ar', 'ur'];

    /** @param  array<string, string>  $with  what stands for `:name` in the sentence */
    public static function say(string $language, string $key, array $with = []): string
    {
        static $words = null;
        $words ??= require resource_path('views/madad/check/words.php');
        $says = $words[$language][$key] ?? $words['en'][$key];

        return $with === [] ? $says : strtr($says, array_combine(array_map(static fn (string $name): string => ':'.$name, array_keys($with)), array_values($with)));
    }

    /** One of three: a language of a page, or English. */
    public static function language(?string $asked): string
    {
        $asked = strtolower(substr((string) $asked, 0, 2));

        return in_array($asked, self::LANGUAGES, true) ? $asked : 'en';
    }

    public static function isRightToLeft(string $language): bool
    {
        return $language !== 'en';
    }
}
