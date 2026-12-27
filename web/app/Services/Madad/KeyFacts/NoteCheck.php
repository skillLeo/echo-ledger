<?php

declare(strict_types=1);

namespace App\Services\Madad\KeyFacts;

use IntlChar;

/**
 * Checks the numbers of the AI call notes against the words of the call: the model writes the notes, this code reads every
 * amount, percent, number, how long, time, date and code of a bullet and looks for it in the lines the bullet comes from.
 * What is in none of them nobody said, and the bullet is marked "verify". So is a currency nobody named in the whole call.
 * A plain number under 100 ("version 4.3", "7 pages") may stand in any line of the call: the bullet often names another
 * one, and a wrong price, percent, date or time is still found. A number written as nobody says it ("6-6,000 dollars"),
 * or as an engine writes two of them ("56,00 dirhams"), proves nothing.
 *
 * Only this direction counts: a note is short, so a number of the lines that the bullet leaves out is normal. Weekdays,
 * a month without its day and "tomorrow" are asked for apart (daysNobodySaid). What a number is about is not checked: "3
 * pages" passes when a line says "at three". It never changes a bullet. The shared table note_cases.json holds the cases. Pure.
 */
final class NoteCheck
{
    /** "15,000 riyals", "15,000" and "one five zero…": one thing with and without its currency. */
    private const PLAIN = ['amount', 'number', 'code'];

    /** The languages the shared word lists know. */
    private const CALLS = ['en', 'ur', 'ar'];

    /** A phone or account number in groups: +92 300 555 0101. */
    private const GROUPED = '/(?<![\p{Nd},.:\/])\+?\p{Nd}[\p{Nd} ()\-]{5,}\p{Nd}(?![,.:\/]?\p{Nd})/u';

    private readonly string $notes;

    /** Between two numbers of one line: the second one comes in the place of the first. */
    private const NO = '/^[\s\p{P}\p{L}]{0,14}?(?<!\p{L})(?:no|nahi|nahin|nai|sorry|نہیں|نہی|لا|لأ|مو|مب)(?!\p{L})[\s\p{P}]*(?:\p{L}+\s+){0,2}$/ui';

    /** Two prices this near to each other are one price that changed; further apart they are two things. */
    private const CLOSE = 0.25;

    /** How many lines before and after a number in short may hold what it leaves out. */
    private const NEAR = 2;

    /** @var array<int, array{0: list<Fact>, 1: list<Fact>}> what each line says, read once */
    private array $heard = [];

    /** @var array<int, list<Fact>> */
    private array $all = [];

    /** @var list<string>|null */
    private ?array $currencies = null;

    /**
     * @param  list<string>  $lines  every line of the call
     * @param  string|null  $call  the call's language (null = Auto: told line by line); one the word lists do not know is not checked
     * @param  string  $notes  the language the notes are written in: "en", "roman_urdu", "ur" or "ar"
     * @param  list<string>  $names  the speakers and the project: "Speaker 2" is a name, not a number
     * @param  bool  $advice  the text tells what could be said, not what was said: when the lines name no money at all, it may
     */
    public function __construct(private readonly array $lines, private readonly ?string $call, string $notes = 'en', private readonly array $names = [], private readonly bool $advice = false)
    {
        $this->notes = match ($notes) {
            'roman_urdu' => 'ur-Latn',
            'ur', 'ar' => $notes,
            default => 'en',
        };
    }

    /**
     * What a bullet says that none of its lines says: [shown] is the bullet's words, [heard] the call's words when
     * exactly one fact of that kind stands in the lines and no other part of the bullet is about it, else null.
     *
     * @param  list<int>  $from  the lines the bullet comes from, counted from 0
     * @return list<array{kind: string, shown: string, heard: string|null}>
     */
    public function doubts(string $bullet, array $from): array
    {
        return array_map(static fn (array $d): array => ['kind' => $d['fact']->kind, 'shown' => $d['fact']->text, 'heard' => $d['heard']], $this->doubtful($bullet, $from));
    }

