<?php

namespace App\Services\Madad\KeyFacts;

use RuntimeException;

/**
 * The shared word lists (number_words.json, the one file every reader uses), and everything that is the same for all
 * languages folded for one language. Read once per process.
 */
final class Book
{
    /** Where the shared tables are: resources/madad/data (a byte-identical copy of services/madad-core/data). */
    private static ?string $dir = null;

    /** @var array<string, mixed>|null */
    private static ?array $data = null;

    /** @var array<string, self> */
    private static array $books = [];

    public Words $words;

    public Words $en;

    /** @var array<string, Phrases> */
    public array $phrases = [];

    /** @var array<string, true> */
    public array $not = [];

    public static function useDirectory(string $dir): void
    {
        self::$dir = rtrim($dir, '/');
        self::$data = null;
        self::$books = [];
    }

    public static function directory(): string
    {
        if (self::$dir !== null) {
            return self::$dir;
        }

        // web/resources/madad/data, found from here so it reads the same with or without the framework booted.
        return dirname(__DIR__, 4).'/resources/madad/data';
    }

    /**
     * A shared table by name (number_words, key_facts, …).
     *
     * @return array<string, mixed>
     */
    public static function table(string $name): array
    {
        $path = self::directory().'/'.$name.'.json';
        $json = is_file($path) ? file_get_contents($path) : false;
        $table = $json === false ? null : json_decode($json, true);
        if (! is_array($table)) {
            throw new RuntimeException("The shared table {$name}.json is missing or broken.");
        }

        return $table;
    }

    /** @return array<string, mixed> */
    public static function data(): array
    {
        return self::$data ??= self::table('number_words');
    }

    public static function for(string $lang): self
    {
        return self::$books[$lang] ??= new self($lang);
    }

    private function __construct(public readonly string $lang)
    {
        $d = self::data();
        $u = $d['units'];
        $w = $d['when'];
        $m = $d['meaning'];
        $notIn = $d['not_in'];
        $true = static fn (array $list): array => array_fill_keys(array_map('strval', $list), true);
        $to = static fn (array $list, string $value): array => array_fill_keys(array_map('strval', $list), $value);
        $make = static fn (array $table): Phrases => new Phrases($table, $lang, $notIn);
        $this->words = new Words($lang, $d);
        $this->en = new Words('en', $d);
        $this->phrases = [
            'currency' => $make(self::flip($u['currency'])),
            'currency_dual' => $make($u['currency_dual']),
            'percent' => $make($true($u['percent'])),
            'duration' => $make(self::flip($u['duration'])),
            'duration_dual' => $make($u['duration_dual']),
            'clock_before' => $make($true(array_slice($u['clock_before'], 0, 2))),
            'clock_after' => $make($true($u['clock_after'])),
            'am' => $make($to($u['am'], 'am')),
            'pm' => $make($to($u['pm'], 'pm')),
            'weekday' => $make(self::flip($w['weekday'])),
            'month' => $make(self::flip($w['month'])),
            'per' => $make(self::flip($w['per'])),
            'day' => $make(self::flip($w['day_word'])),
            'prayer' => $make(self::flip($w['prayer'])),
            'event' => $make(self::flip($w['event'])),
            'before' => $make($to($w['before'], 'before')),
            'after' => $make($to($w['after'], 'after')),
            'not_skip' => $make($true(array_merge($m['negation_skip'][$lang], $m['negation_skip']['en']))),
            'answer' => $make(self::flip($m['answer'])),
        ];
        foreach (array_merge($m['negation'][$lang], $lang !== 'en' ? $m['negation']['en'] : []) as $x) {
            $this->not[Text::fold((string) $x, $lang)] = true;
        }
    }

    /**
     * @param  list<Token>  $toks
     * @return array{0: mixed, 1: int}|null
     */
    public function at(string $name, array $toks, int $i, bool $strip = false): ?array
    {
        return $this->phrases[$name]->at($toks, $i, $strip);
    }

    /**
     * {name: [words]} → {word: name}; names stay words ("1" is January, not the number 1).
     *
     * @param  array<int|string, array<int|string>>  $table
     * @return array<string, string>
     */
    public static function flip(array $table): array
    {
        $out = [];
        foreach ($table as $name => $words) {
            foreach ($words as $word) {
                $out[(string) $word] = (string) $name;
            }
        }

        return $out;
    }
}
