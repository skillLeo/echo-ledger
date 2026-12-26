<?php

declare(strict_types=1);

namespace App\Services\Madad\Sending;

/** The sentences of "Send" in the three languages of a page (resources/views/madad/send/words.php). */
final class SendWords
{
    public const LANGUAGES = ['en', 'ar', 'ur'];

    /** @var array<string, array<string, string>>|null */
    private static ?array $all = null;

    /** @param  array<string, string>  $with  the values of its `:names` */
    public static function say(string $language, string $key, array $with = []): string
    {
        self::$all ??= require resource_path('views/madad/send/words.php');
        $words = (self::$all[$language] ?? self::$all['en'])[$key];

        return $with === [] ? $words : strtr($words, array_combine(array_map(static fn (string $name): string => ':'.$name, array_keys($with)), array_values($with)));
    }

    /** [$text] with nothing in it that a mail program turns into a link by itself: a sign nobody sees stands after each dot inside a word. */
    public static function unlinked(string $text): string
    {
        return (string) preg_replace('/(?<=[\p{L}\p{N}-])[.\x{3002}\x{FF0E}\x{FF61}](?=[\p{L}\p{N}])/u', "$0\u{200C}", $text);
    }

    public static function isRightToLeft(string $language): bool
    {
        return $language !== 'en';
    }
}
