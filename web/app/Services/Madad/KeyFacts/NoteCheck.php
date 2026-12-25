<?php

declare(strict_types=1);

namespace App\Services\Madad\KeyFacts;

/**
 * Checks the numbers of the AI call notes against the words of the call (Madad MA-11b): the model writes the notes, this
 * code reads every amount, percent, number, how long, time, date and code of a bullet and looks for it in the lines the
 * bullet comes from. What is in none of them nobody said, and the bullet is marked "verify".
 *
 * Only this direction counts: a note is short, so a number of the lines that the bullet leaves out is normal. Weekdays
 * and "tomorrow" are not checked. It never changes a bullet. The shared table note_cases.json holds the cases. Pure.
 */
final class NoteCheck
{
    private const KINDS = ['amount', 'percent', 'number', 'duration', 'time', 'date', 'code'];

    /** "15,000 riyals", "15,000" and "one five zero…": one thing with and without its currency. */
    private const PLAIN = ['amount', 'number', 'code'];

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
     * @return list<array{kind: string, shown: string, heard: string|null}>
     */
    public static function doubts(string $bullet, array $lines, ?string $call, string $notes = 'en', array $names = []): array
    {
        if ($call !== null && ! in_array($call, self::CALLS, true)) {
            return [];
        }
        $said = self::factsIn(self::withoutNames(self::withoutSaidNumbers($bullet, $lines), $names), $notes === 'roman_urdu' ? 'ur-Latn' : 'en')[0];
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
            if ($one && array_filter($open, static fn (Fact $h): bool => self::sameKind($fact, $h) && ($h->kind !== 'duration' || $h->unit === $fact->unit)) === []) {
                continue;
            }
            $wrong[] = $fact;
        }

        return array_map(static fn (Fact $fact): array => [
            'kind' => $fact->kind,
            'shown' => $fact->text,
            // Two wrong dates and one that was said: which of them it should have been is not for code to guess.
            'heard' => count(array_filter($wrong, static fn (Fact $w): bool => self::sameKind($fact, $w))) === 1 ? self::only($fact, $heard, $open) : null,
        ], $wrong);
    }

    /** @param  list<Fact>  $facts */
    private static function isIn(Fact $fact, array $facts): bool
    {
        foreach ($facts as $f) {
            if (KeyFacts::same($fact, $f) || self::sameHour($fact, $f) || self::sameHour($f, $fact)) {
                return true;
            }
        }

        return false;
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
            if (in_array($k[0], ['half', 'quarter', 'part'], true)) { // "half upfront" is 50%
                $quiet[] = new Fact('percent', Text::tidy(round($k[1] * 100, 1)), text: $t->text);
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

    /** @param  list<string>  $names */
    private static function withoutNames(string $text, array $names): string
    {
        foreach ($names as $name) {
            $name = trim($name);
            if (mb_strlen($name) >= 2) {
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