    /** Whether the word lists know the language of a call. In another one nothing of it is checked here, and that is no "right". */
    public static function knows(?string $call): bool
    {
        return $call === null || in_array($call, self::CALLS, true);
    }

    /**
     * The days, months and "tomorrow", "next week" of a text in the language of the notes that no line of the call names.
     * A date that was said names its month too.
     *
     * @param  list<string>|null  $lines  other lines than those of the call
     * @return list<Fact>
     */
    public function daysNobodySaid(string $text, ?array $lines = null): array
    {
        $named = self::daysOf($this->withoutNames($text), $this->notes);
        if ($named === []) {
            return [];
        }
        $said = [];
        foreach ($lines ?? $this->lines as $line) {
            array_push($said, ...self::daysOf($line, self::languageOf($line, $this->call), true));
        }

        return array_values(array_filter($named, static fn (Fact $f): bool => ! array_any($said, static fn (Fact $s): bool => KeyFacts::same($f, $s))));
    }

    /**
     * The days of [$text]. With [$said] the text is a line of the call and proves more: "5/3" and "month 3" their month, and
     * Urdu in Latin letters, which each hand spells its own way, also its words with single letters ("Jummay", "Jumay").
     *
     * @return list<Fact>
     */
    private static function daysOf(string $text, string $lang, bool $said = false): array
    {
        $out = [];
        foreach ($lang === 'ur-Latn' ? ['ur-Latn', 'en'] : [$lang] as $l) {
            foreach ([$text, ...($said && $l === 'ur-Latn' ? [(string) preg_replace('/(\p{L})\1+/iu', '$1', $text)] : [])] as $spelled) {
                foreach (KeyFacts::read($spelled, $l) as $f) {
                    if (in_array($f->kind, KeyFacts::GROUPS[1], true)) {
                        $out[] = $f;
                    } elseif ($said && $f->kind === 'date' && preg_match('/^\d+-(\d+)$/', Text::str($f->value), $m) === 1) {
                        $out[] = new Fact('month', $m[1]);
                    }
                }
            }
        }
        if ($said && preg_match_all('/(?<!\p{L})(?:[وفبل]?شهر|ماہ|month|mahina)\s+(\p{Nd}{1,2})(?!\p{Nd})/iu', $text, $numbered) > 0) {
            foreach ($numbered[1] as $month) {
                $out[] = new Fact('month', ltrim((string) preg_replace_callback('/\p{Nd}/u', static fn (array $m): string => (string) IntlChar::charDigitValue($m[0]), $month), '0'));
            }
        }

        return $out;
    }

    /** @return list<Fact> what a text in the language of the notes says, of the kinds that are checked */
    public function factsOf(string $text): array
    {
        return self::factsIn($this->withoutNames($text), $this->notes)[0];
    }

