<?php

declare(strict_types=1);

namespace App\Services\Madad\Sending;

use App\Services\Madad\Agreed\Kind;

/** The sentences of "Send" in the three languages of a page (resources/views/madad/send/words.php, and words-sign.php for an agreement to sign). */
final class SendWords
{
    public const LANGUAGES = ['en', 'ar', 'ur'];

    /** @var array<string, array<string, string>>|null */
    private static ?array $all = null;

    /** @param  array<string, string>  $with  the values of its `:names` */
    public static function say(string $language, string $key, array $with = []): string
    {
        $all = self::all();
        $words = ($all[$language] ?? $all['en'])[$key];

        return $with === [] ? $words : strtr($words, array_combine(array_map(static fn (string $name): string => ':'.$name, array_keys($with)), array_values($with)));
    }

    /** The word [$key] for a page of this kind: an agreement is signed, and has words of its own where that makes a difference. */
    public static function of(Kind $kind, string $key): string
    {
        return $kind === Kind::Agreement && isset(self::all()['en'][$key.'_sign']) ? $key.'_sign' : $key;
    }

    /** @return array<string, array<string, string>> */
    private static function all(): array
    {
        return self::$all ??= array_merge_recursive(require resource_path('views/madad/send/words.php'), require resource_path('views/madad/send/words-sign.php'));
    }

    /**
     * [$text] with nothing in it that a mail program turns into a link by itself: a space stands after each dot that a word follows.
     * A sign nobody sees is not enough, as a browser takes it out of an address again. 3.5 stays 3.5.
     */
    public static function unlinked(string $text): string
    {
        $dot = '[.\x{3002}\x{FF0E}\x{FF61}\x{FE52}\x{2024}]';

        // The address of a computer too: four short numbers or more. A price or a day has three at most and stays as it is written.
        $text = (string) preg_replace_callback("/(?<!\d)\d{1,3}(?:{$dot}\d{1,3}){3,}(?!\d)/u", static fn (array $numbers): string => (string) preg_replace("/{$dot}/u", '$0 ', $numbers[0]), str_replace('://', ': ', $text));

        return (string) preg_replace("/(?:(?<!\d){$dot}|{$dot}(?!\d))(?=[^\s\p{P}])/u", '$0 ', $text);
    }

    public static function isRightToLeft(string $language): bool
    {
        return $language !== 'en';
    }
}
