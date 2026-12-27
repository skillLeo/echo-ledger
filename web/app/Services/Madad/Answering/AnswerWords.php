<?php

declare(strict_types=1);

namespace App\Services\Madad\Answering;

use App\Services\Madad\Agreed\Kind;

/** The sentences of the owner's answer in the three languages of a page (resources/views/madad/answer/words.php). */
final class AnswerWords
{
    public const LANGUAGES = ['en', 'ar', 'ur'];

    /** @var array<string, array<string, string>>|null */
    private static ?array $all = null;

    /** @param  array<string, string>  $with  the values of its `:names` */
    public static function say(string $language, string $key, array $with = []): string
    {
        self::$all ??= require resource_path('views/madad/answer/words.php');
        $words = (self::$all[$language] ?? self::$all['en'])[$key];

        return $with === [] ? $words : strtr($words, array_combine(array_map(static fn (string $name): string => ':'.$name, array_keys($with)), array_values($with)));
    }

    /** The word [$key] for a page of this kind: an agreement is signed, and has words of its own where that makes a difference. */
    public static function of(Kind $kind, string $key): string
    {
        self::$all ??= require resource_path('views/madad/answer/words.php');

        return $kind === Kind::Agreement && isset(self::$all['en'][$key.'_sign']) ? $key.'_sign' : $key;
    }

    /**
     * The same with a number in it. Each language has its own forms: one, two, 3 to 10, and more.
     *
     * @param  array<string, string>  $with
     */
    public static function count(string $language, string $key, int $count, array $with = []): string
    {
        $form = match (true) {
            $count === 1 => '1',
            $count === 2 => '2',
            $count <= 10 => 'few',
            default => 'many',
        };

        return self::say($language, $key.'_'.$form, ['count' => (string) $count, ...$with]);
    }

    public static function isRightToLeft(string $language): bool
    {
        return $language !== 'en';
    }
}