    /**
     * As doubts(), with the fact itself.
     *
     * @param  list<int>  $from
     * @return list<array{fact: Fact, heard: string|null}>
     */
    public function doubtful(string $bullet, array $from): array
    {
        if ($this->call !== null && ! in_array($this->call, self::CALLS, true)) {
            return [];
        }
        $lines = array_map(fn (int $i): string => $this->lines[$i], $from);
        [$said, $small] = self::factsIn($this->withoutNames(self::withoutSaidNumbers($bullet, $lines)), $this->notes);
        // 5/3 may be a date or a part of something: in notes it is a date.
        $said = [...$said, ...array_filter($small, static fn (Fact $f): bool => $f->kind === 'date')];
        usort($said, static fn (Fact $a, Fact $b): int => $a->start <=> $b->start);
        if ($said === []) {
            return [];
        }
        $heard = [];
        $quiet = [];
        $back = [];
        foreach ($from as $i) {
            [$facts, $small] = $this->heardIn($i);
            // "200... no, 300" says 300. A bullet with both of them tells the change, and both were said.
            $gone = array_filter($this->takenBack($i), static fn (array $t): bool => ! self::isIn($t[1], $said));
            $stays = static fn (Fact $f): bool => ! array_any($gone, static fn (array $t): bool => $t[0]->start === $f->start && KeyFacts::same($t[0], $f));
            array_push($heard, ...array_values(array_filter($facts, $stays)));
            array_push($quiet, ...array_values(array_filter($small, $stays)));
            array_push($back, ...array_column($gone, 0));
        }

        $right = [];
        foreach ($said as $n => $fact) {
            $right[$n] = self::isIn($fact, $heard) || self::isIn($fact, $quiet) || (self::isSmall($fact) && ! self::isIn($fact, $back) && $this->isSaidAnywhere($fact)) || $this->isSaidShort($fact, $from, $back);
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
            $same = array_filter([...$heard, ...$quiet], static fn (Fact $h): bool => self::isIn($fact, [$h]));
            if (isset($wrong[$n])) {
                // Two wrong dates and one that was said: which of them it should have been is not for code to guess.
                $only = count(array_filter($wrong, static fn (Fact $w): bool => self::sameKind($fact, $w))) === 1;
                $out[] = ['fact' => $fact, 'heard' => $only ? self::only($fact, $heard, $open) : null];
            } elseif ($right[$n] && ($fact->odd || ($same !== [] && array_all($same, static fn (Fact $h): bool => $h->odd || $h->late)))) {
                $out[] = ['fact' => $fact, 'heard' => (array_values($same)[0] ?? null)?->text];
            } elseif ($fact->kind === 'amount' && $fact->unit !== null && ! self::isNamed($fact->unit, $this->currencies()) && ! ($this->advice && $this->currencies() === [])) {
                // "Five thousand" as "5,000 euros": the number is right, the currency is the model's own.
                $out[] = ['fact' => $fact, 'heard' => array_find($heard, static fn (Fact $h): bool => self::isIn($fact, [$h]))?->text];
            }
        }

        return $out;
    }

    /**
     * Whether the lines a sentence names say another one in the place of something it says, though that was said too:
     * a small number or a weekday that stands only elsewhere in the call, a quarter for a half, or the first of two
     * prices or days when a later line changes it and the sentence does not tell of the change. Only for a text that
     * names its lines: a bullet of the notes may leave them out.
     *
     * @param  list<int>  $from
     */
    public function isAnother(string $sentence, array $from): bool
    {
        if ($this->call !== null && ! in_array($this->call, self::CALLS, true)) {
            return false;
        }
        [$said, $small] = self::factsIn($this->withoutNames(self::withoutSaidNumbers($sentence, array_map(fn (int $i): string => $this->lines[$i], $from))), $this->notes);
        $heard = $quiet = $days = [];
        foreach ($from as $i) {
            [$facts, $weak] = $this->heardIn($i);
            array_push($heard, ...$facts);
            array_push($quiet, ...$weak);
            array_push($days, ...self::weekdaysOf($this->lines[$i], self::languageOf($this->lines[$i], $this->call)));
        }
        $all = [...$heard, ...$quiet];
        $open = static fn (Fact $f, array $facts): array => array_filter($facts, static fn (Fact $h): bool => self::sameKind($f, $h) && ! self::isIn($h, $said));
        foreach ($said as $f) {
            if (self::isSmall($f) && ! self::isIn($f, $all) && array_any($open($f, $heard), static fn (Fact $h): bool => self::isSmall($h) && $h->unit === $f->unit)) {
                return true;
            }
            if ($this->isChangedLater($f, $from, $said)) {
                return true;
            }
        }
        $parts = static fn (array $facts): array => array_filter($facts, static fn (Fact $f): bool => $f->kind === 'percent');
        foreach ($parts($small) as $f) {
            if ($parts($all) !== [] && ! self::isIn($f, $all)) {
                return true;
            }
        }
        $named = self::weekdaysOf($sentence, $this->notes);

        return $days !== [] && $named !== [] && array_diff($named, $days) !== [] && array_diff($days, $named) !== [];
    }

