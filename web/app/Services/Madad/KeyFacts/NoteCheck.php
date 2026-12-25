<?php

declare(strict_types=1);

namespace App\Services\Madad\KeyFacts;

/**
 * Checks the numbers of the AI call notes against the words of the call: the model writes the notes, this code reads every
 * amount, percent, number, how long, time, date and code of a bullet and looks for it in the lines the bullet comes from.
 * What is in none of them nobody said, and the bullet is marked "verify". So is a currency nobody named in the whole call.
 *
 * Only this direction counts: a note is short, so a number of the lines that the bullet leaves out is normal. Weekdays,
 * a month without its day and "tomorrow" are not checked, nor what a number is about: "3 pages" passes when a line says
 * "at three". It never changes a bullet. The shared table note_cases.json holds the cases. Pure.
 */
final class NoteCheck
{
    private const KINDS = ['amount', 'percent', 'number', 'duration', 'time', 'date', 'code'];

    /** "15,000 riyals", "15,000" and "one five zero…": one thing with and without its currency. */
    private const PLAIN = ['amount', 'number', 'code'];

    /** @var array<string, array{string, int}> how long a unit is, in the unit each group can be compared in */
    private const LENGTHS = ['minute' => ['minute', 1], 'hour' => ['minute', 60], 'day' => ['minute', 1440], 'week' => ['minute', 10080], 'month' => ['month', 1], 'year' => ['month', 12]];

    /** The languages the shared word lists know. */
    private const CALLS = ['en', 'ur', 'ar'];

    /** A phone or account number in groups: +92 300 555 0101. */
    private const GROUPED = '/(?<![\p{Nd},.:\/])\+?\p{Nd}[\p{Nd} ()\-]{5,}\p{Nd}(?![,.:\/]?\p{Nd})/u';

    /**
     * What a bullet says that none of its lines says: [shown] is the bullet's words, [heard] the call's words when
     * exactly one fact of that kind stands in the lines and no other part of the bullet is about it, else null.
     *
     * @param  list<string>  $lines  the lines the bullet comes from
     * @param  string|null  $call  the call's language (null = Auto: told line by line); one the word lists do not know is not checked
     * @param  string  $notes  the language the notes are written in: "en" or "roman_urdu"
     * @param  list<string>  $names  the speakers and the project: "Speaker 2" is a name, not a number
     * @param  list<string>|null  $currencies  the currencies named anywhere in the call (currencies()); null: not checked
     * @return list<array{kind: string, shown: string, heard: string|null}>
     */
    public static function doubts(string $bullet, array $lines, ?string $call, string $notes = 'en', array $names = [], ?array $currencies = null): array
    {
        if ($call !== null && ! in_array($call, self::CALLS, true)) {
            return [];
        }
        $lang = $notes === 'roman_urdu' ? 'ur-Latn' : 'en';
        $said = self::factsIn(self::withoutNames(self::withoutSaidNumbers($bullet, $lines), $names, $lang), $lang)[0];
        if ($said === []) {
            return [];
        }
        $heard = [];
        $quiet = [];
        foreach ($lines as $line) {
            [$facts, $small] = self::factsIn($line, self::languageOf($line, $call));
            array_push($heard, ...$facts);
            array_push($quiet, ...$small);
        }

        $right = [];
        foreach ($said as $n => $fact) {
            $right[$n] = self::isIn($fact, $heard) || self::isIn($fact, $quiet);
        }
        // What the lines say and the bullet does not say rightly: only these can be what a wrong number should have been.
        $open = array_values(array_filter($heard, static fn (Fact $h): bool => ! self::isIn($h, $said)));
        $wrong = [];
        foreach ($said as $n => $fact) {
            if ($right[$n]) {
                continue;
            }
            // "1 page" and "a week" are often said without a number: wrong only when the lines give another one.
            $one = $fact->soft || ($fact->kind === 'number' && $fact->unit === null && Text::same($fact->value, 1));
            if ($one && array_filter($open, static fn (Fact $h): bool => self::sameKind($fact, $h)) === []) {
                continue;
            }
            $wrong[$n] = $fact;
        }

        $out = [];
        foreach ($said as $n => $fact) {
            if (isset($wrong[$n])) {
                // Two wrong dates and one that was said: which of them it should have been is not for code to guess.
                $only = count(array_filter($wrong, static fn (Fact $w): bool => self::sameKind($fact, $w))) === 1;
                $out[] = ['kind' => $fact->kind, 'shown' => $fact->text, 'heard' => $only ? self::only($fact, $heard, $open) : null];
            } elseif ($fact->kind === 'amount' && $fact->unit !== null && $currencies !== null && ! self::isNamed($fact->unit, $currencies)) {
                // "Five thousand" as "5,000 euros": the number is right, the currency is the model's own.
                $out[] = ['kind' => 'amount', 'shown' => $fact->text, 'heard' => array_find($heard, static fn (Fact $h): bool => self::isIn($fact, [$h]))?->text];
            }
        }

        return $out;
    }

