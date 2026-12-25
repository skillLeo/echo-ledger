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

    /** The languages with their own word lists. */
    private const LANGS = ['ar', 'ur', 'ur-Latn', 'en'];

    /** @var array<string, string>|null "ara" => "ar" */
    private static ?array $languages = null;

    public readonly Words $words;

    public readonly Words $en;

    /** @var array<string, Phrases> */
    private readonly array $phrases;

    /** @var array<string, array<string, true>> folded words by the name of their list */
    private readonly array $sets;

    /** @var list<string> what makes a word its opposite: un-, غير */
    public readonly array $notPrefix;

    public static function useDirectory(string $dir): void
    {
        self::$dir = rtrim($dir, '/');
        self::$data = null;
        self::$books = [];
        self::$languages = null;
        Lists::forget();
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

    /**
     * The language of a tag as the engines write it: "ar-AE", "ar_SA", "ara" and "Arabic" are "ar", "ur-Latn-PK" is
     * "ur-Latn". A language without its own word lists stays as it is.
     */
    public static function language(string $tag): string
    {
        if (in_array($tag, self::LANGS, true)) {
            return $tag;
        }
        self::$languages ??= array_merge(...array_map(
            static fn (string $lang): array => array_fill_keys(array_map('strval', self::data()['languages'][$lang] ?? []), $lang),
            self::LANGS,
        ));
        $parts = preg_split('/[-_]/', $tag) ?: [''];
        $lang = self::$languages[mb_strtolower($parts[0], 'UTF-8')] ?? null;
        if ($lang === 'ur' && in_array('latn', array_map(strtolower(...), array_slice($parts, 1)), true)) {
            return 'ur-Latn';
        }

        return $lang ?? $tag;
    }

    /** The book of a language; one without its own lists reads with the English ones. */
    public static function for(string $lang): self
    {
        $lang = self::language($lang);
        $lang = in_array($lang, self::LANGS, true) ? $lang : 'en';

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
        // The list of this language and the English one: an Urdu speaker says "not" and "until" too.
        $both = static fn (array $lists): array => $lang === 'en' ? $lists['en'] : array_merge($lists[$lang], $lists['en']);
        $this->words = new Words($lang, $d);
        $this->en = $lang === 'en' ? $this->words : new Words('en', $d);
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
            'per_after_amount' => $make(self::flip($w['per_after_amount']['words'])),
            'day' => $make(self::flip($w['day_word'])),
            'prayer' => $make(self::flip($w['prayer'])),
            'event' => $make(self::flip($w['event'])),
            'before' => $make($to($w['before'], 'before')),
            'after' => $make($to($w['after'], 'after')),
            'past_ur' => $make($true($w['clock_minutes']['ur_past'])),
            'to_ur' => $make($true($w['clock_minutes']['ur_to'])),
            'maybe_not' => $make($true($both($m['maybe_not']['words']))),
            'until' => $make($true($m['maybe_not']['until'][$lang] ?? [])),
            'not_skip' => $make($true($both($m['negation_skip']))),
            'answer' => $make(self::flip($m['answer'])),
        ];

        $other = array_map('strval', $notIn[$lang] ?? []);
        $folded = static fn (array $list): array => array_fill_keys(array_map(static fn (string $x): string => Text::fold($x, $lang), array_values(array_diff(array_map('strval', $list), $other))), true);
        $all = static fn (array $list): array => array_fill_keys(array_map(static fn (int|string $x): string => Text::fold((string) $x, $lang), $list), true);
        $urdu = str_starts_with($lang, 'ur');
        $this->sets = [
            'per_not_before' => $folded($w['per_after_amount']['not_before']),
            'per_not_after_word' => $folded($w['per_not']['after']),
            'per_not_before_word' => $folded($w['per_not']['before']),
            'one_unit_after' => $folded($w['one_unit_after'][$lang] ?? []),
            'total_always' => $folded($w['kal_total']['always']),
            'total_before_number' => $folded($w['kal_total']['before_number']),
            'event_after' => $folded($w['event_near']['after']),
            'event_before' => $folded($w['event_near']['before']),
            'event_not_before' => $folded($w['event_near']['not_before']),
            'past' => $folded($w['clock_minutes']['past']),
            'to' => $folded($w['clock_minutes']['to']),
            'time_near' => $folded($w['time_near']['words']),
            // ہفتہ is Saturday and a week: the word, what follows a Saturday, and what stands before a week
            'saturday' => $urdu ? $folded($w['saturday_or_week']['words']) : [],
            'saturday_then' => $urdu ? $folded($w['saturday_or_week']['then']) : [],
            'saturday_not_after' => $urdu ? $folded($w['saturday_or_week']['not_after']) : [],
            'range' => $folded($d['range_link']['words']),
            'not' => $all($both($m['negation'])),
            // ما written into the next word: ماندفع
            'not_joined' => $lang === 'ar' ? $all(array_map(static fn (string $x): string => $m['joined_not']['before'].$x, $m['joined_not']['then'])) : [],
            'not_listed' => $folded($m['not_prefix']['listed']),
            'reply_no' => $folded($m['reply_no']['words']),
            'reply_then' => $folded($m['reply_no']['then']),
            'only' => $folded($m['maybe_not']['only'][$lang] ?? []),
            'include' => $folded($m['maybe_not']['include']),
            'accepts' => $folded($m['answer_with_value']['words']),
            'asks' => $folded($m['answer_asks']['words']),
            'buts' => $folded($m['answer_but']['words']),
            'point_not_after' => $folded($m['point_not_after']['words']),
        ];
        $this->notPrefix = array_map('strval', array_keys($all($m['not_prefix'][explode('-', $lang)[0]])));
    }

    /**
     * The phrase of a list at token [$i]: [value, number of tokens], or null.
     *
     * @param  list<Token>  $toks
     * @return array{0: mixed, 1: int}|null
     */
    public function at(string $name, array $toks, int $i, bool $strip = false): ?array
    {
        return $this->phrases[$name]->at($toks, $i, $strip);
    }

    /** A folded word stands in a flat list. */
    public function has(string $list, string $word): bool
    {
        return isset($this->sets[$list][$word]);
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