    /**
     * Whether a later one of the lines gives another number close to [$fact], or another day of its month, that the
     * sentence does not say: 475 and then "I can do 425", "the 28th of January" and then "fine, the 25th".
     *
     * @param  list<int>  $from
     * @param  list<Fact>  $said
     */
    private function isChangedLater(Fact $fact, array $from, array $said): bool
    {
        $value = Text::number($fact->value);
        $day = $fact->kind === 'date' && preg_match('/^(\d{1,2})-(\d{1,2})$/', Text::str($fact->value), $m) === 1 ? [(int) $m[1], $m[2]] : null;
        if ($day === null && (! in_array($fact->kind, ['amount', 'number', 'percent'], true) || $value === null || $value <= 0)) {
            return false;
        }
        $isIt = static fn (Fact $f): bool => self::isIn($fact, [$f]);
        $isNext = static fn (Fact $f): bool => ! self::isIn($f, $said) && ($day !== null
            ? ($f->kind === 'date' && (int) Text::str($f->value) !== $day[0] && preg_match('/^(\d{1,2})(?:-(\d{1,2}))?$/', Text::str($f->value), $n) === 1 && ($n[2] ?? $day[1]) === $day[1])
            : (($f->kind === $fact->kind || (in_array($f->kind, ['amount', 'number'], true) && in_array($fact->kind, ['amount', 'number'], true)))
                && ($f->unit === $fact->unit || $f->unit === null || $fact->unit === null) && $value >= 100 && Text::number($f->value) !== null
                && ! Text::same($f->value, $value) && abs(Text::number($f->value) - $value) <= $value * self::CLOSE));
        $first = array_find($from, fn (int $i): bool => array_any(array_merge(...$this->heardIn($i)), $isIt));

        return $first !== null && array_any($from, fn (int $i): bool => $i > $first && ! array_any(array_merge(...$this->heardIn($i)), $isIt) && array_any($this->heardIn($i)[0], $isNext));
    }

    /** @return list<string> */
    private static function weekdaysOf(string $text, string $lang): array
    {
        $facts = array_merge(...array_map(static fn (string $l): array => KeyFacts::read($text, $l), $lang === 'ur-Latn' ? ['ur-Latn', 'en'] : [$lang]));

        return array_values(array_unique(array_map(static fn (Fact $f): string => Text::str($f->value), array_filter($facts, static fn (Fact $f): bool => $f->kind === 'weekday'))));
    }

    /**
     * The numbers of line [$i] that its speaker takes back at once, each with the one that comes in its place:
     * "200... no, 300", "not the fifteenth, the fifth".
     *
     * @return list<array{0: Fact, 1: Fact}>
     */
    private function takenBack(int $i): array
    {
        $facts = array_merge(...$this->heardIn($i));
        usort($facts, static fn (Fact $a, Fact $b): int => $a->start <=> $b->start);
        $out = [];
        foreach ($facts as $n => $f) {
            $next = $facts[$n + 1] ?? null;
            if ($next !== null && $next->start >= $f->end && (self::sameKind($f, $next) || self::sameDay($next, $f) || $next->kind === 'date') && ! KeyFacts::same($f, $next)
                && preg_match(self::NO, mb_substr($this->lines[$i], $f->end, $next->start - $f->end)) === 1) {
                $out[] = [$f, $next];
            }
        }

        return $out;
    }

    /** A count, a version, a number of pages: said once, it is often named again without its line. */
    private static function isSmall(Fact $fact): bool
    {
        $v = Text::number($fact->value);

        return $fact->kind === 'number' && $v !== null && abs($v) < 100;
    }

    /** As a plain number too: "at three" said somewhere is no reason to believe "3 pages". */
    private function isSaidAnywhere(Fact $fact): bool
    {
        return array_any(array_keys($this->lines), fn (int $i): bool => array_any(array_merge(...$this->heardIn($i)), static fn (Fact $f): bool => $f->kind === 'number' && KeyFacts::same($fact, $f)));
    }