    /**
     * The currencies named anywhere in the call, with an amount or alone ("in riyals, please"), each once.
     *
     * @param  list<string>  $lines  every line of the call
     * @return list<string>
     */
    public static function currencies(array $lines, ?string $call): array
    {
        $named = [];
        foreach ($lines as $line) {
            $lang = self::languageOf($line, $call);
            $book = Book::for($lang);
            $toks = Text::tokens($line, $lang);
            foreach (array_keys($toks) as $i) {
                $hit = $book->at('currency', $toks, $i, $lang === 'ar');
                $dual = $hit === null ? $book->at('currency_dual', $toks, $i) : null;
                if ($hit !== null || $dual !== null) {
                    $named[(string) ($hit[0] ?? $dual[0][0])] = true;
                }
            }
        }

        return array_keys($named);
    }

    /** @param  list<string>  $currencies */
    private static function isNamed(string $currency, array $currencies): bool
    {
        // "Riyal" and "SAR" are one thing here, as for the reader.
        return array_any($currencies, static fn (string $c): bool => KeyFacts::same(new Fact('amount', 1, $currency), new Fact('amount', 1, $c)));
    }

    /** @param  list<Fact>  $facts */
    private static function isIn(Fact $fact, array $facts): bool
    {
        foreach ($facts as $f) {
            if (KeyFacts::same($fact, $f) || self::sameLength($fact, $f) || self::sameHour($fact, $f) || self::sameHour($f, $fact)) {
                return true;
            }
        }

        return false;
    }

    /** "Half an hour" and "30 minutes", "one year" and "12 months". A month has no fixed number of days. */
    private static function sameLength(Fact $a, Fact $b): bool
    {
        [$x, $y] = [self::LENGTHS[$a->unit ?? ''] ?? null, self::LENGTHS[$b->unit ?? ''] ?? null];

        return $a->kind === 'duration' && $b->kind === 'duration' && $x !== null && $y !== null && $x[0] === $y[0]
            && (is_int($a->value) || is_float($a->value)) && (is_int($b->value) || is_float($b->value))
            && Text::same($a->value * $x[1], $b->value * $y[1]);
    }

    /** "Let us meet at three" and "3 PM": an hour is often said without "o'clock". */
    private static function sameHour(Fact $time, Fact $number): bool
    {
        return $time->kind === 'time' && $number->kind === 'number' && $number->unit === null
            && (is_int($number->value) || is_float($number->value)) && $number->value >= 1 && $number->value < 13
            && Text::same(Text::mod($time->value, 720), Text::mod(Text::roundHalfEven($number->value * 60), 720));
    }

    private static function sameKind(Fact $a, Fact $b): bool
    {
        return $a->kind === $b->kind || (in_array($a->kind, self::PLAIN, true) && in_array($b->kind, self::PLAIN, true));
    }

    /**
     * The words of the only fact of [$fact]'s kind in the lines (said twice counts once), when the bullet does not have it.
     *
     * @param  list<Fact>  $heard
     * @param  list<Fact>  $open
     */
    private static function only(Fact $fact, array $heard, array $open): ?string
    {
        $found = null;
        foreach ($heard as $h) {
            if (! self::sameKind($fact, $h)) {
                continue;
            }
            if ($found !== null && ! KeyFacts::same($found, $h)) {
                return null;
            }
            $found ??= $h;
        }

        return $found !== null && in_array($found, $open, true) ? $found->text : null;
    }

    /**
     * The language one line is read in. Latin letters in an Urdu or Auto call can be Roman Urdu or English: "ur-Latn"
     * here, and factsIn() reads both.
     */
    private static function languageOf(string $line, ?string $call): string
    {
        if (preg_match('/\p{Arabic}/u', $line) === 1) {
            return $call === 'ar' || $call === 'ur' ? $call : KeyFacts::guessLang($line);
        }
        if ($call === 'ar' || ($call === 'en' && KeyFacts::guessLang($line) === 'en')) {
            return 'en';
        }

        return 'ur-Latn';
    }

