<?php

declare(strict_types=1);

namespace App\Services\Madad\Shown;

use InvalidArgumentException;

/**
 * The words of People & projects on the website in one language: resources/madad/words/people.json, which says what the
 * computer says (desktop/src/v2/people/words.ts). They stand in a file of their own, as the console's menus know no Arabic
 * and this page does. In Arabic and Urdu every filled-in value stands in an isolate, so "5,000 SAR" or "Harbor Foods" never
 * swaps places with the words around it.
 */
final readonly class PeopleWords
{
    private const AT = ['en' => 0, 'ar' => 1, 'ur' => 2];

    public bool $rtl;

    private function __construct(public string $lang)
    {
        $this->rtl = $lang !== 'en';
    }

    /** In [$lang], or in the language of the page; English where the page has none of the three. */
    public static function in(?string $lang = null): self
    {
        $lang ??= app()->getLocale();

        return new self(isset(self::AT[$lang]) ? $lang : 'en');
    }

    /** @param  array<string, string|int>  $fill */
    public function w(string $key, array $fill = []): string
    {
        return $this->filled(self::file()['lines'][$key][self::AT[$this->lang]] ?? throw new InvalidArgumentException("People & projects has no word {$key}"), $fill);
    }

    /** A number with its word, by the language's own plural forms (Arabic has one for two, and one for 3 to 10). */
    public function n(string $key, int $count): string
    {
        $forms = self::file()['counts'][$key][self::AT[$this->lang]] ?? throw new InvalidArgumentException("People & projects has no count {$key}");

        return $this->filled($forms[self::form($count, $this->lang)] ?? $forms['other'], ['n' => number_format($count)]);
    }

    /** "Call · Tue 1 Dec 2026 · minute 14:32": parts that keep their order in every direction; empty ones are left out. */
    public function dots(?string ...$parts): string
    {
        return implode(' · ', array_map($this->own(...), array_filter($parts, static fn (?string $part): bool => $part !== null && $part !== '')));
    }

    /** One value in a line of the page's language. In a line from right to left "8 pages" is not cut in two: the word would stand alone. */
    public function own(string|int $value): string
    {
        return $this->rtl ? "\u{2068}".preg_replace('/(\d) (?=\p{L}{1,5}(?!\p{L}))/u', "$1\u{a0}", (string) $value)."\u{2069}" : (string) $value;
    }

    /** The plural form of a number, as Unicode CLDR has it for the three languages. */
    public static function form(int|float $count, string $lang): string
    {
        if (floor($count) != $count) {
            return 'other';
        }
        $rest = (int) abs(fmod($count, 100));

        return match (true) {
            $lang !== 'ar' => $count == 1 ? 'one' : 'other',
            $count == 0 => 'zero',
            $count == 1 => 'one',
            $count == 2 => 'two',
            $rest >= 3 && $rest <= 10 => 'few',
            $rest >= 11 => 'many',
            default => 'other',
        };
    }

    /** @param  array<string, string|int>  $fill */
    private function filled(string $line, array $fill): string
    {
        return (string) preg_replace_callback('/\{(\w+)\}/', fn (array $place): string => $this->own($place[1] === 'assistant'
            ? self::file()['lines']['brand.assistant'][self::AT[$this->lang]]
            : $fill[$place[1]] ?? throw new InvalidArgumentException("A word of People & projects needs {$place[1]}")), $line);
    }

    /** @return array{lines: array<string, array{0: string, 1: string, 2: string}>, counts: array<string, array{0: array<string, string>, 1: array<string, string>, 2: array<string, string>}>} */
    private static function file(): array
    {
        static $file = null;

        // What was agreed on a page has its own file: the computer has no words for it yet.
        return $file ??= array_replace_recursive(...array_map(static fn (string $name): array => json_decode((string) file_get_contents(resource_path("madad/words/{$name}.json")), true, flags: JSON_THROW_ON_ERROR), ['agreed', 'people']));
    }
}