    /**
     * Whether one of the lines says [$fact] in short, with what it leaves out nearby: "down to 2.1" after "3.4 percent",
     * "the pictures by the fifteenth" after "10 February", "I could live with seventy-three" after "78,000 dollars". This
     * only ever proves a number: what a bare number is worth nobody can tell from it alone. A number that counts something is
     * short for nothing: "16 pages" beside "24,000" is no 16,000.
     *
     * @param  list<int>  $from
     * @param  list<Fact>  $back  what was taken back at once
     */
    private function isSaidShort(Fact $fact, array $from, array $back): bool
    {
        $value = Text::number($fact->value);
        [$bare, $nearby] = match (true) {
            $fact->kind === 'percent' => [$value, static fn (Fact $f): bool => $f->kind === 'percent'],
            $fact->kind === 'date' && preg_match('/^(\d{1,2})-(\d{1,2})$/', Text::str($fact->value), $m) === 1 => [(int) $m[1],
                static fn (Fact $f): bool => ($f->kind === 'date' && str_ends_with(Text::str($f->value), '-'.$m[2])) || ($f->kind === 'month' && Text::str($f->value) === $m[2])],
            in_array($fact->kind, ['amount', 'number'], true) && $value !== null && $value >= 1000 && fmod((float) $value, 1000.0) === 0.0 && $value < 1_000_000 => [$value / 1000,
                // "Thousand" alone is no price: "bring fifteen" and "thousand things to do" are not fifteen thousand.
                static fn (Fact $f): bool => in_array($f->kind, ['amount', 'number'], true) && Text::number($f->value) > 1000 && Text::number($f->value) < 1_000_000],
            default => [null, null],
        };
        if ($bare === null || $nearby === null) {
            return false;
        }

        return array_any($from, fn (int $i): bool => array_any(array_merge(...$this->heardIn($i)), fn (Fact $f): bool => $f->unit === null && in_array($f->kind, ['number', 'date'], true) && Text::same($f->value, $bare) && ! in_array($f, $back, true) && ! $this->countsIn($i, $f))
            && array_any(range(max(0, $i - self::NEAR), min(count($this->lines) - 1, $i + self::NEAR)), fn (int $n): bool => array_any($this->everythingIn($n), $nearby)));
    }

    /** [$fact] of line [$i] counts something: "16 pages". A line in Latin letters is read as Roman Urdu and as English. */
    private function countsIn(int $i, Fact $fact): bool
    {
        $lang = self::languageOf($this->lines[$i], $this->call);

        return array_any($lang === 'ur-Latn' ? [$lang, 'en'] : [$lang], fn (string $l): bool => (new Reader($this->lines[$i], $l))->counts($fact));
    }

    /** @return list<Fact> what line [$i] says, its months too */
    private function everythingIn(int $i): array
    {
        return $this->all[$i] ??= [...array_merge(...$this->heardIn($i)), ...array_values(array_filter(KeyFacts::read($this->lines[$i], self::languageOf($this->lines[$i], $this->call)), static fn (Fact $f): bool => $f->kind === 'month'))];
    }

    /** @return array{0: list<Fact>, 1: list<Fact>} */
    private function heardIn(int $i): array
    {
        return $this->heard[$i] ??= self::factsIn($this->lines[$i], self::languageOf($this->lines[$i], $this->call), parts: false);
    }