    /**
     * The facts of a text, and the small number words the reader passes over because they are also other words (دو is
     * "two" and "give"): these only ever prove a number, "two pages" → "2 pages".
     *
     * @return array{0: list<Fact>, 1: list<Fact>}
     */
    private static function factsIn(string $text, string $lang): array
    {
        $reader = new Reader($text, $lang);
        $all = $reader->facts();
        if ($lang === 'ur-Latn') {
            $all = self::withEnglish($reader, $all, (new Reader($text, 'en'))->facts());
        }
        $quiet = [];
        // "Half upfront" is 50%. Not in a line with a percent of its own: "30% upfront, and change half of the text".
        $shares = array_filter($all, static fn (Fact $f): bool => $f->kind === 'percent') === [];
        foreach ($reader->toks as $i => $t) {
            foreach ($all as $f) {
                if ($t->start >= $f->start && $t->end <= $f->end) {
                    continue 2;
                }
            }
            $k = $reader->look($i);
            if ($k === null) {
                continue;
            }
            if (in_array($k[0], ['half', 'quarter', 'part'], true)) {
                if ($shares) {
                    $quiet[] = new Fact('percent', Text::tidy(round($k[1] * 100, 1)), text: $t->text);
                }
            } elseif ($reader->isWeak($i) && ($k[0] === 'value' || (! $t->latin && in_array($k[0], ['hundred', 'scale'], true)))) {
                $quiet[] = new Fact('number', $k[1], text: $t->text);
            }
        }

        return [array_values(array_filter($all, static fn (Fact $f): bool => in_array($f->kind, self::KINDS, true))), $quiet];
    }

    /**
     * A line in Latin letters read as Roman Urdu and as English: the longer reading of the same words wins, so "saat lakh"
     * is never "one lakh". Only "so" and "do" in front of an English number are English ("so fifteen thousand").
     *
     * @param  list<Fact>  $urdu
     * @param  list<Fact>  $english
     * @return list<Fact>
     */
    private static function withEnglish(Reader $reader, array $urdu, array $english): array
    {
        foreach ($english as $e) {
            $keep = true;
            foreach ($urdu as $n => $u) {
                if ($e->end <= $u->start || $e->start >= $u->end) {
                    continue;
                }
                if (($e->start <= $u->start && $e->end >= $u->end && $e->end - $e->start > $u->end - $u->start) || self::isEnglishAfterSmallWord($reader, $u, $e)) {
                    unset($urdu[$n]);
                } else {
                    $keep = false;
                }
            }
            if ($keep) {
                $urdu[] = $e;
            }
        }
        usort($urdu, static fn (Fact $a, Fact $b): int => $a->start <=> $b->start);

        return $urdu;
    }

    private static function isEnglishAfterSmallWord(Reader $reader, Fact $urdu, Fact $english): bool
    {
        if ($english->start <= $urdu->start || $english->end !== $urdu->end) {
            return false;
        }
        foreach ($reader->toks as $i => $t) {
            if ($t->start >= $urdu->start && $t->end <= $english->start && ! $reader->isWeak($i)) {
                return false;
            }
            if ($t->start === $english->start) {
                return in_array($reader->look($i)[0] ?? '', ['value', 'digits'], true);
            }
        }

        return false;
    }

    /**
     * A bullet without the names that hold a number of their own ("Speaker 2"). Any other name stays: a client called
     * April must not turn "15 April" into a lone 15.
     *
     * @param  list<string>  $names
     */
    private static function withoutNames(string $text, array $names, string $lang): string
    {
        foreach ($names as $name) {
            $name = trim($name);
            if (mb_strlen($name) >= 2 && self::factsIn($name, $lang)[0] !== []) {
                $text = preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($name, '/').'(?![\p{L}\p{N}])/iu', ' ; ', $text) ?? $text;
            }
        }

        return $text;
    }

    /**
     * A bullet without the phone and account numbers that stand digit for digit in its lines, however they are grouped or
     * were spelled out.
     *
     * @param  list<string>  $lines
     */
    private static function withoutSaidNumbers(string $bullet, array $lines): string
    {
        return preg_replace_callback(self::GROUPED, static function (array $m) use ($lines): string {
            $digits = self::digits($m[0]);
            foreach (strlen($digits) >= 7 ? $lines : [] as $line) {
                preg_match_all(self::GROUPED, $line, $groups);
                $there = array_map(self::digits(...), $groups[0]);
                foreach (['en', 'ur', 'ur-Latn', 'ar'] as $lang) {
                    foreach (KeyFacts::read($line, $lang) as $f) {
                        if ($f->kind === 'code') {
                            $there[] = (string) $f->value;
                        }
                    }
                }
                if (in_array($digits, $there, true)) {
                    return ' ; ';
                }
            }

            return $m[0];
        }, $bullet) ?? $bullet;
    }

    private static function digits(string $text): string
    {
        return preg_replace('/\D+/', '', Text::fold($text)) ?? '';
    }
}