    /**
     * The currencies named anywhere in the call, with an amount or alone ("in riyals, please"), each once.
     *
     * @return list<string>
     */
    public function currencies(): array
    {
        if ($this->currencies !== null) {
            return $this->currencies;
        }
        $named = [];
        foreach ($this->lines as $n => $line) {
            $lang = self::languageOf($line, $this->call);
            $book = Book::for($lang);
            $toks = Text::tokens($line, $lang);
            foreach (array_keys($toks) as $i) {
                $hit = $book->at('currency', $toks, $i, $lang === 'ar');
                $dual = $hit === null ? $book->at('currency_dual', $toks, $i) : null;
                if ($hit !== null || $dual !== null) {
                    $named[(string) ($hit[0] ?? $dual[0][0])] = true;
                } elseif (isset($book->lateMoney['words'][$toks[$i]->word])) { // "32,000 reels" names riyals, "30 reels" does not
                    foreach ($this->heardIn($n)[0] as $f) {
                        $named += $f->kind === 'amount' && $f->unit !== null ? [$f->unit => true] : [];
                    }
                }
            }
        }

        return $this->currencies = array_keys($named);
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
            if (KeyFacts::same($fact, $f) || self::sameHour($fact, $f) || self::sameHour($f, $fact) || self::sameDay($fact, $f) || self::sameDay($f, $fact)) {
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

    /** "The twentieth" and "20", "the 10th" and "it is the 10": a day is often said or written as a plain number. */
    private static function sameDay(Fact $date, Fact $number): bool
    {
        return $date->kind === 'date' && $number->kind === 'number' && $number->unit === null && Text::str($date->value) === Text::str($number->value);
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
     * The facts of a text, and the weak ones, words that are often no number (دو is "two" and "give"): these only ever
     * prove a number, "two pages" → "2 pages". Without [$parts] so does the "half" of "half upfront and half on delivery":
     * it is 50%, and never what another percent should have been.
     *
     * @return array{0: list<Fact>, 1: list<Fact>}
     */
    private static function factsIn(string $text, string $lang, bool $parts = true): array
    {
        $reader = new Reader($text, $lang);
        [$all, $quiet] = $reader->factsAndWeak();
        if ($lang === 'ur-Latn') {
            [$english, $weak] = (new Reader($text, 'en'))->factsAndWeak();
            $all = self::withEnglish($reader, $all, $english);
            array_push($quiet, ...$weak);
        }
        // "Half upfront" is 50%. Not in a line with a percent of its own: "30% upfront, and change half of the text".
        foreach (array_any($all, static fn (Fact $f): bool => $f->kind === 'percent') ? [] : $reader->toks as $i => $t) {
            $k = $reader->look($i);
            if ($k !== null && in_array($k[0], ['half', 'quarter', 'part'], true) && ! array_any($all, static fn (Fact $f): bool => $t->start >= $f->start && $t->end <= $f->end)) {
                $quiet[] = new Fact('percent', Text::tidy($k[1] * 100), text: $t->text);
            }
        }
        if (! $parts) {
            array_push($quiet, ...array_filter($all, static fn (Fact $f): bool => self::isPart($reader, $f)));
            $all = array_filter($all, static fn (Fact $f): bool => ! self::isPart($reader, $f));
        }
        $counted = static fn (array $facts): array => array_values(array_filter($facts, static fn (Fact $f): bool => in_array($f->kind, KeyFacts::COUNT, true)));

        return [$counted($all), $counted($quiet)];
    }

    /** "Half", "a third", نصف: a percent said as a part of the payment. */
    private static function isPart(Reader $reader, Fact $fact): bool
    {
        $book = Book::for($reader->lang);

        return $fact->kind === 'percent' && array_any($reader->toks, static fn (Token $t, int $i): bool => $t->start === $fact->start
            && Text::same($book->at('payment_part', $reader->toks, $i, $reader->lang === 'ar')[0][1] ?? null, $fact->value));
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
     * April must not turn "15 April" into a lone 15. So does a project called "15", "50,000" or "7 Days": nobody could
     * tell it from a number of the bullet.
     */
    private function withoutNames(string $text): string
    {
        foreach ($this->names as $name) {
            $name = trim($name);
            $facts = mb_strlen($name) >= 2 ? self::factsIn($name, $this->notes)[0] : [];
            if ($facts !== [] && preg_match('/\p{L}/u', str_replace(array_map(static fn (Fact $f): string => $f->text, $facts), '', $name)) === 1) {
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
