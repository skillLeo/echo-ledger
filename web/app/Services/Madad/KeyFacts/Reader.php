<?php

namespace App\Services\Madad\KeyFacts;

use Closure;

/**
 * Reads the key facts of one line. The same rules as the reader of the relay and the desktop (services/madad-core); every
 * reader passes the shared table key_facts.json. It only reads: it never changes a word that was heard.
 *
 * @phpstan-type Look array{0: string, 1: int|float, 2: bool, 3: bool}
 * @phpstan-type NumberRead array{value: int|float, next: int, also: list<array{0: string, 1: int|float}>, size: int|float, range: int|float, bare: bool}
 * @phpstan-type Got array{0: Fact|null, 1: int}|null
 */
final class Reader
{
    use OneBreath;
    use TwoPieces;

    private const TEEN_FIRST = ['احد', 'احدي', 'اثنا', 'اثني', 'اثنتا', 'اثنتي', 'ثنتا'];

    private const ORDINAL = ['st', 'nd', 'rd', 'th'];

    private const PRICES = ['amount', 'number', 'percent'];

    private const COUNTED = ['amount', 'number', 'percent', 'duration'];

    /** The longest number phrase, in words: "nine hundred and ninety nine billion nine hundred ..." has 26. */
    private const LONGEST = 40;

    /** A comma, a full stop or another mark that ends a part of a sentence. */
    private const MARK = '/[,،.!?؟;؛:۔]/u';

    /** The same, a line break and an open end too: a new part of the line begins behind it. */
    private const PART = '/[,،.!?؟;؛:۔…\n]/u';

    public readonly string $lang;

    /** @var list<Token> */
    public readonly array $toks;

    private readonly Book $b;

    private readonly int $n;

    /** The token after the last fact. */
    private int $used = 0;

    /** @var array<string, Look|null> */
    private array $looks = [];

    /** @var array<string, NumberRead|null> */
    private array $numbers = [];

    /**
     * What the whole line says about one word of it, found once: every word asks, and a line can be long.
     *
     * @var array{question: bool, until: int, english: array<int, true>}|null
     */
    private ?array $whole = null;

    public function __construct(public readonly string $text, string $lang)
    {
        $this->lang = Book::language($lang);
        $this->b = Book::for($lang);
        $this->toks = $this->joinCut(array_map(fn (Token $t): Token => $this->b->isOther($t->text)
            ? new Token($t->text, $t->word.Book::OTHER, $t->start, $t->end, $t->gap, $t->latin) // no list has it like this
            : $t, Text::tokens($text, $this->lang)));
        $this->n = count($this->toks);
    }

    /**
     * The number words that an engine cut in two, in one piece again: اکی آون ہزار is 51,000, "for ty percent" 40.
     *
     * @param  list<Token>  $toks
     * @return list<Token>
     */
    private function joinCut(array $toks): array
    {
        for ($i = 0; $i + 1 < count($toks); $i++) {
            if ($this->isCut($toks, $i)) {
                [$x, $y] = [$toks[$i], $toks[$i + 1]];
                $text = mb_substr($this->text, $x->start, $y->end - $x->start, 'UTF-8');
                array_splice($toks, $i, 2, [new Token($text, self::oneWord($x->word, $y->word), $x->start, $y->end, $x->gap, $x->latin)]);
            }
        }

        return $toks;
    }

    /**
     * Only in front of a hundred, a thousand or a unit, unless the second piece is no word (تری سٹھ لوگ), and never when both
     * pieces are numbers: نو اسی is nine, eighty.
     *
     * @param  list<Token>  $toks
     */
    private function isCut(array $toks, int $i): bool
    {
        [$x, $y, $then] = [$toks[$i], $toks[$i + 1], $toks[$i + 2] ?? null];
        if ($x->latin !== $y->latin || mb_strlen($x->word) < 2 || mb_strlen($y->word) < 2 || Text::strip($y->gap) !== '') {
            return false;
        }
        $isNumber = static fn (Words $l, string $w): bool => isset($l->value[$w]) || isset($l->hundreds[$w]) || isset($l->hundred[$w]) || isset($l->scale[$w]);
        $cut = static fn (Words $l): bool => ($l->value[self::oneWord($x->word, $y->word)] ?? 0) >= 10
            && (! $isNumber($l, $y->word) || (! $isNumber($l, $x->word) && ! isset($l->cutNotFirst[$x->word])));
        $own = ! $x->latin || ! in_array($this->lang, ['ar', 'ur', 'en'], true);
        if (! ($own && $cut($this->b->words)) && ! ($x->latin && $cut($this->b->en))) {
            return false;
        }
        if (isset($this->b->words->cutEnd[$y->word])) {
            return true;
        }
        if ($then === null || Text::strip($then->gap) !== '') {
            return false;
        }
        $scale = static fn (Words $l): bool => isset($l->hundred[$then->word]) || isset($l->scale[$then->word]);

        return $scale($this->b->words) || ($then->latin && $scale($this->b->en))
            || array_any(['currency', 'percent', 'duration'], fn (string $list): bool => $this->b->at($list, $toks, $i + 2, $this->lang === 'ar') !== null);
    }

    /** Inside a word a long آ is a plain one: آون in اکیاون. */
    private static function oneWord(string $x, string $y): string
    {
        return $x.(str_starts_with($y, 'آ') ? 'ا'.substr($y, strlen('آ')) : $y);
    }

    private function word(int $i): string
    {
        return $this->toks[$i]->word ?? '';
    }

    private static function small(string $word): bool
    {
        return $word === 'a' || $word === 'an';
    }

    /** The word stands right behind the one before: nothing but a space between. */
    private function joined(int $i): bool
    {
        return isset($this->toks[$i]) && Text::strip($this->toks[$i]->gap) === '';
    }

    /** @return array{0: mixed, 1: int}|null */
    private function at(string $list, int $i, bool $strip = false): ?array
    {
        return $this->b->at($list, $this->toks, $i, $strip);
    }

    /** @param  list<string>  $lists */
    private function isAny(array $lists, int $i, bool $strip = false): bool
    {
        return array_any($lists, fn (string $list): bool => $this->at($list, $i, $strip) !== null);
    }

    /** @return array{question: bool, until: int, english: array<int, true>} */
    private function whole(): array
    {
        if ($this->whole === null) {
            $places = array_keys($this->toks);
            $english = [];
            foreach ($this->toks as $t) {
                $v = $t->latin ? $this->b->en->value[$t->word] ?? null : null;
                if ($v !== null && $v < 10 && Text::isWhole($v)) {
                    $english[(int) $v] = true;
                }
            }
            $this->whole = [
                'question' => preg_match('/[?؟]'.Text::SPACE.'*$/u', $this->text) === 1,
                'until' => array_find($places, fn (int $n): bool => $this->at('until', $n) !== null) ?? PHP_INT_MAX,
                // the English numbers from one to nine that stand in the line
                'english' => $english,
            ];
        }

        return $this->whole;
    }

    // ---- one word -> what it can be inside a number

    /**
     * What a word can be inside a number: digits, value, teen, hundred, hundreds, scale, dual, joined, times, part, less,
     * before_part, half, quarter, point, and or small; its number; whether "and" was written inside it (وخمسين); and
     * whether "to", "for" or "with" was (لعشر, بعشرة): then a number of its own begins, من خمس لعشر is five to ten.
     *
     * [$ahead]: how many more words may be asked about this one. ڈیر عرب روپے asks about عرب, and that about روپے.
     *
     * @return Look|null
     */
    public function look(int $i, int $ahead = 2): ?array
    {
        $key = $i.' '.$ahead;
        if (! array_key_exists($key, $this->looks)) {
            $this->looks[$key] = isset($this->toks[$i]) ? $this->lookUp($i, $this->toks[$i], $ahead) : null;
        }

        return $this->looks[$key];
    }

    /** @return Look|null */
    private function lookUp(int $i, Token $t, int $ahead): ?array
    {
        if ($this->isAgain($i) || ($i > 0 && $this->isAgain($i - 1))) {
            return null;
        }
        if (Text::startsWithDigit($t->word)) {
            return ['digits', 0, false, false];
        }
        if ($this->at('percent', $i) !== null) { // بالمية is "percent", not "with a hundred"
            return null;
        }
        foreach ($this->lists($i) as $l) {
            // لست ساعات is "for six hours", لست موافق "I am not"
            $prefixes = $l->lang === 'ar' && ! ($this->b->has('not', $t->word) && ! $this->unitAt($i + 1));
            // كمية is a quantity, and nobody writes "like a hundred" so
            $forms = [['', $t->word], ...($prefixes ? array_filter(Text::arabicPrefixes($t->word), static fn (array $form): bool => ! str_starts_with($form[0], 'ك')) : [])];
            $slips = array_filter(array_map(static fn (array $form): array => [$form[0], $l->slip($form[1])], $forms), static fn (array $form): bool => $form[1] !== null);
            foreach ([...$forms, ...$slips] as [$front, $w]) {
                $k = $this->find($l, $front, (string) $w, $i, $ahead);
                if ($k !== null) {
                    return [...$k, ! in_array($front, ['', 'و', 'ال', 'وال'], true)];
                }
            }
        }

        return self::small($t->word) ? ['small', 0, false, false] : null;
    }

    /** الفان وخمسمية is 2,500: a van is not followed by "and five hundred". */
    private function hundredsWithAnd(int $i, int $ahead): bool
    {
        $n = $this->word($i) === 'و' ? $i + 1 : $i;
        if ($i >= $this->n || ($n === $i && ! str_starts_with($this->word($i), 'و')) || ! $this->joined($i)) {
            return false;
        }
        $v = self::readDigits(preg_replace('/^و+/u', '', $this->word($n)))[0] ?? ($ahead > 0 ? $this->look($n, $ahead - 1)[1] ?? 0 : 0);

        return $v >= 100 && $v < 1000;
    }

    /**
     * دوبارہ, "again", as an engine writes it that puts digits for numbers: "2 بارہ". Not two at twelve o'clock, and two words may
     * be a number: "room دو بارہ".
     */
    private function isAgain(int $i): bool
    {
        return $this->word($i) === '2' && $this->lang === 'ur' && $this->word($i + 1) === 'باره' && $this->joined($i + 1)
            && $this->at('clock_after', $i + 2) === null && ! $this->unitAt($i + 2) && ! $this->thingAfter($i + 1) && ! $this->isSize($i + 2);
    }

    /** A hundred, a thousand, a lakh: "2 بارہ ہزار" is two or twelve thousand, and not "a thousand again". */
    private function isSize(int $i): bool
    {
        $w = $this->word($i);

        return $i < $this->n && array_any($this->lists($i), static fn (Words $l): bool => isset($l->hundred[$w]) || isset($l->scale[$w]));
    }

    /**
     * A half or a quarter spoken in front of digits: ساڑھے 6,000 is 6,500, and so is ساڑھے 6,500, where the engine wrote the whole number
     * behind its first word.
     */
    private static function withPart(float $digits, float $part): float
    {
        foreach ([1e7, 1e5, 1e3, 1e2] as $scale) {
            $rest = fmod($digits, $scale);
            if ($digits >= $scale && ($rest === 0.0 || $rest === ($part < 0 ? 1 + $part : $part) * $scale)) {
                return $rest === 0.0 ? $digits + $part * $scale : $digits;
            }
        }

        return $digits + $part;
    }

    /**
     * The word lists a word is looked up in.
     *
     * @return non-empty-list<Words>
     */
    private function lists(int $i): array
    {
        if (! $this->toks[$i]->latin) {
            return [$this->b->words];
        }

        return in_array($this->lang, ['ar', 'ur', 'en'], true) ? [$this->b->en] : [$this->b->words, $this->b->en];
    }

    /**
     * One form of word [$i] in one list; [$front] is what Arabic wrote in front of it.
     *
     * @return array{0: string, 1: int|float, 2: bool}|null
     */
    private function find(Words $l, string $front, string $w, int $i, int $ahead): ?array
    {
        $and = str_starts_with($front, 'و');
        if (str_ends_with($front, 'ال') && Text::same($l->value[$w] ?? null, 1)) {
            return null; // الوحدة = the unit, الواحد = each one
        }
        if ($l->lang === 'ar' && in_array($w, self::TEEN_FIRST, true) && in_array($this->word($i + 1), ['عشر', 'عشره'], true)) {
            return ['teen', str_starts_with($w, 'احد') ? 11 : 12, $and];
        }
        // Only the word itself is looked at: in a line of nothing else each one would ask all those before it.
        $part = static fn (string $w): bool => self::small($w) || isset($l->half[$w]) || isset($l->hundred[$w]) || isset($l->prefixPart[$w]);
        $behind = fn (): bool => $this->afterNumber($i, $l) || ($i > 0 && $this->joined($i) && $part($this->word($i - 1)));
        if (((isset($l->scaleBehind[$w]) && ! $behind()) || (isset($l->dualOrThing[$w]) && ! str_contains($this->toks[$i]->text, 'أ') && ! $this->hundredsWithAnd($i + 1, $ahead)))
            && ! $this->isAny(['currency', 'percent'], $i + 1)) {
            return null;
        }
        $v = $l->value[$w] ?? null;
        if ($v !== null) {
            return ['value', $v, $and];
        }
        foreach (['hundreds' => $l->hundreds, 'scale' => $l->scale, 'dual' => $l->dual, 'joined' => $l->joined, 'times' => $l->times, 'part' => $l->partAfter] as $kind => $table) {
            if (isset($table[$w])) {
                return [$kind, $table[$w], $and];
            }
        }
        if (isset($l->hundred[$w]) && (! isset($l->hundredAfter[$w]) || $this->afterNumber($i, $l) || $this->isAny(['currency', 'percent'], $i + 1))) {
            return ['hundred', 100, $and];
        }
        $next = fn (): string => $ahead > 0 ? $this->look($i + 1, $ahead - 1)[0] ?? '' : '';
        if (isset($l->beforeScale[$w]) && in_array($next(), ['hundred', 'scale'], true)) {
            return ['value', $l->beforeScale[$w], $and];
        }
        if (isset($l->withBeforeScale[$w]) && ! ($i > 0 && isset($l->withNotBehind[$this->word($i - 1)])) && in_array($next(), ['hundred', 'scale'], true)) {
            return ['value', $l->withBeforeScale[$w], false];
        }
        if ($front !== '') {
            return null;
        }
        if (isset($l->scaleAfter[$w])) {
            if ($this->isNumberBehind($i)) {
                return ['scale', $l->scaleAfter[$w], false];
            }
            if ($this->isAny(['currency', 'percent'], $i + 1)) {
                return ['dual', 2 * $l->scaleAfter[$w], $and]; // ألفا ريال: two thousand
            }
        }
        if (isset($l->englishBeside[$w])) {
            // فور هندرد, تونتي فور, ون پوائنٹ فائیو; and فور التوقيع is "upon signing"
            $tens = $l->value[$this->word($i - 1)] ?? 0;
            $behind = $i > 0 && $this->isEnglishWord($i - 1) && (($tens >= 20 && $tens <= 90) || isset($l->point[$this->word($i - 1)]))
                && $this->joined($i) && ! str_starts_with($this->word($i + 1), 'ال');
            if ($behind || $this->isEnglishWord($i + 1)) { // never beside ألف: تو ألف is "a thousand, just now"
                return ['value', $l->englishBeside[$w], false];
            }
        }
        if (isset($l->scaleBeforeMoney[$w]) && $this->afterNumber($i, $l)
            && ($this->at('currency', $i + 1) !== null || in_array($next(), ['value', 'digits'], true))) {
            return ['scale', $l->scaleBeforeMoney[$w], false];
        }
        if (isset($l->prefixPart[$w])) {
            // ساڑھی with another last letter is a sari, ساری is "all"
            $all = isset($l->partOrAll[$w]) && (self::readDigits($this->word($i + 1))[0] ?? 0) >= 100;

            return $all || ($l->lang === 'ur' && preg_match('/[یي]$/u', $this->toks[$i]->text)) ? null : ['before_part', $l->prefixPart[$w], false];
        }

        return match (true) {
            isset($l->less[$w]) => ['less', 0, false],
            isset($l->half[$w]) => ['half', 0.5, false],
            isset($l->quarter[$w]) => ['quarter', 0.25, false],
            isset($l->point[$w]) => ['point', 0, false],
            // ٹو ہنڈرڈ اینڈ ففٹی: the English "and", only between two English number words
            isset($l->and[$w]), isset($l->englishAnd[$w]) && $i > 0 && $this->isEnglishNumber($i - 1) && $this->isEnglishNumber($i + 1) => ['and', 0, false],
            default => null,
        };
    }

    /** An English number word in other letters stands there: فيفتي, ہنڈرڈ, پوائنٹ. */
    private function isEnglishWord(int $i): bool
    {
        return isset($this->toks[$i]) && ! $this->toks[$i]->latin && isset($this->b->words->english[$this->word($i)]);
    }

    /** The same, or one of those that are ordinary words too: ون, فور. */
    private function isEnglishNumber(int $i): bool
    {
        return $this->isEnglishWord($i) || isset($this->b->words->englishBeside[$this->word($i)]);
    }

    /** The word before is a number or the end of one, with nothing but a space between: مئة وخمسين ألفا. */
    private function isNumberBehind(int $i): bool
    {
        return $i > 0 && $this->joined($i) && in_array($this->look($i - 1, 0)[0] ?? '', ['digits', 'value', 'teen', 'hundred', 'hundreds'], true);
    }

    /** "fourteen five hundred": the number so far counts thousands. Only in English, and never in "twenty five hundred". */
    private function isThousandAndHundred(int $i, int $j, int|float|null $cur, int|float $v): bool
    {
        return $cur !== null && $this->lists($j)[0]->lang === 'en' && ! Text::startsWithDigit($this->word($i)) && $this->joined($j) && $v >= 1 && $v < 10
            && (($cur >= 10 && $cur < 20) || ($cur >= 20 && $cur < 100 && Text::mod($cur, 10) != 0)) && ($this->look($j + 1)[0] ?? '') === 'hundred';
    }

    /** 5.30 as an hour, half past five. As a number it is 5.3. */
    private function hourWithDot(int $i): int|float|null
    {
        return preg_match('/^(\d{1,2})\.(\d{2})$/', $this->word($i), $m) === 1 && (int) $m[1] <= 24 && (int) $m[2] < 60 ? (int) $m[1] + (int) $m[2] / 60 : null;
    }

    /**
     * "five oh five" is 5:05, when "at" or a part of the day stands beside it: the minutes and the next token.
     *
     * @return array{0: int|float, 1: int}|null
     */
    private function afterOh(int $i, int|float $value, int $j): ?array
    {
        if ($this->lang !== 'en' || $this->word($j) !== 'oh' || ! self::isHour($value)) {
            return null;
        }
        $k = $this->look($j + 1);
        $day = in_array($this->word($j + 2), ['am', 'pm', 'a.m', 'p.m'], true) || $this->partOfDay($j + 2) !== null;

        return $k !== null && $k[0] === 'value' && $k[1] >= 1 && $k[1] < 10 && ($day || $this->word($i - 1) === 'at') ? [$k[1], $j + 2] : null;
    }

    /** The word is آلاف, ہزاروں or "thousands", also with a letter in front: بآلاف. */
    private function isPlural(int $i): bool
    {
        $word = $this->word($i);

        return array_any($this->lists($i), static fn (Words $l): bool => isset($l->scalePlural[$word])
            || ($l->lang === 'ar' && array_any(Text::arabicPrefixes($word), static fn (array $form): bool => isset($l->scalePlural[$form[1]]))));
    }

    /** The word before is a number word but for one letter: خمشة. */
    private function isLikeANumberBefore(int $i): bool
    {
        $word = $this->word($i - 1);

        return $this->isUnknownBefore($i) && array_any(array_keys($this->b->words->value), static fn (int|string $k): bool => mb_strlen((string) $k) >= 4
            && mb_substr((string) $k, 0, 1) === mb_substr($word, 0, 1) && Text::oneSlip((string) $k, $word));
    }

    /**
     * أحد عشر ألف ريال وخمسمئة ريال is one price, 11,500: the hundreds behind a thousand and its coin. خمسة آلاف ريال وخمسمية توصيل
     * is two, something stands behind the second.
     *
     * @return array{0: int|float, 1: int}|null
     */
    private function withHundreds(int|float $value, string $unit, int $j): ?array
    {
        $and = $this->lang === 'ar' && $value >= 1000 && Text::mod($value, 1000) == 0 ? $this->look($j) : null;
        if ($and === null || ! ($and[2] || $and[0] === 'and')) {
            return null;
        }
        $k = $and[0] === 'and' ? $j + 1 : $j;
        $n = $this->number($k);
        if ($n === null || ! Text::isWhole($n['value']) || $n['value'] < 100 || $n['value'] >= 1000 || ! $this->mayJoin($j) || ! $this->mayJoin($k)) {
            return null;
        }
        $same = $this->at('currency', $n['next']);
        $end = $n['next'] + ($same[1] ?? 0);

        return ($same === null || (string) $same[0] === $unit) && ($this->endsPart($end) || $this->at('per', $end) !== null || $this->b->has('whole_price', $this->word($end)))
            ? [$value + $n['value'], $end] : null;
    }

    /**
     * خمسة آلاف ريال وخمسمية ريال للتوصيل: 5,000 and 500 for the delivery, or 5,500 for it. Nobody can tell.
     *
     * @param  list<Fact>  $facts
     */
    private function onePriceOrTwo(array $facts): void
    {
        foreach ($this->lang === 'ar' ? array_slice($facts, 1) : [] as $n => $b) {
            $a = $facts[$n];
            [$x, $y] = [Text::number($a->value), Text::number($b->value)];
            [$last, $first, $end] = [$this->tokenAt($a->end - 1), $this->tokenAt($b->start), $this->tokenAt($b->end - 1)];
            if ($x === null || $y === null || $last === null || $first === null || $end === null) {
                continue;
            }
            $and = ($first === $last + 1 && ($this->look($first)[2] ?? false)) || ($first === $last + 2 && ($this->look($last + 1)[0] ?? '') === 'and');
            $same = $b->kind === 'number' || ($b->kind === 'amount' && $b->unit === $a->unit);
            $sizes = $x >= 1000 && Text::mod($x, 1000) == 0 && $y >= 100 && $y < 1000;
            if ($a->kind === 'amount' && $same && $sizes && $and && ! $this->endsPart($end + 1) && str_starts_with($this->word($end + 1), 'لل')) {
                $a->odd = $b->odd = true;
            }
        }
    }

    /**
     * Two numbers that nobody says one behind the other: together they are one, and the text alone does not say it for sure.
     *
     * @param  list<Fact>  $facts
     */
    private function neverTwo(array $facts): void
    {
        foreach (array_slice($facts, 1) as $n => $b) {
            $a = $facts[$n];
            [$x, $y] = [Text::number($a->value), Text::number($b->value)];
            [$last, $first, $end] = [$this->tokenAt($a->end - 1), $this->tokenAt($b->start), $this->tokenAt($b->end - 1)];
            if ($a->kind === 'number' && in_array($b->kind, ['number', 'amount'], true) && $x !== null && $y !== null && $last !== null && $first !== null && $end !== null
                && Text::isWhole($x) && Text::isWhole($y) && $x >= 1000
                && ($this->isHundredUnsaid($b, $x, $y, $last, $first, $end) || $this->isWordHundred($b, $x, $y, $last, $first))) {
                $a->odd = $b->odd = true;
            }
        }
    }

    /**
     * "2 crore. 10 lakh": neither piece of a number that a full stop cut in two is ever sure. The first one may be a weak word: بألف. خمسمية. The same
     * rules as `cut_by_a_stop` in services/madad-core/src/key_facts.rs.
     *
     * @param  list<Fact>  $facts
     * @param  list<Fact>  $weak
     */
    private function cutByAStop(array $facts, array $weak): void
    {
        foreach ($facts as $n => $b) {
            $before = $n > 0 ? $facts[$n - 1] : null;
            foreach ($weak as $w) {
                $before = $w->start < $b->start && ($before === null || $w->start >= $before->start) ? $w : $before;
            }
            if ($before !== null && $this->isCutByAStop($before, $b)) {
                $before->odd = $b->odd = true;
            }
        }
    }

    /**
     * "2 million. 500 thousand", "5,000. 600 riyals" and "5. thousand riyals": an engine writes a short break of the voice as a full stop. A word or a
     * coin between the two makes them two. In Arabic a comma does the same behind a number word; English and Urdu read "2 crore, 10 lakh" as one
     * number already.
     */
    private function isCutByAStop(Fact $a, Fact $b): bool
    {
        [$x, $y] = [Text::number($a->value), Text::number($b->value)];
        [$last, $first] = [$this->tokenAt($a->end - 1), $this->tokenAt($b->start)];
        $isSum = static fn (Fact $f): bool => in_array($f->kind, ['number', 'amount'], true) && ! $f->soft;
        if ($x === null || $y === null || $last === null || $first === null || ! $isSum($a) || ! $isSum($b) || ! Text::isWhole($x) || ! Text::isWhole($y)) {
            return false;
        }
        $and = $first === $last + 2 && $this->joined($first) && ($this->look($last + 1)[0] ?? '') === 'and';
        $gap = Text::strip($this->toks[$last + 1]->gap ?? '');
        $isComma = $this->lang === 'ar' && in_array($gap, [',', '،'], true) && ! Text::startsWithDigit($this->word($last));
        if ((! $and && $first !== $last + 1) || (! $isComma && preg_match('/^[.…۔]+$/u', $gap) !== 1)) {
            return false;
        }
        $k = $this->look($first);
        $itsWord = ($k[0] ?? '') === 'scale' && ! $k[2] && ! $and && $b->bare && $x >= 2 && $x < 1000;

        return $itsWord || $this->isWithItsWord($last, $first, $x, $b) || $this->fitsBelow($last, $x, $y, $isComma);
    }

    /** "2 crore 10. lakh": the ten has its word behind the full stop, and the reader may have read 2 crore 10 lakh already. */
    private function isWithItsWord(int $last, int $first, int|float $x, Fact $b): bool
    {
        [$k, $ones] = [$this->look($first), $this->oneNumber($last)];
        if (($k[0] ?? '') !== 'scale' || $k[2] || ! $b->bare || $first !== $last + 1 || Text::number($b->value) != $k[1] || $ones === null || $ones < 1 || $ones >= 100 || $x < $k[1]) {
            return false;
        }
        $whole = Text::mod($x, 1000) == $ones ? $x - $ones + $ones * $k[1] : $x;

        return Text::mod($whole, $k[1] * 100) == $ones * $k[1];
    }

    /**
     * Whether [y] fits below the last word of [x], which ends with word [last]: a lakh, thousands or five hundred behind a crore, fifty behind a thousand.
     * Nothing is said behind two and a half million, and behind a comma only what is not much smaller: "not thirty thousand, thirteen".
     */
    private function fitsBelow(int $last, int|float $x, int|float $y, bool $isComma): bool
    {
        $k = $this->look($last);
        $ofWord = in_array($k[0] ?? '', ['hundred', 'hundreds', 'scale', 'dual', 'joined'], true) ? $k[1] : null;
        $unit = Text::startsWithDigit($this->word($last)) ? ($x >= 1000 ? $x : null) : $ofWord;
        $size = $unit === null ? null : array_find([1e9, 1e7, 1e6, 1e5, 1e3, 1e2], static fn (float $size): bool => $unit >= $size && Text::mod($x, $size) == 0);

        return $size !== null && $y >= ($isComma ? min($size / 10, 1000) : 1) && $y < $size;
    }

    /**
     * "Four thousand five fifty" is 4,550 with its "hundred" left out, and no 4,005 and 50. In Arabic letters "five fifty" is 550 already. "In two
     * thousand five fifty people came" is a year and people.
     */
    private function isHundredUnsaid(Fact $b, float $x, float $y, int $last, int $first, int $end): bool
    {
        $inWords = ! Text::startsWithDigit($this->word($last)) && ! Text::startsWithDigit($this->word($first));
        $isYear = $x >= 1900 && $x < 2100 && $b->kind === 'number' && $this->thingAfter($end);
        $ones = Text::mod($x, 1000);

        return $first === $last + 1 && $this->joined($first) && $inWords && ! $isYear
            && ($ones == 0 ? $y >= 100 && $y < 1000 : $ones < 10 && $y >= 10 && $y < 100);
    }

    /**
     * "4000 and 5 hundred riyals": an engine that writes the thousands in digits and the hundred as a word. "4000 and 500 riyals" may be two
     * prices.
     */
    private function isWordHundred(Fact $b, float $x, float $y, int $last, int $first): bool
    {
        $and = ($first === $last + 2 && ($this->look($last + 1)[0] ?? '') === 'and') || ($first === $last + 1 && ($this->look($first)[2] ?? false));
        $inDigits = Text::startsWithDigit($this->word($last)) && Text::startsWithDigit($this->word($first)) && ! Text::startsWithDigit($this->word($first + 1));

        return $and && $inDigits && $b->kind === 'amount' && Text::mod($x, 1000) == 0 && (float) $this->word($first) * 100 === $y && $y < 1000;
    }

    /** السعر ريال 11500: a coin that belongs to no number before it, and the digits behind it count nothing. */
    private function isCoinInFront(int $i): bool
    {
        return Text::startsWithDigit($this->word($i)) && ! $this->thingAfter($i) && ! ($this->isUnknownBefore($i - 1) && $this->looksLikeNumber($this->word($i - 2)));
    }

    /** The word before is a number, with nothing but a space between. */
    private function afterNumber(int $i, Words $l): bool
    {
        $word = $this->word($i - 1);

        return $i > 0 && $this->joined($i) && (Text::startsWithDigit($word) || isset($l->value[$word]) || isset($l->beforeScale[$word]));
    }

    /** "two devices", دو کرسیاں, اسی لوگ (80 people; اسی alone is "this very"): a weak number right before what it counts. */
    private function countsThings(int $i): bool
    {
        return isset($this->countedBy($i)['numbers'][$this->word($i)]) && $this->thingAfter($i);
    }

    /** @return array{numbers: array<string, true>, words: array<string, true>, ends: list<string>, min: int, not: array<string, true>} */
    private function countedBy(int $i): array
    {
        return ($this->toks[$i]->latin && in_array($this->lang, ['ar', 'ur'], true) ? $this->b->en : $this->b->words)->counted;
    }

    /** Something that can be counted stands right behind word [$i]. */
    private function thingAfter(int $i): bool
    {
        if (! $this->joined($i + 1)) {
            return false;
        }
        $c = $this->countedBy($i);
        $next = $this->word($i + 1);

        return isset($c['words'][$next]) || (mb_strlen($next) >= $c['min'] && ! isset($c['not'][$next])
            && array_any($c['ends'], static fn (string $end): bool => str_ends_with($next, $end)));
    }

    /** Something that is counted stands right behind [$f]: "16 pages", not "sixteen without the photos". */
    public function counts(Fact $f): bool
    {
        $last = $this->tokenAt($f->end - 1);

        return $last !== null && $this->thingAfter($last);
    }

    /** A number word that is often an ordinary word: "one", ألف, دو. */
    public function isWeak(int $i): bool
    {
        $l = $this->lists($i)[0];
        $word = $this->toks[$i]->word;
        $forms = [$word, ...($l->lang === 'ar' ? array_column(Text::arabicPrefixes($word), 1) : [])];

        return ! $this->isSure($i) && (array_any($forms, static fn (string $w): bool => $l->isWeak($w))
            || (isset($l->weakFirst[$word]) && $this->beginsPart($i) && ! $this->endsPart($i + 1)));
    }

    /** اسّی with its double letter written is eighty, اسی may be "this very". */
    private function isSure(int $i): bool
    {
        return $this->lang === 'ur' && str_contains($this->toks[$i]->text, "\u{0651}");
    }

    /** A new part of the line begins at word [$i]. */
    public function beginsPart(int $i): bool
    {
        return $i === 0 || (isset($this->toks[$i]) && preg_match(self::PART, $this->toks[$i]->gap) === 1);
    }

    /** Nothing more of this part of the line stands at word [$i]. */
    public function endsPart(int $i): bool
    {
        return $i >= $this->n || $this->beginsPart($i);
    }

    // ---- a whole number phrase

    /**
     * The number that starts at token [$i]: its value, the token after it, other readings of the same words ("nine fifty"
     * = 950 or 9:50), the scale of its last part, what the first number of a range takes from it (1000 in "5 to 10,000"),
     * and whether it began with a scale: nothing readable stood in front of "thousand".
     *
     * @return NumberRead|null
     */
    public function number(int $i): ?array
    {
        return $this->phrase($i, true);
    }

    /**
     * [$commas]: may the number go on after a comma ("one million, two hundred thousand")? The look at the part behind a
     * comma ends at the next one: it must not start a look of its own, or every comma would double the work.
     *
     * @return NumberRead|null
     */
    private function phrase(int $i, bool $commas): ?array
    {
        $key = $i.($commas ? '' : ' one part');
        if (! array_key_exists($key, $this->numbers)) {
            $this->numbers[$key] = $this->readNumber($i, $commas, $this->namesAThing($i));
        }

        return $this->numbers[$key];
    }

    /**
     * [$thing]: the word at [$i] is the "one" of "this one".
     *
     * @return NumberRead|null
     */
    private function readNumber(int $i, bool $commas, bool $thing): ?array
    {
        $total = 0;
        $cur = null;
        $lastScale = null;
        $also = [];
        $j = $i;
        $saidAnd = false;
        $hundred = false;
        /** @var array{0: int, 1: int}|null $mark where the part after the last thousand began */
        $mark = null;
        /** @var array{0: int, 1: int|float, 2: int}|null $pair "ten fifteen": where the second number stands, and the first one */
        $pair = null;
        $spelled = $this->spelled($i);
        while ($j < $i + self::LONGEST) {
            $k = $this->look($j);
            if ($k === null) {
                $at = $j > $i && ! $saidAnd ? $this->scaleAfterOf($j, $cur) : null;
                if ($at === null) {
                    break;
                }
                $j = $at; // three quarters of a million

                continue;
            }
            [$kind, $v] = $k;
            $and = $k[2] || $saidAnd;
            // 5,000 ten-inch boxes; "this one fifty"; "one twenty foot container"
            $apart = $j === $i + 1 && ($kind === 'value' || $kind === 'teen')
                && ((! $and && $cur !== null && $cur >= 100 && Text::startsWithDigit($this->word($i))) || $thing || $this->footLong($j));
            if ($j > $i && ($k[3] || $apart || $this->hyphened($j) || ! $this->mayJoin($j, $commas && $cur === null ? $lastScale : null))) {
                break;
            }
            if ($j > $i && $cur === null && ! $and && $kind !== 'and' && ! $this->goesOn($j, $lastScale)) {
                break;
            }
            $next = $this->look($j + 1);
            $nextKind = $next[0] ?? '';
            if ($kind === 'and') {
                $digits = $nextKind === 'digits' && $cur === null && $this->digitsGoOn($j + 1, $lastScale);
                if (($total == 0 && $cur === null) || (! $digits && in_array($nextKind, ['', 'and', 'digits', 'before_part'], true))) {
                    break;
                }
                $saidAnd = true;
                $j++;

                continue;
            }
            if ($kind === 'small') { // a hundred, half a million, and a half
                $big = in_array($nextKind, ['hundred', 'scale', 'times'], true);
                if (! ($big || $nextKind === 'half' || $nextKind === 'quarter') || ($cur !== null && $cur != 0.5 && $big)) {
                    break;
                }
                $j++;

                continue;
            }
            // ten fifteen thousand = 10,000 to 15,000; two fifty thousand = 250,000
            if (($kind === 'hundred' || $kind === 'scale') && $cur !== null && $pair !== null && self::isRange($pair[1], $cur - $pair[1] * 100)) {
                [$j, $cur, $keep] = $pair;
                $also = array_slice($also, 0, $keep);
                break;
            }
            [$from, $had, $alsoHad] = [$saidAnd ? $j - 1 : $j, $cur !== null, count($also)];
            $step = 0;
            switch ($kind) {
                case 'digits':
                    $point = $j === $i ? $this->afterPoint($j) : null;
                    $read = $point !== null ? [$point, []] : self::readDigits($this->word($j));
                    if ($read === null || $cur !== null || ($total != 0 && $read[0] >= ($lastScale ?? 0))) {
                        break 2;
                    }
                    [$cur, $more] = $read;
                    array_push($also, ...$more);
                    $step = 1;
                    $spaced = $this->spacedThousands($j);
                    if ($spaced !== null) {
                        [$cur, $step] = $spaced;
                    }
                    $s = $this->toks[$j + 1] ?? null;
                    if ($step === 1 && $s !== null && in_array($s->word, ['k', 'm', 'mn', 'bn'], true) && ($s->gap === '' || $s->word === 'k')) {
                        $times = ['k' => 1000, 'bn' => 1000000000][$s->word] ?? 1000000;
                        if ($lastScale !== null && $times >= $lastScale) {
                            break 2; // 30k, 13k
                        }
                        $total += $read[0] * $times;
                        $cur = null;
                        $lastScale = $times;
                        $step = 2;
                    }
                    break;
                case 'teen':
                    if ($cur === null || Text::mod($cur, 100) == 0) {
                        $cur = ($cur ?? 0) + $v;
                        $step = 2;
                    }
                    break;
                case 'value':
                    if ($j === $i && $spelled !== null) {
                        [$cur, $step] = $spelled;
                        break;
                    }
                    if ($total == 0 && ! $and && $this->isThousandAndHundred($i, $j, $cur, $v)) {
                        $cur = $cur * 1000 + $v * 100; // fourteen five hundred is 14,500, twenty five hundred is 2,500
                        $step = 2;
                        break;
                    }
                    if ($cur !== null && $cur >= 100 && $nextKind === 'hundred') {
                        break; // five hundred and six hundred: two numbers, never 506
                    }
                    $gap = Text::strip($this->toks[$j]->gap);
                    $onlySpace = $gap === '' || ($gap === '-' && $v > 12 && $cur !== null && $cur < 20); // two-fifty; not "five-ten", "fifty-fifty"
                    $english = $j > 0 && $this->isEnglishNumber($j - 1) && $this->isEnglishNumber($j);
                    $new = $this->join($cur, $v, $and, $total, $onlySpace, $english, $this->toks[$j]->latin);
                    if ($new === null) {
                        break;
                    }
                    if ($cur !== null && $cur < 100 && $new >= 100) {
                        $pair = [$j, $cur, count($also)];
                    }
                    if ($pair !== null) { // nine fifty = 950, 9:50 or 9.50, and so on with "nine forty five"
                        [, $first, $keep] = $pair;
                        $rest = $new - $first * 100;
                        $also = array_slice($also, 0, $keep);
                        if ($first >= 1 && $first <= 12 && $rest < 60) {
                            $also[] = ['time', Text::tidy($first * 60 + $rest)];
                        }
                        $also[] = ['number', Text::tidy($first + $rest / 100)];
                    }
                    $cur = $new;
                    $step = 1;
                    break;
                case 'hundred':
                    if ($cur === null) {
                        $cur = 100;
                        $step = 1;
                    } elseif ($cur > 0 && $cur < 100 && ! $and) {
                        if ($mark !== null && $lastScale !== null && $cur * 100 >= $lastScale) { // ہزار بارہ سو: a thousand to twelve hundred
                            [$j, $keep] = $mark;
                            $cur = null;
                            $also = array_slice($also, 0, $keep);
                            break 2;
                        }
                        $cur *= 100;
                        $step = 1;
                    }
                    break;
                case 'times':
                    if ($total == 0 && ! $and && ($cur === null || $cur < 100)) { // two dozen, half a dozen, a dozen
                        $cur = ($cur ?? 1) * $v;
                        $step = 1;
                    }
                    break;
                case 'hundreds':
                    if ($cur === null) {
                        $cur = $v;
                        $step = 1;
                    }
                    break;
                case 'scale':
                case 'dual':
                case 'joined':
                    $size = match ($kind) {
                        'dual' => Text::floorDiv($v, 2),
                        'joined' => 1000,
                        'scale' => $v,
                    };
                    if ($lastScale === null || $size < $lastScale) {
                        if ($cur === null) {
                            $total += $v;
                            $lastScale = $size;
                            $step = 1;
                        } elseif ($kind === 'scale' && ! $k[2]) {
                            $total += $cur * $v;
                            $cur = null;
                            $lastScale = $size;
                            $step = 1;
                        }
                    } elseif ($cur !== null && $mark !== null) { // ثلاثين ألف، ثلاثطعش ألف: two numbers, never 30013
                        [$j, $keep] = $mark;
                        $cur = null;
                        $saidAnd = false;
                        $also = array_slice($also, 0, $keep);
                        break 2;
                    }
                    break;
                case 'part': // Arabic: خمسة ونص, مليون وربع
                    if ($and && $cur !== null) {
                        $cur += $v;
                        $step = 1;
                    } elseif ($and && $lastScale) {
                        $total += $v * $lastScale;
                        $again = $this->word($j + 1);
                        $step = str_starts_with($again, 'ال') && ($this->b->words->scale[mb_substr($again, 2)] ?? null) == $lastScale ? 2 : 1; // مليون ونص المليون
                    } elseif ($cur === null && $total == 0 && $this->hasThingAfter($j + 1)) {
                        $cur = $v;
                        $step = 1;
                    }
                    break;
                case 'less': // Arabic: خمسة إلا ربع, ألف إلا خمسين
                    // Nothing else is taken away: in ما دفع من 5000 إلا 2000 it is "only", and behind من a misheard إلى, "to". There both numbers stay as
                    // they are said, and they are a question
                    $clock = $i > 0 && $this->at('clock_before', $i - 1) !== null;
                    if ($next === null || $next[2]) {
                        break;
                    }
                    if ($clock && $cur !== null && $this->b->has('clock_third', $this->word($j + 1))) {
                        $cur -= 1 / 3;
                        $step = 2;
                    } elseif ($nextKind === 'part' && $cur !== null && ($clock || ! $this->isNotBefore($i))) {
                        $cur -= $next[1];
                        $step = 2;
                    } elseif ($clock && $cur !== null && Text::isWhole($cur) && $cur >= 1 && $cur <= 12 && $this->isMinutesBefore($i, $j + 1)) {
                        $cur -= $next[1] / 60; // الساعة خمسة إلا خمس دقايق
                        $step = 2;
                    } elseif ($nextKind === 'part' && $next[1] == 0.25 && $cur === null && $lastScale && $total < 100 * $lastScale
                        && ($this->endsPart($j + 2) || $this->at('currency', $j + 2) !== null) && ! $this->isNotBefore($i)) {
                        // ألفين إلا ربع is 1,750, only where the quarter can belong to nothing else: in خمسة آلاف إلا ربع المبلغ it is a quarter of the
                        // price, in عشرة آلاف إلا ربع ساعة one of an hour. Nobody says مية ألف إلا ربع for 99,750
                        $total -= $next[1] * $lastScale;
                        $j += 2;
                        break 2;
                    }
                    break;
                case 'before_part': // Urdu: سوا, ساڑھے, پونے
                    if ($cur === null && $next !== null) {
                        $digits = $nextKind === 'digits' ? self::readDigits($this->word($j + 1)) : null;
                        if ($nextKind === 'value' && $next[1] >= 1) {
                            $cur = $next[1] + $v;
                            $step = 2;
                        } elseif ($digits !== null) {
                            $cur = self::withPart($digits[0], $v);
                            $step = 2;
                        } elseif (($nextKind === 'hundred' || $nextKind === 'scale') && $v != 0.5) {
                            $cur = 1 + $v;
                            $step = 1;
                        }
                    }
                    $alone = $this->lists($j)[0]->prefixAlone[$this->word($j)] ?? null;
                    if ($cur === null && $alone !== null && ($this->hasThingAfter($j + 1) || $this->at('clock_after', $j + 1) !== null)) {
                        $cur = $alone; // سوا بجے = 1:15, پون گھنٹہ = 45 minutes
                        $step = 1;
                    }
                    break;
                case 'half':
                case 'quarter':
                    if ($kind === 'quarter' && ! $and && in_array($cur, [1, 2, 3], false)) {
                        $cur *= 0.25; // three quarters
                        $step = 1;
                    } elseif ($cur !== null && $and) {
                        $cur += $v;
                        $step = 1;
                    } elseif ($cur === null && $total != 0 && $and) {
                        if ($lastScale !== null) {
                            $total += $v * $lastScale;
                            $step = 1;
                        }
                    } elseif ($cur === null && $total == 0 && $this->hasThingAfter($j + 1)) {
                        $cur = $v;
                        $step = 1;
                    }
                    break;
                case 'point':
                    if ($cur === null && ($j !== $i || ($i > 0 && $this->b->has('point_not_after', $this->word($i - 1))))) {
                        break;
                    }
                    [$tail, $count] = $this->afterSpokenPoint($j + 1);
                    if (Text::allDigits($tail) && ($cur !== null || $this->hasUnitAfter($j + 1 + $count))) {
                        $cur = ($cur ?? 0) + (float) ('0.'.$tail);
                        $step = 1 + $count;
                    }
                    break;
            }
            if ($step === 0) {
                break;
            }
            if (! $had && $cur !== null && $lastScale !== null) {
                $mark = [$from, $alsoHad];
            }
            $hundred = $kind === 'hundred' || $kind === 'hundreds';
            $saidAnd = false;
            $j += $step;
        }
        if ($saidAnd) {
            $j--;
        }
        if ($cur !== null && $this->word($j) === 'k' && in_array($this->toks[$j]->gap, ['', ' '], true)) {
            if ($pair !== null && self::isRange($pair[1], $cur - $pair[1] * 100)) {
                [$j, $cur, $keep] = $pair; // ten fifteen K
                $also = array_slice($also, 0, $keep);
            } else {
                $total += $cur * 1000; // five hundred K
                $cur = null;
                $lastScale = 1000;
                $j++;
            }
        }
        // ایک لاکھ ستر is 170,000 and دو کروڑ بیس 2 crore 20 lakh: nobody says 100,070. ایک لاکھ ایک is a present, 100,001
        $at = $mark !== null && $this->joined($mark[0]) ? $this->look($mark[0]) : null;
        if ($at !== null && ! $at[2] && $at[0] !== 'and' && $cur !== null && Text::isWhole($cur) && $cur >= 2 && $cur < 100
            && ($lastScale == 100000 || $lastScale == 10000000 || ($lastScale == 1000000000 && str_starts_with($this->lang, 'ur')))) {
            $lastScale /= 100;
            $total += $cur * $lastScale;
            $cur = null;
        }
        if ($j === $i || ($cur === null && $total == 0)) {
            return null;
        }
        $value = Text::tidy($total + ($cur ?? 0));
        $size = $cur === null ? ($lastScale ?: 1) : 1;
        $first = $this->look($i)[0] ?? '';
        $round = static fn (int $s): bool => $value >= $s && Text::mod($value, $s) == 0;

        return [
            'value' => $value,
            'next' => $j,
            'also' => $also,
            'size' => $size,
            'range' => match (true) {
                $cur === null => $size,
                $hundred && $total == 0 => 100,
                $first === 'digits' && $j === $i + 1 && $round(1000) => $round(1000000) ? 1000000 : 1000,
                default => 1,
            },
            'bare' => $first === 'scale' || $first === 'hundred',
        ];
    }

    /** "ten fifteen", "thirty forty": two ends of a range, and not one number. */
    private static function isRange(int|float $first, int|float $second): bool
    {
        return $first < $second && $second <= 2 * $first;
    }

    /**
     * The digits said one by one behind a spoken point ("point seven five"), and how many words they take.
     *
     * @return array{0: string, 1: int}
     */
    private function afterSpokenPoint(int $j): array
    {
        $tail = '';
        for ($count = 0; $count < self::LONGEST - 1 && ($d = $this->look($j + $count)) !== null; $count++) {
            $digit = $d[0] === 'digits' || ($d[0] === 'value' && Text::isWhole($d[1]) && $d[1] < 100);
            if (! $digit || preg_match('/[,،.?!]/u', $this->toks[$j + $count]->gap)) {
                break;
            }
            // three point seventy five, ثلاثة فاصلة خمسة وسبعين
            $tens = static fn (int|float $v): bool => $v >= 20 && $v <= 90 && Text::mod($v, 10) == 0;
            $ones = static fn (int|float $v): bool => $v >= 1 && $v < 10;
            $last = $count > 0 ? $this->look($j + $count - 1) : null;
            $last = $last !== null && $last[0] === 'value' && ! $last[2] ? $last[1] : null;
            if ($last !== null && $d[0] === 'value' && ($d[2] ? $ones($last) && $tens($d[1]) : $tens($last) && $ones($d[1]))) {
                $tail = substr($tail, 0, -strlen(Text::str($last))).Text::str($last + $d[1]);

                continue;
            }
            $tail .= $d[0] === 'value' ? Text::str($d[1]) : $this->word($j + $count);
        }

        return [$tail, $count];
    }

    /**
     * "this one fifty riyals", "the new one thirty thousand dollars", "second one twenty": the "one" at [$i] names a thing
     * and is no part of the number behind it. "The price one fifty" and "make that one fifty" are 150.
     */
    private function namesAThing(int $i): bool
    {
        if ($i < 1 || ! $this->joined($i)) {
            return false;
        }
        $word = $this->word($i);
        $l = array_find($this->lists($i), static fn (Words $l): bool => ($l->value[$word] ?? null) == 1 || ($l->englishBeside[$word] ?? null) == 1);
        if ($l === null) {
            return false;
        }
        if (isset($l->thatOne['beside'][$this->word($i - 1)])) {
            return ! ($i > 1 && $this->joined($i - 1) && isset($l->thatOne['not_after'][$this->word($i - 2)]));
        }
        $from = $i;
        while ($from > 0 && isset($l->thatOne['kind'][$this->word($from - 1)]) && $this->joined($from)) {
            $from--;
        }

        return $from < $i && ($this->beginsPart($from) || isset($l->thatOne['the'][$this->word($from - 1)]));
    }

    /** "one twenty foot container", "two forty foot containers": the number at [$j] is how long the thing is. */
    private function footLong(int $j): bool
    {
        $tens = $this->look($j);
        if ($tens === null || ! in_array($tens[0], ['value', 'digits'], true)) {
            return false;
        }
        $foot = $this->lists($j)[0]->foot;
        $ones = $this->look($j + 1);
        $more = $ones !== null && $ones[0] === 'value' && $ones[1] < 10 && ! $ones[2] && Text::mod($tens[1], 10) == 0;
        $size = ($tens[0] === 'digits' ? self::readDigits($this->word($j))[0] ?? 0 : $tens[1]) + ($more ? $ones[1] : 0);

        return Text::in($size, $foot['sizes']) && isset($foot['words'][$this->word($more ? $j + 2 : $j + 1)]);
    }

    /**
     * "ten-inch", "twenty-five-year": the number at [$j] belongs to the word behind its hyphen, and is one of its own. Not
     * before money: "one hundred fifty-dollar" is 150.
     */
    private function hyphened(int $j): bool
    {
        if ($this->toks[$j]->gap === '-') {
            return false;
        }
        for ($n = $j + 1; $n < $j + 4 && ($this->toks[$n]->gap ?? '') === '-'; $n++) {
            if ($this->look($n) === null) {
                return ! $this->isAny(['currency', 'percent'], $n);
            }
        }

        return false;
    }

    /**
     * "five-zero" = 50, "one-five" = 15, "two five zero" = 250, خمسة صفر: said digit by digit to make it clear. The value and
     * how many words it takes. Two digits count when the second one is zero, or in "one-five" with its hyphen or alone in
     * its part of the line. "Two three days" is a range, "one three bedroom flat" one flat, and four digits are a code.
     *
     * @return array{0: int, 1: int}|null
     */
    private function spelled(int $i): ?array
    {
        $said = [];
        for ($n = $i; $n < $i + 4 && ($n === $i || in_array($this->toks[$n]->gap ?? '', [' ', '-'], true)); $n++) {
            $k = $this->look($n);
            if ($k === null || $k[0] !== 'value' || ! Text::isWhole($k[1]) || $k[1] >= 10 || $k[2] || ($k[3] && $n > $i)) {
                break;
            }
            $said[] = (int) $k[1];
        }
        $next = $i + count($said);
        [$a, $b, $c] = $said + [0, 0, 0];
        $clear = match (count($said)) {
            2 => $b === 0 ? $a > 0 : $a === 1 && $b > 2 && $this->at('duration', $next) === null
                && ($this->toks[$i + 1]->gap === '-' || ($this->beginsPart($i) && $this->endsPart($next))),
            3 => $a > 0 && ! ($b === $a + 1 && $c === $b + 1),
            default => false,
        };

        return $clear ? [(int) implode('', $said), count($said)] : null;
    }

    /** "three quarters of a million", "a couple of thousand": where the million stands. */
    private function scaleAfterOf(int $j, int|float|null $cur): ?int
    {
        if ($this->word($j) !== 'of' || ! (($cur !== null && $cur < 1) || $this->word($j - 1) === 'couple')) {
            return null;
        }
        $at = self::small($this->word($j + 1)) ? $j + 2 : $j + 1;

        return in_array($this->look($at)[0] ?? '', ['hundred', 'scale'], true) ? $at : null;
    }

    /** ".75": digits right behind a point that has nothing in front of it. */
    private function afterPoint(int $j): ?float
    {
        $t = $this->toks[$j];
        if (! Text::allDigits($t->word) || ! preg_match('/(?:^|(.))[.٫]$/us', $t->gap, $m)) {
            return null;
        }
        $before = $m[1] ?? '';

        return ($before === '' ? $j === 0 : Text::strip($before) === '') ? (float) ('0.'.$t->word) : null;
    }

    /** Money, percent, a time or a thousand stands there. */
    private function hasUnitAfter(int $j): bool
    {
        return ($this->look($j)[0] ?? '') === 'scale' || $this->unitAt($j);
    }

    /** Money, percent or a time stands there. */
    private function unitAt(int $j): bool
    {
        return $this->isAny(['percent', 'currency'], $j) || $this->durationAt($j) !== null;
    }

    /**
     * A length of time. Not the week of ہفتے کو, "on Saturday", and not the day of قبل سبع يوم الأحد, "before seven on Sunday".
     *
     * @return array{0: string, 1: int}|null
     */
    private function durationAt(int $j): ?array
    {
        $hit = $this->at('duration', $j);
        if ($hit === null || ($hit[0] === 'week' && in_array($this->word($j + $hit[1]), ['كو', 'ko'], true))
            || ($this->lang === 'ar' && $hit[0] === 'day' && $this->at('weekday', $j + $hit[1]) !== null)) {
            return null;
        }

        return [(string) $hit[0], $hit[1]];
    }

    /**
     * After a thousand: does the next part belong to the same number? With an "and" it does. Without one, a comma lets only
     * a part of a hundred or more go on ("one million, two hundred thousand"), and Arabic needs the "and" after a comma and
     * before a single digit (ألفين ثلاثة = two or three thousand).
     */
    private function goesOn(int $j, int|float|null $lastScale): bool
    {
        if ($lastScale === null) {
            return true;
        }
        $arabic = $this->lang === 'ar' && ! $this->toks[$j]->latin;
        if (preg_match('/[,،]/u', $this->toks[$j]->gap)) {
            $value = $arabic ? null : ($this->phrase($j, false)['value'] ?? null);

            return $value !== null && $value >= 100 && $value < $lastScale;
        }
        $k = $this->look($j);
        $single = $k !== null && $k[0] === 'value' && $k[1] < 10;

        return ! $arabic || ! $single || in_array($this->look($j + 1)[0] ?? '', ['hundred', 'scale'], true);
    }

    /**
     * الساعة خمسة إلا خمس, إلا عشر دقايق, إلا عشرين دقيقة: word [$at] says the minutes before the hour at word [$i]. Not behind من, where إلا may be a
     * misheard إلى ("from five to ten"), and not إلا عشرة, which may be the hour ten.
     */
    private function isMinutesBefore(int $i, int $at): bool
    {
        $k = $this->look($at);
        $word = $this->word($at);
        if ($k === null || $k[0] !== 'value' || $k[2] || ! in_array($k[1], [5, 10, 20]) || Text::startsWithDigit($word) || ($i > 1 && $this->b->has('range_from', $this->word($i - 2)))) {
            return false;
        }
        $alone = $this->endsPart($at + 1) || $this->partOfDay($at + 1) !== null || (! $this->hasUnitAfter($at + 1) && ! $this->thingAfter($at) && $this->look($at + 1) === null);

        return ($this->at('duration', $at + 1)[0] ?? null) === 'minute' || (! str_ends_with($word, 'ه') && $alone);
    }

    /** A "not" stands in the line before word [$i], also as ولا, and also behind a comma: ما حضر أحد، من 30 إلا 5. */
    private function isNotBefore(int $i): bool
    {
        for ($k = $i - 1; $k >= max(0, $i - 60); $k--) {
            $word = $this->word($k);
            if ($this->b->has('not', $word) || $this->hasNotInside($k, $word) || (preg_match('/^[وف](.+)$/us', $word, $found) === 1 && $this->b->has('not', $found[1]))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Digits behind an "and" that belong to the number before it: "38 thousand and 880", "2 million and 500 thousand", ألف
     * و50 ريال. Only a part smaller than the last thousand, and from a hundred on, right behind its و, or before money. What
     * has a percent, a length of time, an hour or a month behind it is a number of its own: 50 ألف و3 شهور.
     */
    private function digitsGoOn(int $at, int|float|null $lastScale): bool
    {
        $read = self::readDigits($this->word($at));
        if ($lastScale === null || $read === null) {
            return false;
        }
        $own = $this->look($at + 1);
        $by = ['scale' => $own[1] ?? null, 'hundred' => 100][$own[0] ?? ''] ?? null; // ألف و 5 مية: the hundred counts with its five
        $value = $read[0] * ($by ?? 1);
        $next = $by === null ? $at + 1 : $at + 2;

        return $value < $lastScale && ! $this->isAny(['percent', 'duration', 'clock_after', 'month'], $next) && $this->partOfDay($next) === null
            && ($value >= 100 || $this->toks[$at]->gap === '' || $this->at('currency', $next) !== null);
    }

    /**
     * "15 000", "1 500 000", "74 ,000", "74, 000": groups of three digits with a space, or with a comma that slipped. The
     * whole number and how many words it takes. With nothing but spaces the last group ends in 00, and "200 300" stays two
     * numbers.
     *
     * @return array{0: int, 1: int}|null
     */
    private function spacedThousands(int $j): ?array
    {
        $first = $this->word($j);
        if (! Text::allDigits($first) || strlen($first) > 3 || $first[0] === '0') {
            return null;
        }
        $comma = fn (int $n): bool => in_array($this->toks[$n]->gap, [' ,', ' ،'], true)
            || ($this->word($n) === '000' && in_array(Text::strip($this->toks[$n]->gap), [',', '،'], true));
        $end = $j + 1;
        while ($end < $j + 5 && Text::allDigits($this->word($end)) && strlen($this->word($end)) === 3
            && ($comma($end) || in_array($this->toks[$end]->gap, [' ', "\u{a0}", "\u{202f}"], true))) {
            $end++;
        }
        while ($end > $j + 1 && ! $comma($end - 1) && ! str_ends_with($this->word($end - 1), '00')) {
            $end--;
        }
        $two = $end === $j + 2 && strlen($first) === 3 && str_ends_with($first, '00') && $this->word($j + 1) !== '000';

        return $end === $j + 1 || $two ? null : [(int) implode('', array_map($this->word(...), range($j, $end - 1))), $end - $j];
    }

    /**
     * "20 500 riyal notes", "150 ,200 and 300": one number, or a count and what is counted. Not "15 000", because nobody says
     * three zeros, and not three groups. By their characters.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function perhapsTwo(): array
    {
        $out = [];
        foreach ($this->toks as $j => $t) {
            if (($this->spacedThousands($j)[1] ?? 0) === 2 && $this->word($j + 1) !== '000') {
                $out[] = [$t->start, $this->toks[$j + 1]->end];
            }
        }

        return $out;
    }

    /** Can [$v] follow [$cur] inside one number? The number they make, or null. [$english]: both are English words in other letters. */
    private function join(int|float|null $cur, int|float $v, bool $and, int|float $total, bool $onlySpace, bool $english, bool $latin): int|float|null
    {
        if ($cur === null) {
            return $v;
        }
        if (! Text::isWhole($v) || ! Text::isWhole($cur)) {
            return null;
        }
        $low = Text::mod($cur, 100);
        if ($cur >= 100 && $low == 0 && $v < 100) {
            return $cur + $v;
        }
        $ones = $low >= 1 && $low <= 9;
        if ($this->lang === 'ar' && $ones && $v == 10 && ! $and && ! $latin) {
            return $cur + 10; // ثلاثة عشر
        }
        if ($this->lang === 'ar' && $ones && $v >= 20 && $v <= 90 && Text::mod($v, 10) == 0 && $and) {
            return $cur + $v; // خمسة وعشرين
        }
        if ($low >= 20 && $low <= 90 && Text::mod($low, 10) == 0 && $v >= 1 && $v <= 9 && ! $and && ($english || $this->isEnglishPair($v))) {
            return $cur + $v; // twenty five, سیونٹی فور
        }
        $tens = $cur >= 30 && Text::mod($cur, 10) == 0 && ($v == $cur || $v == $cur + 10); // fifty fifty, thirty forty
        if (($this->lang === 'en' || $english) && $cur >= 1 && $cur <= 99 && $v >= 10 && $v <= 99 && ! $and && $total == 0 && $onlySpace && ! $tens) {
            return $cur * 100 + $v; // nine fifty, twenty twenty six
        }

        return null;
    }

    private function isEnglishPair(int|float $v): bool
    {
        return $this->lang === 'en' || (in_array($this->lang, ['ur-Latn', 'ar', 'ur'], true) && isset($this->whole()['english'][(int) $v]));
    }

    private function mayJoin(int $j, int|float|null $afterScale = null): bool
    {
        $gap = $this->toks[$j]->gap;
        if ($gap === '' || $gap === ' ') {
            return true;
        }
        if (preg_match('#[.?!؟;؛:/\n۔…()—]| -#u', $gap)) {
            return false;
        }

        return $afterScale || ! preg_match('/[,،]/u', $gap);
    }

    /**
     * The small money behind an amount: 2 روپے 40 پیسے is 2.40, خمسة دراهم وخمسين فلس 5.50, and a dinar has 1,000 fils. The whole
     * value and the next token.
     *
     * @return array{0: int|float, 1: int}|null
     */
    private function withSmallMoney(int|float $value, string $unit, int $j): ?array
    {
        $k = ($this->look($j)[0] ?? '') === 'and' ? $j + 1 : $j;
        $n = Text::isWhole($value) ? $this->number($k) : null;
        if ($n === null || ! Text::isWhole($n['value']) || $n['value'] <= 0 || ! $this->mayJoin($k)) {
            return null;
        }
        foreach ($this->b->smallMoney as [$words, $in]) {
            $size = $in[$unit] ?? null;
            $hit = $size === null ? null : $words->at($this->toks, $n['next']);
            if ($hit !== null && $n['value'] < $size) {
                return [Text::tidy(($value * $size + $n['value']) / $size), $n['next'] + $hit[1]];
            }
        }

        return null;
    }

    /**
     * "Half upfront", نص المبلغ مقدم, آدھا ایڈوانس, "a third on delivery": a part of a payment is a percent. Only beside a word
     * about paying: half a day and "the first half" are none.
     *
     * @param  list<Fact>  $facts
     * @return Got
     */
    private function partOfPayment(int $i, array $facts): ?array
    {
        $hit = $this->at('payment_part', $i, $this->lang === 'ar');
        if ($hit === null || $this->unitAt($i + $hit[1]) || $this->hasThingAfter($i + $hit[1])) {
            return null; // نص مليون is 500,000, "half a percent" 0.5
        }
        $next = $i + $hit[1];
        $paying = fn (int $from, int $to): bool => $from < $to && array_any(range($from, $to - 1), fn (int $k): bool => $this->at('payment', $k) !== null);
        $to = $next;
        while ($to < min($this->n, $next + 4) && ! $this->beginsPart($to)) {
            $to++;
        }
        $from = $i;
        while ($from > $i - 3 && ! $this->beginsPart($from)) {
            $from--;
        }

        // السعر بدرهم ونص is a dirham and a half, not half of the price: a half with "and" needs its paying behind it, or right before
        // it (نص مقدم ونص بعد شهر, نص عند التوقيع ونص). Behind a coin or a time it may be both, بدولار ونص المبلغ: never clear.
        $k = $this->beforeAndHalf($i);
        $unit = $k !== null && ($this->isOneUnit($k) || $this->b->has('breath_measure', $this->word($k))); // متر ونص, طن ونص بعدين
        $paid = $k !== null && array_any(range(max(0, $k - 2), $k), fn (int $s): bool => $s + ($this->at('payment', $s)[1] ?? 0) === $k + 1);
        // نص المبلغ كاش ونص تحويل: the first half was a part of the payment, so the second one is too. But والتسليم الوحدة ونص is delivery at half past one
        $hour = $k !== null && ($this->at('clock_hours', $k)[1] ?? 0) === 1;
        $before = $k === null ? $paying($from, $i) : ! $unit && ($paid || (! $hour && $paying($from, $i) && $this->hasPaidPart($facts, $i)));
        $behind = $paying($next, $to);
        $odd = $unit || ($k !== null && ! $behind && ! $paid && ! $this->endsAPayment($k));

        return $behind || $before ? [new Fact('percent', $hit[0][1], odd: $odd), $next] : null;
    }

    /** The word before an Arabic "and a half" at [$i], بدرهم ونص and بدرهم و نص. */
    private function beforeAndHalf(int $i): ?int
    {
        $part = $this->look($i);
        if ($this->lang !== 'ar' || $i === 0 || $part === null || $part[0] !== 'part' || ! $this->joined($i)) {
            return null;
        }

        return $part[2] ? $i - 1 : ($i > 1 && $this->word($i - 1) === 'و' && $this->joined($i - 1) ? $i - 2 : null);
    }

    /** A coin or a time ends at [$k]: بدرهم, بدينار كويتي, بساعة. Not "in the dollar", بالدولار: that is no one dollar. */
    private function isOneUnit(int $k): bool
    {
        for ($n = 0; $n < min(3, $k + 1); $n++) {
            $the = array_any(Text::arabicPrefixes($this->word($k - $n)), static fn (array $form): bool => str_ends_with($form[0], 'ال') || str_ends_with($form[0], 'لل'));
            if (! $the && array_any(['currency', 'duration'], fn (string $list): bool => ($this->at($list, $k - $n, true)[1] ?? 0) === $n + 1)) {
                return true;
            }
        }

        return false;
    }

    /** "half" and ربع count only in front of a million, a percent, an hour or money. */
    private function hasThingAfter(int $j): bool
    {
        $j += $this->word($j) === 'of' && self::small($this->word($j + 1)) ? 1 : 0; // a quarter of an hour
        while (self::small($this->word($j))) {
            $j++;
        }

        return in_array($this->look($j)[0] ?? '', ['scale', 'hundred', 'times'], true) || $this->scaleAfterOf($j, 0.5) !== null
            || $this->isAny(['duration', 'percent', 'currency'], $j);
    }

    // ---- the whole line

    /** @return list<Fact> */
    public function facts(): array
    {
        return $this->factsAndWeak()[0];
    }

    /**
     * The facts of the line, and apart from them the weak ones: words such as "one", ألف or دو that stood alone.
     *
     * @return array{0: list<Fact>, 1: list<Fact>}
     */
    public function factsAndWeak(): array
    {
        $this->used = 0;
        $out = [];
        $weak = [];
        $i = 0;
        while ($i < $this->n) {
            $t = $this->toks[$i];
            if ($i > 0 && $t->gap === '' && Text::startsWithDigit($t->word) && $this->toks[$i - 1]->latin && $this->at('currency', $i - 1) === null) {
                $i++; // Q1, B2B, v2

                continue;
            }
            $last = $out === [] ? null : $out[count($out) - 1];
            $got = $this->skipPhrase($i) ?? $this->perWord($i, $last) ?? $this->perAfterAmount($i, $last, $out) ?? $this->clockWords($i, $last)
                ?? $this->namedDay($i) ?? $this->dualWord($i) ?? $this->numberFact($i, $last, $out) ?? $this->wrongGroups($i)
                ?? $this->lostPercent($i) ?? $this->noWord($i);
            if ($got === null) {
                $i++;

                continue;
            }
            [$f, $next] = $got;
            if ($f !== null) {
                if ($f->start < 0) {
                    $f->start = $t->start - ($this->afterPoint($i) === null ? 0 : 1);
                }
                $v = in_array($f->kind, self::PRICES, true) ? Text::number($f->value) : null;
                if ($v !== null && $v > 0 && ($from = $this->belowZero($i)) !== null) {
                    $f->value = -$v;
                    $f->start = min($f->start, $from);
                    $f->also = [];
                }
                // "one lakh pachas... thousand": the number in front is a part of what nobody can read
                while ($out !== [] && $out[count($out) - 1]->start >= $f->start) {
                    array_pop($out);
                }
                $f->end = $this->toks[max($next, 1) - 1]->end;
                $f->text = $this->slice($f->start, $f->end);
                if ($i > 0 && in_array($f->kind, self::COUNTED, true) && $this->namesAThing($i - 1)) {
                    $whole = $this->readNumber($i - 1, true, false);
                    $f->withOne = $whole !== null && $whole['next'] > $i && Text::number($f->value) !== null && ! Text::same($whole['value'], $f->value) ? $whole['value'] : null;
                }
                if ($f->weak) {
                    $weak[] = $f;
                } else {
                    $out[] = $f;
                }
                $this->used = $next;
            }
            $i = max($next, $i + 1);
        }
        $this->shareRange($out);
        $facts = [];
        foreach ($out as $f) {
            $v = Text::number($f->value);
            if ($f->maybe && $f->kind === 'number' && $v !== null && $v < 100) {
                $f->weak = true;
                $weak[] = $f;

                continue;
            }
            $f->maybe = $f->maybe && $f->kind === 'per'; // "two" got its thousand or its days from the number behind it
            $facts[] = $f;
        }
        $this->lateMoney($facts);
        $this->neverTwo($facts);
        $this->cutByAStop($facts, $weak);
        $this->twoPieces($facts, $weak);
        $this->onePriceOrTwo($facts);
        $this->oddRanges($facts);
        $this->lostAnd($facts);
        $this->oneBreath($facts);
        $facts = $this->perhapsAnother($facts);
        $this->theDayOrTheOne($facts);
        $this->aPriceBesideADay($facts);
        foreach ([...$this->brokenWords(), ...$this->perhapsTwo()] as [$start, $end]) {
            foreach ([...$facts, ...$weak] as $f) { // "3hirtwo thousand": the thousand too
                $f->odd = $f->odd || (($f->start < $end || ($f->bare && $f->start <= $end + 1)) && $f->end > $start);
            }
        }

        return [$facts, $weak];
    }

    /**
     * "32,000 reels" are riyals, "30 reels" are films.
     *
     * @param  list<Fact>  $facts
     */
    private function lateMoney(array $facts): void
    {
        foreach ($facts as $f) {
            if ($f->kind !== 'number' || (Text::number($f->value) ?? 0) < $this->b->lateMoney['from']) {
                continue;
            }
            $next = ($this->tokenAt($f->end - 1) ?? $this->n) + 1;
            $coin = $this->b->lateMoney['words'][$this->word($next)] ?? null;
            // "8,200 real a year", and not "8,200 real people"
            $then = $this->b->lateMoney['only_before'][$this->word($next)] ?? null;
            $ends = $then === null || $next + 1 >= $this->n || ! $this->joined($next + 1) || isset($then[$this->word($next + 1)]);
            if ($coin !== null && $ends && $this->joined($next)) {
                [$f->kind, $f->unit, $f->end] = ['amount', $coin, $this->toks[$next]->end];
                $f->text = $this->slice($f->start, $f->end);
            }
        }
    }

    /**
     * "6-6,000 dollars" is sixty-six thousand, "six to three chairs" sixty-three, and so is "60 3 chairs": an engine wrote
     * one number as a range that nobody says. Not behind "from" or "between", and only before money or something counted.
     *
     * @param  list<Fact>  $facts
     */
    private function oddRanges(array $facts): void
    {
        foreach (array_slice($facts, 1) as $n => $b) {
            $a = $facts[$n];
            [$x, $y] = [Text::number($a->value), Text::number($b->value)];
            if ($x === null || $y === null || ! Text::isWhole($x) || ! Text::isWhole($y) || $x < 2 || $y < 1
                || ! in_array($a->kind, self::COUNTED, true) || ! in_array($b->kind, self::COUNTED, true)) {
                continue;
            }
            [$begin, $last, $first, $end] = [$this->tokenAt($a->start), $this->tokenAt($a->end - 1), $this->tokenAt($b->start), $this->tokenAt($b->end - 1)];
            if ($begin === null || $last === null || $first === null || $end === null || $this->look($last) === null || ($b->kind === 'number' && ! $this->thingAfter($end))) {
                continue;
            }
            $gap = $this->toks[$first]->gap;
            $to = $first === $last + 2 && $this->word($last + 1) === 'to' && $this->lang !== 'ur-Latn' && $this->joined($last + 1) && $this->joined($first);
            $hyphen = $first === $last + 1 && in_array(Text::strip($gap), ['-', '–'], true);
            $space = $first === $last + 1 && $this->joined($first);
            $tens = $x >= 20 && $x <= 90 && Text::mod($x, 10) == 0 && $y / ($b->size ?? 1) < 10;
            $meant = $this->b->has('range_from', $this->word($begin - 1)) || $this->b->has('range_from', $this->word($begin - 2));
            if (! $meant && ((($to || $hyphen) && ($y <= $x || $y >= 100 * $x)) || (($hyphen || $space) && $tens))) {
                $a->odd = $b->odd = true;
            }
        }
    }

    /**
     * واحد ثلاثين ألف: nobody says ones and tens without their "and". It is 31,000 with a lost و, or "one: 30,000". Not behind
     * كل واحد, "each one", which is a fact of its own. And قیمت one fifty rupees is 150 in English, no 50.
     *
     * @param  list<Fact>  $facts
     */
    private function lostAnd(array $facts): void
    {
        $number = function (int $n, int $low, int $high): bool {
            $k = $this->look($n);

            return $k !== null && $k[0] === 'value' && ! $k[2] && ! $k[3] && Text::isWhole($k[1]) && $k[1] >= $low && $k[1] <= $high;
        };
        $english = fn (int $n): int|float|null => $this->toks[$n]->latin ? $this->b->en->value[$this->word($n)] ?? null : null;
        $hundreds = function (int $at, Fact $f) use ($english): bool {
            $digits = fn (): int|float|null => Text::startsWithDigit($this->word($at - 1)) ? $this->oneNumber($at - 1) : null;
            [$a, $b] = [$english($at - 1) ?? $digits(), $english($at)];
            if ($a === null || $b === null || $a < 1 || $a > 19 || $b < 10 || $b > 90) {
                return false;
            }
            // "five ten minutes" and "ten fifteen rupees" are ranges, "twelve fifty" and "eleven twenty" none
            $last = $this->tokenAt($f->end - 1);
            $counted = in_array($f->kind, ['duration', 'percent'], true) || ($last !== null && $this->thingAfter($last));

            return ! (self::isUsualRange($a, $b) && ($counted || ($a >= 10 && Text::mod($a, 5) == 0)));
        };
        $two = match ($this->lang) {
            'ar' => fn (int $at, Fact $f): bool => ($this->joined($at) && $number($at, 20, 90) && $number($at - 1, 1, 9)) || $hundreds($at, $f),
            'ur', 'ur-Latn' => $hundreds,
            default => null,
        };
        foreach ($two !== null ? $facts : [] as $n => $f) {
            $at = $this->tokenAt($f->start);
            if ($at === null || $at === 0 || ! in_array($f->kind, self::COUNTED, true)) {
                continue;
            }
            $hyphen = Text::strip($this->toks[$at]->gap) === '-' && $english($at) !== null; // one-fifty
            if (! ($this->joined($at) || $hyphen) || ! $two($at, $f)) {
                continue;
            }
            $before = $n > 0 && $this->tokenAt($facts[$n - 1]->end - 1) === $at - 1 ? $facts[$n - 1] : null;
            if ($before?->kind !== 'per') {
                $f->odd = true;
                if ($before !== null) {
                    $before->odd = true;
                }
                // أربعة آلاف خمسة خمسين: the thousand in front of them too
                $thousand = $before !== null ? $facts[$n - 2] ?? null : null;
                if ($thousand?->kind === 'number' && Text::number($thousand->value) >= 1000 && $this->tokenAt($thousand->end - 1) === $at - 2 && $this->joined($at - 1)) {
                    $thousand->odd = true;
                }
            }
        }
    }

    /**
     * The word in front makes another value of it, or an engine wrote one number as two: neither is clear.
     *
     * @param  list<Fact>  $facts
     * @return list<Fact>
     */
    private function perhapsAnother(array $facts): array
    {
        // فورت is "fourth" and the half of Fortnite: a day only beside its month, and never a clear one
        $fourth = fn (Fact $f): bool => $f->kind === 'date' && array_any($this->wordsOf($f), fn (int $k): bool => $this->b->has('perhaps_fourth', $this->word($k)));
        $facts = array_values(array_filter($facts, fn (Fact $f): bool => ! $fourth($f) || str_contains((string) $f->value, '-')));
        $this->halfAndPast($facts);
        foreach ($facts as $n => $f) {
            // ٹو ہنڈرڈ اینڈ ففٹی: a 200 and a 50, or 250. 56,00 dirhams: fifty six, or 5,600 with its comma in a wrong place.
            // A 70 in Urdu, one sound with 77, waits only during the call: later there is no other ear, and a right 70 would be gone
            $f->late = $f->late || $fourth($f) || (in_array($f->kind, self::COUNTED, true)
                && array_any($this->wordsOf($f), fn (int $k): bool => isset($this->lists($k)[0]->englishAnd[$this->word($k)])
                    || self::oddComma($this->word($k))));
            // ٹین منٹس: ten minutes, or ten months
            $f->late = $f->late || ($f->kind === 'duration' && array_any($this->wordsOf($f), fn (int $k): bool => $this->b->has('perhaps_minutes', $this->word($k))));
            $at = $this->tokenAt($f->start);
            $f->late = $f->late || ($at !== null && in_array($f->kind, self::COUNTED, true) && $this->isAllOrAndAHalf($at, $f));
            if ($at === null || $at === 0) {
                continue;
            }
            if ($n > 0 && $this->isDayInTwo($facts[$n - 1], $f)) {
                $facts[$n - 1]->odd = $f->odd = true;
            }
            // کے ساتھ 150, "with 150", is one sound with سات سو پچاس, 750. "With one hundred and fifty" can only be 150
            $f->late = $f->late || $this->perhapsSeven($at, $f);
            if ($n > 0 && $this->hasItsUnit($facts[$n - 1], $f)) {
                $facts[$n - 1]->late = true;
            }
            if ($n > 0 && $this->monthInNot($at, $facts[$n - 1], $f)) {
                $facts[$n - 1]->late = $f->late = true;
            }
            if ($this->saysAnother($at, $f)) {
                $f->odd = true;
                // "between 5 and quarter to 7": 5.25, or five and 6:45
                if ($n > 0 && $at > 1 && $this->tokenAt($facts[$n - 1]->end - 1) === $at - 2 && $this->b->has('part_of_hour_quarter', $this->word($at - 2))) {
                    $facts[$n - 1]->odd = true;
                }
            } elseif ($this->lostTen($at)) {
                $f->odd = true;
                if ($n > 0 && $this->tokenAt($facts[$n - 1]->end - 1) === $at - 1) {
                    $facts[$n - 1]->odd = true;
                }
            }
        }

        return $facts;
    }

    /**
     * "5 and a half past 6" is five, and 6:30, or five and a half, past six. What was read there stays, and all of it is never clear.
     * Only word by word: "It is 5 and a half. Past 6 it is 8." is no such place.
     *
     * @param  list<Fact>  $facts
     */
    private function halfAndPast(array $facts): void
    {
        $has = fn (string $list, string $w): bool => $this->b->has($list, $w);
        $part = static fn (string $w): bool => $has('part_of_hour_half', $w) || $has('part_of_hour_quarter', $w) || $has('perhaps_half', $w);
        for ($h = 0; $h < $this->n; $h++) {
            $word = $this->word($h);
            $glued = $this->lang === 'ar' && str_starts_with($word, 'و') && $part(substr($word, strlen('و'))); // وهاف
            $past = $has('part_of_hour_past', $this->word($h + 1)) || $has('perhaps_past', $this->word($h + 1));
            $hour = $past && ($glued || $part($word)) && $this->joined($h + 1) && $this->joined($h + 2) ? $this->oneNumber($h + 2) : null;
            if ($hour === null || $hour < 1 || $hour > 12) {
                continue;
            }
            // the "and", before the half or in one word with it, and the number right before it
            $first = $glued ? $h : $h - (self::small($this->word($h - 1)) ? 1 : 0) - 1;
            $and = $glued || ($first > 0 && (($this->look($first)[0] ?? '') === 'and' || isset($this->lists($first)[0]->englishAnd[$this->word($first)])));
            $number = $and && $first > 0 && array_all(range($first, $h), fn (int $n): bool => $this->joined($n)) ? $this->toks[$first - 1] : null;
            // "9 am and half past 5": no bare number, and the half is not read into it
            $bare = $number !== null && $this->oneNumber($first - 1) !== null;
            if ($number !== null && ! array_any($facts, fn (Fact $f): bool => $f->start < $number->end && $f->end > ($bare && $f->kind !== 'time' ? $number : $this->toks[$first])->start)) {
                $number = null;
            }
            // وهاف باست 6 is read as a six: also alone it is never clear
            $from = $number->start ?? ($glued ? $this->toks[$h]->start : null);
            foreach ($from !== null ? $facts : [] as $f) {
                $f->odd = $f->odd || ($f->start < $this->toks[$h + 2]->end && $f->end > $from);
            }
        }
    }

    /** "8:10 أكتوبر" is the eighteenth, ثمانية عشر, and "6 و20 فبراير" the twenty sixth, or two days: an engine cut one day in two. */
    private function isDayInTwo(Fact $a, Fact $b): bool
    {
        if ($this->lang !== 'ar' || $a->end > $b->start) {
            return false;
        }
        $between = Text::strip($this->slice($a->end, $b->start));
        $v = Text::number($a->value) ?? (ctype_digit((string) $a->value) ? (int) $a->value : null);
        if ($a->kind === 'time' && $b->kind === 'month') {
            $hour = $v === null ? 0 : intdiv((int) $v, 60) % 12;

            return $between === '' && $v !== null && (int) $v % 60 === 10 && $hour >= 3 && $hour < 10;
        }
        $tens = explode('-', (string) $b->value)[0];

        return in_array($a->kind, ['number', 'date'], true) && $b->kind === 'date' && $between === 'و' && $v !== null && Text::isWhole($v)
            && (($tens === '20' && $v >= 1 && $v < 10) || ($tens === '30' && $v == 1));
    }

    /** "10 سے 15 منٹس": the first number has no word of its own, so it is as doubtful as the منٹس of the second. */
    private function hasItsUnit(Fact $a, Fact $b): bool
    {
        return $a->kind === 'duration' && $b->kind === 'duration' && $a->unit === $b->unit
            && array_any($this->wordsOf($b), fn (int $k): bool => $this->b->has('perhaps_minutes', $this->word($k)))
            && array_all($this->wordsOf($a), fn (int $k): bool => $this->at('duration', $k) === null);
    }

    /** کے ساتھ 150 and کے ساتھ سو پچاس: a hundred, a thousand or a lakh that nobody counted, behind a word that is "with" or سات, seven. */
    private function perhapsSeven(int $at, Fact $f): bool
    {
        $v = Text::number($f->value);

        return in_array($f->kind, self::COUNTED, true) && $this->joined($at)
            && isset($this->b->words->withBeforeScale[$this->word($at - 1)]) // also "saath" in an Urdu line
            && (($this->look($at)[0] ?? null) === 'hundred'
                || ($v !== null && Text::startsWithDigit($this->word($at)) && array_any([100, 1000, 100000, 10000000], fn (int $by): bool => floor($v / $by) == 1)));
    }

    /**
     * قبل 12 ما يطلع, "before 12 it does not go up", or قبل 12 مايو يطلع, "before 12 May it goes up": one sound for an engine. [$at] is the
     * "not", [$day] the number right before it. An hour that says so (الساعة 5) has no month.
     */
    private function monthInNot(int $at, Fact $day, Fact $not): bool
    {
        if ($not->kind !== 'not' || $this->lang !== 'ar' || ! $this->b->has('perhaps_may', $this->word($at)) || ! str_starts_with($this->word($at + 1), 'ي')
            || ! $this->joined($at) || ! $this->joined($at + 1) || $this->tokenAt($day->end - 1) !== $at - 1) {
            return false;
        }
        $v = match ($day->kind) {
            'number' => Text::number($day->value),
            'date' => ctype_digit((string) $day->value) ? (int) $day->value : null, // the day alone
            'time' => $this->tokenAt($day->start) === $at - 1 ? Text::number($day->value) / 60 : null,
            default => null,
        };

        return $v !== null && Text::isWhole($v) && $v >= 1 && $v <= 31;
    }

    /**
     * The words of a fact.
     *
     * @return list<int>
     */
    private function wordsOf(Fact $f): array
    {
        $out = [];
        for ($k = $this->tokenAt($f->start) ?? $this->n; $k < $this->n && $this->toks[$k]->end <= $f->end; $k++) {
            $out[] = $k;
        }

        return $out;
    }

    /** سارے 6,000 is "all 6,000" or six and a half thousand, ساڑھے 6,500 this number or a half more, and ساتھ لاکھ nearly always سات لاکھ. */
    private function isAllOrAndAHalf(int $at, Fact $f): bool
    {
        $l = $this->lists($at)[0];
        $word = $this->word($at);
        $all = $at > 0 && (Text::number($f->value) ?? 0) >= 100 && Text::startsWithDigit($word) && isset($this->lists($at - 1)[0]->partOrAll[$this->word($at - 1)]);
        $digits = isset($l->prefixPart[$word]) ? self::readDigits($this->word($at + 1))[0] ?? null : null;

        return $all || isset($l->withBeforeScale[$word]) || ($digits !== null && self::withPart($digits, $l->prefixPart[$word]) === (float) $digits);
    }

    /** A comma that may stand in a wrong place, although the number can be read: "56,00", "5,6", "0,600". */
    private static function oddComma(string $word): bool
    {
        return preg_match('/^(0\d*[,٬،]|\d+[,٬،]\d{0,2}$)/u', $word) === 1;
    }

    /**
     * کے ساتھ لاکھ is "with a lakh" or سات لاکھ, seven. کوارٹر ٹو 6 is "quarter to six" or "quarter two" and a six. "After tomorrow" is
     * the day after tomorrow or any later one.
     */
    private function saysAnother(int $at, Fact $f): bool
    {
        $before = $this->word($at - 1);
        $counts = in_array($f->kind, self::COUNTED, true);
        $v = Text::number($f->value);

        return ($counts && isset($this->b->words->withBeforeScale[$before]) && ($this->look($at)[0] ?? null) === 'scale')
            || ($counts && $at > 1 && $this->b->has('perhaps_to', $before) && $this->b->has('part_of_hour_quarter', $this->word($at - 2))
                && $v !== null && Text::isWhole($v) && $v >= 1 && $v <= 12)
            || ($f->kind === 'day' && $f->value === 'tomorrow' && $this->b->has('perhaps_after', $before));
    }

    /** The whole number that word [$n] is for itself, in digits or as a number word. */
    private function oneNumber(int $n): int|float|null
    {
        $w = $this->word($n);
        if (Text::startsWithDigit($w)) {
            $v = self::readDigits($w)[0] ?? null;

            return $v !== null && Text::isWhole($v) && ! str_starts_with($w, '0') ? $v : null;
        }
        $k = $n >= 0 ? $this->look($n) : null;

        return $k !== null && in_array($k[0], ['value', 'hundreds'], true) && ! $k[3] ? $k[1] : null;
    }

    /** "8-10 أكتوبر", "8، 10": ثمانية عشر, eighteen, is said as an eight and a ten. Not in a row of numbers. */
    private function lostTen(int $at): bool
    {
        $gap = Text::strip($this->toks[$at]->gap);
        $row = $at > 1 && $this->oneNumber($at - 2) !== null && preg_match('/[,،]/u', Text::strip($this->toks[$at - 1]->gap)) === 1;
        $first = $this->lang === 'ar' && ! $row && in_array($gap, ['', '-', '–', ',', '،'], true) && $this->oneNumber($at) == 10 ? $this->oneNumber($at - 1) : null;

        return $first !== null && $first >= 3 && $first < 10;
    }

    /**
     * The words that mix digits and letters as nobody writes them, by their characters.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function brokenWords(): array
    {
        $out = [];
        for ($i = 1; $i < $this->n; $i++) {
            if ($this->isBroken($i)) {
                [$from, $to] = [$i, $i];
                while ($from > 0 && $this->toks[$from]->gap === '') {
                    $from--;
                }
                while ($to + 1 < $this->n && $this->toks[$to + 1]->gap === '') {
                    $to++;
                }
                $out[] = [$this->toks[$from]->start, $this->toks[$to]->end];
            }
        }

        return $out;
    }

    /** Digits and letters meet at word [$i]: "3hirtwo", 3اث, ٦ت. "3rd", "5kg", "A15", و50 and "15days" are fine. */
    private function isBroken(int $i): bool
    {
        [$left, $right] = [$this->toks[$i - 1], $this->toks[$i]];
        $after = Text::startsWithDigit($left->word); // the letters stand behind the digits
        [$letters, $n] = $after ? [$right, $i] : [$left, $i - 1];
        if ($right->gap !== '' || $after === Text::startsWithDigit($right->word) || preg_match('/^\p{L}/u', $letters->word) !== 1
            || $this->b->has($after ? 'after_digits' : 'before_digits', $letters->word) || $this->look($n) !== null || $this->known($n)
            || $this->at('clock_after', $n) !== null || $this->partOfDay($n) !== null || ($after && $this->thingAfter($i - 1))) {
            return false;
        }
        $length = mb_strlen($letters->word);
        if ($letters->latin) {
            return $after && $length > 1 && preg_match('/\p{Lu}/u', $letters->text) !== 1; // A15, 3D, 5GB
        }
        if (! $after) {
            return $length === 2 || $length === 3;
        }

        // 3لاثة: the rest of a number word
        return $length <= 3 || array_any(array_keys($this->b->words->value), static fn (int|string $w): bool => mb_substr((string) $w, 1) === $letters->word);
    }

    /** The word that covers a character of the line. */
    private function tokenAt(int $at): ?int
    {
        return array_find_key($this->toks, static fn (Token $t): bool => $t->start <= $at && $t->end > $at);
    }

    private function slice(int $from, int $to): string
    {
        return $to > $from ? mb_substr($this->text, $from, $to - $from, 'UTF-8') : '';
    }

    /** "minus five percent", "-5%": below zero, and where it begins. Not "ten minus two", not "10 -15". */
    private function belowZero(int $i): ?int
    {
        $number = fn (int $n): bool => $n > 0 && (Text::startsWithDigit($this->word($n - 1)) || $this->look($n - 1) !== null);
        $t = $this->toks[$i];
        if (preg_match('/(?:^|(.))[-\x{2212}]$/us', $t->gap, $m)) {
            $before = $m[1] ?? '';
            $open = $before === '' ? $i === 0 : Text::strip($before) === '';

            return $open && Text::startsWithDigit($t->word) && ! $number($i) ? $t->start - 1 : null;
        }
        $said = $i > 0 && $this->joined($i) && array_any($this->lists($i - 1), fn (Words $l): bool => isset($l->minus[$this->word($i - 1)]));

        return $said && ! $number($i - 1) ? $this->toks[$i - 1]->start : null;
    }

    /** @return Got */
    private function skipPhrase(int $i): ?array
    {
        $hit = $this->isSure($i) ? null : $this->b->words->skip->at($this->toks, $i) ?? $this->b->en->skip->at($this->toks, $i);

        // الربع are the guys, الربع الثالث is the third quarter
        return $hit === null || ($this->at('event', $i)[1] ?? 0) > $hit[1] ? null : [null, $i + $hit[1]];
    }

    /**
     * 500 a month and 500 a year are not the same price.
     *
     * @return Got
     */
    private function perWord(int $i, ?Fact $last): ?array
    {
        $price = $last !== null && in_array($last->kind, self::PRICES, true) ? $last : null;
        if ($price !== null && Text::strip($this->toks[$i]->gap) === '/' && $price->end === $this->toks[$i - 1]->end
            && ($hit = $this->at('duration', $i)) !== null) { // $500/month
            return [new Fact('per', $hit[0]), $i + $hit[1]];
        }
        $hit = $this->at('per', $i) ?? $this->perBeforeMoney($i);
        if ($hit === null) {
            return null;
        }
        $money = fn (int $k): bool => ($n = $this->number($k)) !== null && $this->at('currency', $n['next']) !== null;
        $behindPrice = $price !== null && $this->toks[$i]->start - $price->end <= 1;
        // ڈیلے is "delay", and only beside a price perhaps "daily": 5 ڈیلے ہوئے are five delays, so it is never clear.
        // Without a price it is a weak word of its own: only a "daily" of the other text makes a question of it
        $delay = $this->b->has('perhaps_delay', $this->toks[$i]->text);
        if (! $behindPrice && self::small($this->word($i))) {
            return null;
        }
        // مہینے کے: not in "by the end of this month"
        // ٹیوشن والے گھنٹے کے 26,000 ریال: "the tutors", each hour, or "of the last hour" (پچھلے والے), so never clear
        $people = fn (): bool => $i > 1 && $this->b->has('perhaps_wale', $this->word($i - 1)) && ! $this->b->has('perhaps_coming', $this->word($i - 2))
            && $money($i + $hit[1]);
        $urdu = $hit[1] > 1 && str_starts_with($this->lang, 'ur');
        $behindWale = $urdu && $i > 0 && $this->b->has('per_not_after_word', $this->word($i - 1));
        if (($urdu && $this->b->has('per_not_before_word', $this->word($i + $hit[1]))) || ($behindWale && ! $people())) {
            return null;
        }

        $noPrice = $delay && ! $behindPrice && ! $money($i + $hit[1]);

        $within = ! $behindPrice && $this->lang === 'ar' && in_array($this->word($i), ['في', 'وفي'], true) && $this->word($i + 1) === 'اليوم';

        return [new Fact('per', $noPrice ? 'delay' : $hit[0], weak: $noPrice, late: $delay || $behindWale, odd: $within), $i + $hit[1]];
    }

    /**
     * دن کے پانچ ہزار روپے, ہفتے کے صرف دس ہزار روپے: the price for each day stands right behind it, or behind one more word. في اليوم خمسة آلاف ريال and
     * في اليوم الواحد خمسة آلاف ريال: right behind it. That may be the price for what is done within the day too, نوصل في اليوم 50 ريال, so it asks where no
     * price stands before it.
     *
     * @return array{0: mixed, 1: int}|null
     */
    private function perBeforeMoney(int $i): ?array
    {
        $money = function (int $k): bool {
            $n = $this->number($k);

            return $n !== null && $this->at('currency', $n['next']) !== null;
        };
        if ($this->lang === 'ar' && in_array($this->word($i), ['في', 'وفي'], true) && $this->word($i + 1) === 'اليوم') {
            $next = $this->word($i + 2) === 'الواحد' ? $i + 3 : $i + 2;

            return array_all(range($i + 1, $next), $this->joined(...)) && $money($next) ? ['day', $next - $i] : null;
        }
        $hit = $this->at('per_before_money', $i);
        if ($hit === null) {
            return null;
        }
        $next = $i + $hit[1];

        return $money($next) || ($this->look($next) === null && $money($next + 1)) ? $hit : null;
    }

    /**
     * ألفين ريال في الشهر, بیس ہزار روپے مہینہ: only right after an amount, and not before "next", "in" or a number. 5000 لليوم 25 is for the 25th, or a price
     * a day: it asks.
     *
     * @param  list<Fact>  $facts
     * @return Got
     */
    private function perAfterAmount(int $i, ?Fact $last, array $facts): ?array
    {
        if ($last === null || ! in_array($last->kind, self::PRICES, true) || $this->toks[$i]->start - $last->end > 2 || ! $this->joined($i)) {
            return null;
        }
        // پانچ ہزار روپے روز, روز کے, روز کا: a price for each day. پیر کے روز, on Monday, does not stand right behind a price;
        // روز بروز is "day by day", روز مرہ "everyday", روز اول "the first day" and روز جمعہ "on Friday". Without a coin 10 روز are ten days, and
        // 5000 روز may be both: it asks
        $coin = $last->kind !== 'number';
        $daily = str_starts_with($this->lang, 'ur') && in_array($this->word($i), ['روز', 'roz'], true)
            && ! in_array($this->word($i + 1), ['بروز', 'مره', 'اول', 'baroz', 'marra', 'awwal', 'awal'], true)
            && $this->at('weekday', $i + 1) === null && ($coin || (Text::number($last->value) ?? 0) >= 1000);
        $hit = $daily ? ['day', 1] : $this->at('per_after_amount', $i);
        $next = $i + ($hit[1] ?? 0);
        $not = $this->b->has('per_not_before', $this->word($next)) && ! ($daily && in_array($this->word($next), ['كي', 'كا', 'ke', 'ka', 'kay'], true));
        if ($hit === null || $not) {
            return null;
        }
        if ($this->number($next) !== null) {
            return $this->word($i) === 'لليوم' && $this->isDayOfMonth($next, $facts) ? [new Fact('per', $hit[0], maybe: true, odd: true), $next] : null;
        }

        return [new Fact('per', $hit[0], maybe: true, odd: $daily && ! $coin), $next];
    }

    /** @return Got */
    private function noWord(int $i): ?array
    {
        $found = $this->takesOut($i);
        if ($found !== null) {
            return $found;
        }
        // "no one"; ولا ريال زيادة, "not one riyal more", and درهم ولا ريال is "a dirham or a riyal"
        $nobody = $this->at('nobody', $i)[1] ?? ($this->beginsPart($i) && $this->at('nobody_first', $i) !== null ? 1 : null);
        if ($nobody !== null) {
            return [new Fact('not', 'not'), $i + $nobody];
        }
        if ($this->isNor($i)) {
            return [new Fact('not', 'not', soft: true, late: true), $i + 1];
        }
        $skip = $this->at('not_skip', $i);
        if ($skip !== null && ! ($skip[1] === 2 && $this->isNameBeforeNot($i, $i + 2))) {
            // ہے نہ is "isn't it", and in یہ نہ 550 کا ہے نہ 73,000 کا it is "nor"
            $nor = $skip[1] === 2 && str_starts_with($this->lang, 'ur') && $this->b->has('perhaps_nor', $this->word($i + 1)) && $this->number($i + 2) !== null && ! $this->whole()['question'];

            return $nor ? null : [null, $i + $skip[1]];
        }
        if ($this->isWhatever($i)) {
            return [null, $i + 2];
        }
        if ($this->isChange($i)) {
            return null;
        }
        if ($this->perhapsNot($i)) {
            return [new Fact('not', 'not', soft: true, late: true), $i + 1];
        }
        $w = $this->word($i);
        // "الساعة 5 م موافق" is "at 5 pm, agreed"
        if ($this->b->has('not', $w) || $this->hasNotInside($i, $w) || ($this->b->has('not_rough', $w) && ! $this->holdsHamza($i)) || ((mb_strlen($w) > 1 || $this->used !== $i) && $this->at('not_before', $i) !== null)) {
            $reply = $this->isReply($i);

            // أكثر ما تتحمل, "the most it can carry", or "more it cannot"; غير للحجز, "change the booking", or "not for the booking"
            // یہ 89,000 کا ہے، نہ 7,300 کا: "nor" alone, so the first one is lost, "it is neither"
            $nor = fn (int $n): bool => $this->b->has('perhaps_nor', $this->word($n));
            $lone = str_starts_with($this->lang, 'ur') && $i > 0 && $nor($i) && $this->number($i + 1) !== null && ! array_any(range(0, $i - 1), $nor);
            // العيال مشغالين, "busy", or مش شغالين, "do not work"
            $busy = $this->lang === 'ar' && str_starts_with($w, 'م') && $this->b->has('perhaps_works', mb_substr($w, 1));
            $odd = $lone || ($this->lang === 'ar' && (($w === 'ما' && $i > 0 && $this->joined($i) && $this->b->has('perhaps_most', $this->word($i - 1)))
                || ($w === 'غير' && $this->beginsPart($i) && $this->isChangeFor($i + 1))));

            return [new Fact('not', 'not', soft: ! $reply && $this->maybeNoPartner($i), reply: $reply, odd: $odd, late: $busy), $i + 1];
        }
        if ($this->lang === 'ar' && preg_match('/^[وف](.*)$/us', $w, $m) && ($this->b->has('not', $m[1]) || $this->hasNotInside($i, $m[1])) && $w !== 'ولا' && $w !== 'ومن') {
            return [new Fact('not', 'not'), $i + 1];
        }

        return null;
    }

    /** وكل ما كلمته, "and whenever I called": a phrase that ends in ما and is no "not", behind an "and". */
    private function isWhatever(int $i): bool
    {
        return $this->lang === 'ar' && $this->word($i + 1) === 'ما' && preg_match('/^[وف](.+)$/us', $this->word($i), $m) === 1
            && $this->b->has('not_skip_ma', $m[1]);
    }

    /**
     * "5,0600 riyals": no number has its commas there, so nobody can say which one it is. Never clear.
     *
     * @return array{0: Fact, 1: int}|null
     */
    private function wrongGroups(int $i): ?array
    {
        $w = $this->word($i);
        $wrong = Text::startsWithDigit($w) && preg_match('/[,٬،]/u', $w) === 1 && preg_match('/[:\/]/', $w) !== 1 && self::readDigits($w) === null;

        return $wrong ? $this->unread($this->toks[$i]->start, $i + 1) : null;
    }

    /**
     * ولا is "and not", "no" or "or", and all are written the same: كود الباب 03791 ولا تعطيه أحد is "do not give it to anyone", ولا أقبل أقل
     * "I do not accept less". So it is never clear. It is no "not" where it can only be "or": between two that are alike (اليوم ولا بكرة,
     * الأول ولا الثاني) and in a question, and none of its own in ما ندفع ولا ريال, "we do not pay even a riyal". But a question mark
     * behind ولا محل يعطيك هالسعر, "no shop gives you this price", tells nothing: one ear writes it and the other does not.
     */
    private function isNor(int $i): bool
    {
        if ($this->lang !== 'ar' || $this->word($i) !== 'ولا' || $this->endsPart($i + 1)) {
            return false;
        }
        $begins = $this->beginsPart($i);
        $fact = fn (int $n): bool => $this->look($n) !== null || $this->known($n);
        // "…, do not give it to anyone. All right?": the question mark is that of another part
        for ($end = $i + 1; ! $this->endsPart($end); $end++);
        if ($end < $this->n ? preg_match('/[?؟]/u', $this->toks[$end]->gap) === 1 : $this->whole()['question']) {
            return $begins && ! $fact($i + 1) && ! $this->endsPart($i + 2) && ! $this->toks[$i + 2]->latin
                && preg_match('/^[تين]/u', $this->word($i + 2)) === 1 && $this->b->hasNotInside('ما'.$this->word($i + 2));
        }

        if ($begins) {
            return true;
        }
        $even = $this->at('nobody_first', $i) !== null;
        for ($k = $i - 1; $even && $k >= 0; $k--) {
            if ($this->b->has('not', $this->word($k)) || $this->hasNotInside($k, $this->word($k))) {
                return false;
            }
            $even = ! $this->beginsPart($k);
        }

        return ! ($this->word($i - 1) === $this->word($i + 1) || ($fact($i - 1) && $fact($i + 1))
            || (str_starts_with($this->word($i - 1), 'ال') && str_starts_with($this->word($i + 1), 'ال')));
    }

    /**
     * Words that may be a "not", as their neighbours show. ماشي خصم عندنا, "there is no discount with us", or "okay, a discount"; ماشي، الخصم
     * عندنا is only "okay". أقل ممكن is "less is possible", or أقل مب ممكن with its "not" lost in the م behind it.
     */
    private function perhapsNot(int $i): bool
    {
        if ($this->lang !== 'ar') {
            return false;
        }
        $plain = fn (int $n): bool => ! $this->endsPart($n) && $this->look($n) === null && ! $this->known($n) && ! $this->toks[$n]->latin;
        if ($this->word($i) === 'ماشي' && $this->beginsPart($i) && $plain($i + 1) && ! str_starts_with($this->word($i + 1), 'ال')
            && $plain($i + 2) && str_starts_with($this->word($i + 2), 'عند')) {
            return true;
        }
        // الـ item موب available, in English letters: "move available", where the part of the line ends
        if ($i > 0 && $this->toks[$i]->latin && $this->b->has('perhaps_not', $this->word($i)) && $this->toks[$i - 1]->latin
            && ! $this->endsPart($i + 1) && $this->toks[$i + 1]->latin && $this->endsPart($i + 2)) {
            return true;
        }
        $from = $i > 1 && $this->word($i - 1) === 'من' ? $i - 2 : $i - 1;
        $less = $from >= 0 && $this->b->has('perhaps_most', $this->word($from)) && array_all(range($from + 1, $i), fn (int $k): bool => $this->joined($k));

        return $this->word($i) === 'ممكن' && $less && $this->endsPart($i + 1) && ! $this->whole()['question'];
    }

    /** للحجز, "for the booking", behind غير. */
    private function isChangeFor(int $i): bool
    {
        return str_starts_with($this->word($i), 'لل') && $this->b->has('change_what', 'ال'.mb_substr($this->word($i), 2));
    }

    /**
     * فیصد پارٹنر کا, "percent is the partner's": a part of the line begins with it, so its number is lost. Never clear.
     *
     * @return array{0: Fact, 1: int}|null
     */
    private function lostPercent(int $i): ?array
    {
        $hit = $i > 0 && str_starts_with($this->lang, 'ur') ? $this->at('percent', $i) : null;
        $number = fn (int $k): bool => Text::startsWithDigit($this->word($k)) || $this->look($k) !== null;
        if ($hit === null || ! $this->beginsPart($i) || $number($i - 1) || $this->endsPart($i + $hit[1]) || $number($i + $hit[1]) || $this->whole()['question']) {
            return null;
        }

        return $this->unread($this->toks[$i]->start, $i + $hit[1]);
    }

    /** غيّر الموعد, "change the day", and no "not": with its double letter, or as what somebody asks for. See `change_it` in the lists. */
    private function isChange(int $i): bool
    {
        if ($this->lang !== 'ar' || ! in_array($this->word($i), ['غير', 'وغير', 'فغير'], true)) {
            return false;
        }
        if (str_contains($this->toks[$i]->text, "\u{0651}")) {
            // An engine may write one that nobody said: غيّر متأكد is "not sure".
            $what = ! $this->endsPart($i + 1) && $this->b->has('change_for', $this->word($i + 1)) ? $i + 2 : $i + 1;

            return ! $this->endsPart($what) && $this->b->has('change_what', $this->word($what));
        }
        $please = function (int $n): ?int {
            $hit = $this->at('change_please', $n);

            return $hit === null ? null : $n + $hit[1];
        };
        $end = $i + 1;
        while ($end < $this->n && ! $this->beginsPart($end)) {
            $end++;
        }
        // غير لي الحجز, "change my booking": nobody begins with "not for me the booking"
        if ($this->beginsPart($i) && $i + 2 < $end && $this->b->has('change_for', $this->word($i + 1)) && $this->b->has('change_what', $this->word($i + 2))) {
            return true;
        }
        if ($i + 1 >= $end || ! $this->b->has('change_what', $this->word($i + 1))) {
            return false;
        }
        for ($n = max(0, $i - 3); $n < $i; $n++) {
            if ($this->beginsPart($n) && $please($n) === $i) {
                return true;
            }
        }
        if (! $this->beginsPart($i)) {
            return false;
        }
        for ($n = $i + 2; $n < $end; $n++) {
            if (($n < $i + 4 && $this->b->has('change_to', $this->word($n))) || ($please($n) ?? $end + 1) <= $end) {
                return true;
            }
        }

        return false;
    }

    /**
     * "Everything except the delivery", كل شي إلا التوصيل. Behind another "not" it is "only" (ما عندي إلا ألف), and as the first
     * word of a line إلا is "by the way".
     *
     * @return Got
     */
    private function takesOut(int $i): ?array
    {
        $skip = $this->at('except_skip', $i);
        if ($skip !== null) {
            return [null, $i + $skip[1]];
        }
        $sure = $this->at('except', $i);
        $n = ($sure ?? $this->at('except_soft', $i))[1] ?? null;
        if ($n === null) {
            return null;
        }
        $from = $i;
        while ($from > 0 && preg_match('/[.!?؟۔\n]/u', $this->toks[$from]->gap) !== 1) {
            $from--;
        }
        $not = $from < $i && array_any(range($from, $i - 1), fn (int $k): bool => $this->b->has('not', $this->word($k)) || $this->hasNotInside($k, $this->word($k)));

        return $not || ($i === 0 && $this->lang === 'ar' && $n === 1) ? [null, $i + $n] : [new Fact('not', 'not', soft: $sure === null, except: true), $i + $n];
    }

    /** ماندفع, ماقدرنا, لاتسلم, نہیںہے; not in كل ماندفع, "whatever we pay". */
    private function hasNotInside(int $i, string $word): bool
    {
        return ! $this->holdsHamza($i) && $this->b->hasNotInside($word)
            && ! (str_starts_with($word, 'ما') && $this->b->has('not_in_verb_not_after', $this->word($i - 1)) && ! $this->isNameBeforeNot($i - 1, $i));
    }

    /** علي ما بيجي, "Ali is not coming": with a ي it is the name. على ما يبدو is "as it seems", and Egypt writes that with a ي too. */
    private function isNameBeforeNot(int $i, int $verb): bool
    {
        if ($i < 0 || ! $this->b->has('name_before_not', $this->toks[$i]->text)) {
            return false;
        }
        $word = preg_replace('/^ما(?=.)/u', '', $this->word($verb));

        return ! $this->b->has('as_it_seems', $word) && $this->b->hasNotInside('ما'.$word);
    }

    /** "No, we can deliver", "لا، ما نقدر", "لا ما نقدر": a no that answers, not the "not" of the sentence. */
    private function isReply(int $i): bool
    {
        if (! $this->b->has('reply_no', $this->word($i))) {
            return false;
        }
        // ہفتے نہیں، اتوار کو: not on Saturday
        if ($i > 0 && $this->used === $i && $this->joined($i) && ! $this->b->has('not', $this->word($i - 1))) {
            return false;
        }
        $next = $this->toks[$i + 1] ?? null;

        return $next === null || preg_match(self::MARK, $next->gap) || $next->word === $this->word($i)
            || $this->b->has('not', $next->word) || $this->b->has('reply_then', $next->word);
    }

    /**
     * A "not" that the other language may say without one: "I only have" (ما عندي إلا), "until" (جب تک ... نہ), "right?"
     * (مو صح؟), "what is" (ما هو؟), and a لا or نہیں that may be the answer or the "not" of the sentence.
     */
    private function maybeNoPartner(int $i): bool
    {
        $w = $this->word($i);
        $starts = $i === 0 || preg_match(self::MARK, $this->toks[$i]->gap) === 1;
        for ($k = max(0, $i - 4); $k <= $i; $k++) { // "not only", ما عليك أمر, "no problem"
            $alone = $this->beginsPart($k) ? $k + ($this->at('polite_not_alone', $k)[1] ?? 0) : 0;
            if ($k + ($this->at('polite_not', $k)[1] ?? 0) > $i || ($alone > $i && $this->endsPart($alone))) {
                return true;
            }
        }
        $whole = $this->whole();
        if (($whole['question'] && ($i + 3 >= $this->n || ($w === 'ما' && $starts))) || $whole['until'] < $i || $this->isOnlyBehind($i)) {
            return true;
        }
        if (! $this->b->has('reply_no', $w) || ($this->toks[$i]->latin && $this->lang !== 'ur-Latn')) {
            return false;
        }
        if ($this->lang === 'ar') {
            // لا + a verb is the "not" of the sentence; لا الأحد أفضل may be "no, Sunday is better"
            $next = $this->word($i + 1);

            return str_starts_with($next, 'ال') || mb_strlen($next) < 3 || ! preg_match('/^[تينا]/u', $next);
        }

        return str_starts_with($this->lang, 'ur') && $starts;
    }

    /**
     * ما عندي اليوم إلا ألف, "I only have a thousand": the إلا or غير of this "not", with no mark and no number between. In
     * ما ندفع أكثر من 500 وهذا غير مقبول there are two "nots".
     */
    private function isOnlyBehind(int $i): bool
    {
        for ($k = $i + 1; $k < min($this->n, $i + 7); $k++) {
            if (preg_match('/[,،.!?؟;؛:۔\\n]/u', $this->toks[$k]->gap) === 1 || $this->look($k - 1) !== null) {
                return false;
            }
            if ($this->b->has('only', $this->word($k))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Arabic hides a number in the word ending: أسبوعين = two weeks, ريالين = two riyals.
     *
     * @return Got
     */
    private function dualWord(int $i): ?array
    {
        foreach (in_array($this->lang, ['ar', 'en'], true) ? ['duration_dual' => 'duration', 'currency_dual' => 'amount'] : [] as $list => $kind) {
            $hit = $this->at($list, $i, $this->lang === 'ar');
            if ($hit !== null) {
                [[$unit, $value], $count] = $hit;
                $tens = $count > 1 && $this->joined($i + $count) && $this->oneNumber($i + $count - 1) == 1 ? $this->look($i + $count) : null;
                if ($tens !== null && $tens[0] === 'value' && $tens[2] && $tens[1] >= 20 && $tens[1] <= 90) {
                    continue; // في الأسبوع واحد وعشرين ألف is 21,000 in the week, and no "one week"
                }
                $half = $this->partAnd($i + $count);

                return [new Fact($kind, Text::tidy($value + ($half ?? 0)), $unit), $i + $count + ($half === null ? 0 : 1)];
            }
        }

        return null;
    }

    /** "Cents", فلس or ہللہ stands at word [$k] or right behind it. */
    private function isSmallMoney(int $k): bool
    {
        return array_any($this->b->smallMoney, fn (array $small): bool => $small[0]->at($this->toks, $k + 1) !== null || $small[0]->at($this->toks, $k) !== null);
    }

    /** Behind the word "minutes" when it stands there. */
    private function afterMinutes(int $j): int
    {
        $hit = $this->at('duration', $j);

        return $hit !== null && $hit[0] === 'minute' ? $j + $hit[1] : $j;
    }

    /**
     * What stands behind an hour with a name: الساعة السابعة والنصف, إلا ربعا, وعشر دقائق. The time in hours and the next token.
     *
     * @return array{0: int|float, 1: int}
     */
    private function hourAndMinutes(int|float $hour, int $j): array
    {
        $link = $this->look($j);
        $sign = ($link[0] ?? '') === 'less' ? -1 : 1;
        if ($link === null || (! $link[2] && ! in_array($link[0], ['less', 'and'], true))) {
            return [$hour, $j];
        }
        $k = in_array($link[0], ['less', 'and'], true) ? $j + 1 : $j;
        $part = $this->look($k);
        if ($part !== null && $part[0] === 'part') {
            return [$hour + $sign * $part[1], $k + 1];
        }
        if ($part !== null && $sign < 0) {
            // من السابعة إلا 10: "to ten", or ten minutes less. Only a third is as sure as a quarter
            return $this->b->has('clock_third', $this->word($k)) ? [$hour - 1 / 3, $k + 1] : [$hour, $j];
        }
        $m = $part !== null && in_array($part[0], ['value', 'digits'], true) ? $this->number($k) : null;

        return $m !== null && Text::isWhole($m['value']) && $m['value'] < 60 ? [$hour + $sign * $m['value'] / 60, $this->afterMinutes($m['next'])] : [$hour, $j];
    }

    /** وتلت, وثلث: and a third of the hour. The next word. */
    private function andAThird(int $j): ?int
    {
        $word = $this->word($j);
        if ($this->lang !== 'ar' || ! $this->joined($j) || ! str_starts_with($word, 'و')) {
            return null;
        }
        if ($word === 'و') {
            return $this->b->has('clock_third', $this->word($j + 1)) ? $j + 2 : null;
        }

        return $this->b->has('clock_third', substr($word, strlen('و'))) ? $j + 1 : null;
    }

    /**
     * الساعة ثلاث ونص, الساعة السابعة, half past three, quarter to five, midnight.
     *
     * @return Got
     */
    private function clockWords(int $i, ?Fact $last): ?array
    {
        $named = $this->at('clock_named', $i);
        if ($named !== null) {
            return [new Fact('time', $named[0][1], $named[0][0]), $i + $named[1]];
        }
        $said = $this->at('clock_before', $i)[1] ?? 0;
        // المرحلة الثانية مساء: the second phase
        $noun = $said === 0 && $i > 0 && $this->joined($i) && preg_match('/^ال.*ه$/us', $this->word($i - 1)) === 1;
        $hour = $noun ? null : $this->at('clock_hours', $i + $said, true);
        if ($hour !== null) {
            [$hours, $next] = $this->hourAndMinutes($hour[0][1], $i + $said + $hour[1]);
            // قبل السابعة, بعد الثامنة والنصف; "the first" and "the second" are more often something else
            $sure = $said === 0 && ($hour[0][1] > 2 || $hours != $hour[0][1]) ? $this->beforeHour($i, $hour[0][1], $last) : null;
            if ($said > 0 || $this->partOfDay($next) !== null || ($sure !== null && $this->hourEnds($next, $sure))) {
                return $this->timeFact($hours, $next, $i);
            }
            // نلتقي الوحدة ونص, الموعد السابعة إلا ربع, السابعة إلا خمس: an hour, or "the seventh" of something. Not الوحدة ونص المبلغ
            $at = $i + $said + $hour[1];
            $part = $this->partAnd($at) !== null || (($this->look($at)[0] ?? '') === 'less' && in_array($this->look($at + 1)[0] ?? '', ['part', 'value', 'digits'], true));
            if ($part && ! $this->ownsThePart($next) && ! ($this->joined($next) && $this->look($next) === null && str_starts_with($this->word($next), 'ال'))) {
                $time = $this->timeFact($hours, $next, $i);
                $time[0]->odd = true;

                return $time;
            }
        }
        $n = $said > 0 && ! $this->isRate($i) ? $this->number($i + 1) : null;
        if ($n !== null) {
            [$value, $next] = [$n['value'], $n['next']];
            $dotted = $next === $i + 2 ? $this->hourWithDot($i + 1) : null;
            if ($dotted !== null) {
                return $this->timeFact($dotted, $next, $i); // الساعة 5.30
            }
            $hour = Text::mod($value, 10);
            $minutes = $value - $hour;
            if ($next === $i + 3 && $hour > 0 && $minutes >= 20 && $minutes < 60 && ($value > 24 || $this->afterMinutes($next) > $next)) {
                return $this->timeFact($hour + $minutes / 60, $this->afterMinutes($next), $i); // الساعة خمس وعشرين دقيقة = 5:20
            }
            $third = Text::isWhole($value) && $value >= 1 && $value <= 12 ? $this->andAThird($next) : null;
            if ($third !== null) {
                return $this->timeFact($value + 1 / 3, $third, $i); // الساعة حداشر وتلت
            }
            if ($value >= 0 && $value <= 24) {
                $k = $this->look($next);
                $more = $k !== null && $k[0] === 'value' && $k[2] ? $this->number($next) : null;
                if ($more !== null && Text::isWhole($more['value']) && $more['value'] < 60) { // الساعة خمس وعشر = 5:10, ثلاث ونص وخمس = 3:35
                    [$value, $next] = [$value + $more['value'] / 60, $more['next']];
                }

                return $this->timeFact($value, $this->afterMinutes($next), $i);
            }
        }
        $is = fn (string $list, int $at): bool => $this->b->has($list, $this->word($at));
        // ہاف پاس 6 has lost the t of "past": a time that is never clear
        $cut = $is('perhaps_half', $i) || $is('perhaps_past', $i + 1);
        $part = $is('part_of_hour_half', $i) || $is('perhaps_half', $i) ? 0.5 : ($is('part_of_hour_quarter', $i) ? 0.25 : null);
        $side = $is('part_of_hour_past', $i + 1) || $is('perhaps_past', $i + 1) ? 1 : ($is('part_of_hour_to', $i + 1) ? -1 : null);
        $n = $part !== null && $side !== null ? $this->number($i + 2) : null;
        $isHour = $n !== null && $n['value'] >= 1 && $n['value'] <= 12;
        if ($isHour && (($this->toks[$i]->latin && ! $cut) || (! $this->hasUnitAfter($n['next']) && ! $this->thingAfter($n['next'] - 1)))
            && (! $cut || $this->isHourAlone($i + 1, $n['next']))) {
            $got = $this->timeFact($n['value'] + $side * $part, $n['next'], $i);
            $got[0]->odd = $got[0]->odd || $cut;

            return $got;
        }

        return $this->halfEight($i);
    }

    /** An hour that lost its "past" counts only when nothing stands between its words and no month behind them: ہاف پاس 5 مئی is the fifth of May. */
    private function isHourAlone(int $from, int $next): bool
    {
        $near = fn (int $n): bool => isset($this->toks[$n]) && in_array(Text::strip($this->toks[$n]->gap), ['', '-'], true);

        return array_all(range($from, $next - 1), $near) && ! ($near($next) && $this->at('month', $next) !== null);
    }

    /**
     * "Half eight" is 8:30 in Britain; not "a half eight", "one and a half eight", "half eight hundred".
     *
     * @return Got
     */
    private function halfEight(int $i): ?array
    {
        $eight = $this->toks[$i + 1] ?? null;
        if ($this->word($i) !== 'half' || $eight === null || ! $this->joined($i + 1) || (! $eight->latin && ! Text::startsWithDigit($eight->word))
            || in_array($this->word($i - 1), ['a', 'and', 'the', 'first', 'second', 'other'], true) || $this->look($i - 1) !== null
            || ! in_array($this->look($i + 1)[0] ?? '', ['value', 'digits'], true)) {
            return null;
        }
        $n = $this->number($i + 1);

        return $n !== null && self::isHour($n['value']) && ! $this->hasUnitAfter($n['next']) && ! isset($this->countedBy($i)['words'][$this->word($n['next'])])
            ? $this->timeFact($n['value'] + 0.5, $n['next'], $i) : null;
    }

    private static function isHour(int|float $v): bool
    {
        return Text::isWhole($v) && $v >= 1 && $v <= 12;
    }

    /**
     * على سبع, قبل ثنتين ونص, لين عشر, من تسع لخمس: the Gulf leaves الساعة out. Such a word stands before the hour; true when
     * nothing but an hour or something counted can follow it (قبل, لين).
     */
    private function beforeHour(int $i, int|float $value, ?Fact $last): ?bool
    {
        if ($this->lang !== 'ar' || $i === 0 || ! $this->joined($i)) {
            return null;
        }
        $word = $this->word($i - 1);
        $hour = $last !== null && $last->kind === 'time' ? $last : null;
        // من تسع لخمس, من تسع إلى خمس, على سبع ثمان
        if (($hour !== null && $hour->end === $this->toks[$i - 1]->end && (($this->look($i)[3] ?? false) || Text::same($hour->value + 60, $value * 60)))
            || ($hour !== null && $i > 1 && $hour->end === $this->toks[$i - 2]->end && $this->b->has('hour_to', $word))
            || $this->b->has('hour_sure', $word)) {
            return true;
        }
        // نقسمها على خمس, تسع على عشر, ثلاث من خمس
        $counted = $i > 1 && (Text::startsWithDigit($this->word($i - 2)) || $this->look($i - 2) !== null || $this->b->has('hour_not_after', $this->word($i - 2)));

        return $this->b->has('hour_open', $word) && ! $counted ? false : null;
    }

    /** Nothing that is counted follows the hour before word [$j]: على سبع إن شاء الله, and not على خمس مراحل. */
    private function hourEnds(int $j, bool $sure): bool
    {
        if ($this->endsPart($j)) {
            return true;
        }
        if ($this->unitAt($j) || $this->thingAfter($j - 1) || $this->monthBehind($j) !== null) {
            return false; // قبل اثنا عشر يونيو
        }
        // من ثلاث إلى خمس أيام, من خمس لسبعة آلاف
        $to = $this->b->has('hour_to', $this->word($j)) ? $j + 1 : $j;
        $k = $this->look($j);
        $n = $to > $j || ($k !== null && ($k[3] || ! $k[2])) ? $this->number($to) : null;
        if ($n !== null) {
            return $n['value'] < 13 && ! $this->unitAt($n['next']) && ! $this->thingAfter($n['next'] - 1);
        }

        return $sure || (str_starts_with($this->word($j), 'و') && $k === null) || $this->known($j) || $this->b->has('hour_then', $this->word($j));
    }

    /** سبع and not سبعة: the form an hour has. الثلاث and الأربع may be a Tuesday and a Wednesday. */
    private function hourForm(int $i, int|float $value): bool
    {
        $word = $this->word($i);
        if (($value >= 11 && $value < 13 && ! Text::startsWithDigit($word)) || $this->b->has('hour_words', $word)) {
            return true;
        }

        return array_any(Text::arabicPrefixes($word), fn (array $form): bool => $this->b->has('hour_words', $form[1])
            && ! (preg_match('/[ال]ل$/u', $form[0]) === 1 && preg_match('/^(?:ثلا|تلا|ارب)/u', $form[1]) === 1));
    }

    /**
     * ten past five, twenty to six, پانچ بج کر دس منٹ, پانچ بجنے میں دس منٹ, نو پینتالیس بجے. [$value] is the number at [$i],
     * [$j] the next word.
     *
     * @return Got
     */
    private function minutesAndHour(int $i, int|float $value, int $j): ?array
    {
        if (str_starts_with($this->lang, 'ur') && Text::isWhole($value) && $value >= 1 && $value <= 12 && $this->joined($j)) {
            $m = $this->number($j);
            $clock = $m !== null && Text::isWhole($m['value']) && $m['value'] >= 13 && $m['value'] < 60 ? $this->at('clock_after', $m['next']) : null;
            if ($m !== null && $clock !== null) {
                return $this->timeFact($value + $m['value'] / 60, $m['next'] + $clock[1], $i); // not دس گیارہ بجے, "ten or eleven"
            }
        }
        foreach (['past_ur' => 1, 'to_ur' => -1] as $list => $sign) {
            $hit = $value >= 1 && $value <= 24 ? $this->at($list, $j) : null;
            $m = $hit === null ? null : $this->number($j + $hit[1]);
            if ($m !== null && $m['value'] < 60) {
                return $this->timeFact($value + $sign * $m['value'] / 60, $this->afterMinutes($m['next']), $i);
            }
        }
        $k = $this->afterMinutes($j);
        $near = fn (int $n): bool => isset($this->toks[$n]) && in_array(Text::strip($this->toks[$n]->gap), ['', '-'], true);
        $otherLetters = isset($this->toks[$k]) && ! $this->toks[$k]->latin && ($this->b->has('part_of_hour_past', $this->word($k))
            || ($this->b->has('perhaps_past', $this->word($k)) && $this->isEnglishWord($i) && $this->isEnglishWord($k + 1))); // ٹین پاسٹ فائیو, "ten past five"
        if ((! $otherLetters && ! ($this->toks[$k]->latin ?? false)) || ! $near($k) || ! $near($k + 1) || ! Text::isWhole($value) || $value < 1 || $value >= 60) {
            return null; // "(version 5) before 1 pm"
        }
        $word = $this->word($k);
        $hour = $this->number($k + 1);
        if ($hour === null || ! self::isHour($hour['value']) || $this->hasUnitAfter($hour['next']) || isset($this->countedBy($k)['words'][$this->word($hour['next'])])) {
            return null;
        }
        $five = Text::mod($value, 5) == 0;
        if ($otherLetters) {
            $got = $five && $this->isHourAlone($k, $hour['next']) ? $this->timeFact($hour['value'] + $value / 60, $hour['next'], $i) : null;
            if ($got !== null) {
                $got[0]->odd = true;
            }

            return $got;
        }
        if ($word === 'past' || ($five && $this->b->has('past', $word))) {
            return $this->timeFact($hour['value'] + $value / 60, $hour['next'], $i);
        }
        // "five to ten" is a range, "at five to ten" and "ten to five" are not
        if ($five && $value < 30 && $this->b->has('to', $word) && ($value > $hour['value'] || $this->word($i - 1) === 'at')) {
            return $this->timeFact($hour['value'] - $value / 60, $hour['next'], $i);
        }

        return null;
    }

    /**
     * am, pm or night: which half of the day the night is depends on the hour.
     *
     * @return array{0: string, 1: int}|null
     */
    private function partOfDay(int $n): ?array
    {
        $best = null;
        foreach (['am', 'pm', 'night'] as $list) {
            $hit = $this->at($list, $n);
            if ($hit !== null && $hit[1] > ($best[1] ?? 0)) {
                $best = [(string) $hit[0], $hit[1]];
            }
        }

        return $best;
    }

    /** @return array{0: Fact, 1: int} */
    private function timeFact(int|float $hours, int $j, int $i): array
    {
        $minutes = Text::roundHalfEven($hours * 60);
        $half = null;
        // صبح نو بجے: the part of the day directly before, when no other fact has used it
        for ($back = 1; $back <= 2 && $half === null; $back++) {
            $hit = $i >= $back + $this->used ? $this->partOfDay($i - $back) : null;
            $half = $hit !== null && $hit[1] === $back ? $hit[0] : null;
        }
        // الساعة 5 م; not م. خالد
        if ($half === null && $this->joined($j) && ! str_starts_with($this->toks[$j + 1]->gap ?? '', '.') && isset($this->b->clockLetter[$this->word($j)])) {
            $half = $this->b->clockLetter[$this->word($j++)];
        }
        $comma = false;
        for ($n = $j; $half === null && $n < min($j + 3, $this->n); $n++) {
            $gap = $this->toks[$n]->gap;
            $comma = $comma || preg_match('/[,،]/u', $gap);
            if ($this->b->has('not', $this->word($n)) || preg_match('/[.;؛?؟!۔\n]/u', $gap)) {
                break; // نو بجے نہیں، رات دس بجے
            }
            if (in_array($this->look($n)[0] ?? '', ['value', 'digits', 'teen'], true)) {
                break; // من تسع إلى خمس العصر
            }
            $hit = $this->partOfDay($n);
            if ($hit === null) {
                continue;
            }
            $next = $n + $hit[1];
            if (($n > $j || $comma) && ($this->number($next) !== null || $this->at('clock_before', $next) !== null)) {
                break; // it belongs to the next hour
            }
            $half = $hit[0];
            $j = $next;
            break;
        }
        for ($back = 1; $back <= 3 && $half === null; $back++) { // شام کو پانچ بجے
            $half = $i >= $back ? ($this->partOfDay($i - $back)[0] ?? null) : null;
        }
        if ($minutes >= 24 * 60) {
            $minutes -= 24 * 60; // 24:00
        } elseif ($minutes >= 13 * 60) {
            $minutes -= 12 * 60;
            $half = 'pm';
        }
        if ($half === 'night') { // رات دو بجے is 2 am, رات دس بجے 10 pm, and twelve at night is midnight
            $half = $minutes >= 12 * 60 || $minutes < 5 * 60 ? 'am' : 'pm';
        }

        return [new Fact('time', $minutes, $half), $j];
    }

    /** @return Got */
    private function namedDay(int $i): ?array
    {
        foreach (['before', 'after'] as $list) { // بعد العصر, after Eid
            $rel = $this->at($list, $i);
            foreach ($rel === null ? [] : ['prayer', 'event'] as $kind) {
                $hit = $this->at($kind, $i + $rel[1]);
                if ($hit !== null) {
                    return [new Fact($kind, $hit[0], $rel[0]), $i + $rel[1] + $hit[1]];
                }
            }
        }
        foreach (str_starts_with($this->lang, 'ur') ? ['prayer', 'event'] : [] as $kind) { // عصر کے بعد, eid se pehle
            $hit = $this->at($kind, $i);
            foreach ($hit === null ? [] : ['before', 'after'] as $list) {
                $rel = $this->at($list, $i + $hit[1]);
                if ($rel !== null) {
                    return [new Fact($kind, $hit[0], $rel[0]), $i + $hit[1] + $rel[1]];
                }
            }
        }
        $hit = $this->at('event', $i);
        if ($hit !== null && ($this->b->has('event_always', (string) $hit[0]) || $this->isEventNear($i, $hit[1]))) {
            return [new Fact('event', $hit[0]), $i + $hit[1]];
        }
        // اليوم الخامس عشر is the fifteenth day; اليوم الثالثة عصرا is today at three
        $theDay = $this->lang === 'ar' && $this->word($i) === 'اليوم' && str_starts_with($this->word($i + 1), 'ال')
            && isset($this->b->words->ordinal[substr($this->word($i + 1), strlen('ال'))]);
        $hit = $theDay ? null : $this->at('day', $i);
        if ($hit !== null) {
            [$isKal, $behind] = [$hit[0] === 'kal', $i + $hit[1]];

            return [new Fact('day', $hit[0], twoMeanings: Lists::all()->twoMeanings[$hit[0]] ?? [], orTotal: $isKal && $this->mayBeTotal($behind), weak: $isKal && $this->isTotal($behind)), $behind];
        }
        $weekday = $this->weekday($i);
        if ($weekday !== null && ! $this->isDayNumber($i + $weekday[1])) {
            return [new Fact('weekday', $weekday[0]), $i + $weekday[1]];
        }
        $day = $this->saturday($i) ?? $this->firstOfMonth($i);
        if ($day !== null) {
            return $day;
        }
        $month = $this->monthByNumber($i);
        if ($month !== null) {
            return [new Fact('month', $month[0]), $month[1]];
        }
        $hit = $this->at('month', $i);

        return $hit === null ? null : $this->monthFact($i, (string) $hit[0], $i + $hit[1]);
    }

    /** @return array{0: mixed, 1: int}|null */
    private function weekday(int $i): ?array
    {
        if ($this->lang !== 'ar') {
            return $this->at('weekday', $i);
        }
        if ($this->word($i) === 'كل') {
            return null; // كل جمعة: the day begins behind the "every"
        }
        $every = $this->word($i - 1) === 'كل' ? $this->at('weekday', $i - 1) : null;

        return $this->at('weekday', $i) ?? ($every !== null && $every[1] > 1 ? [$every[0], $every[1] - 1] : null)
            ?? (preg_match('/^[وبلف]/u', $this->word($i)) === 1 ? $this->at('weekday', $i, true) : null);
    }

    /**
     * ہفتے کو, ہفتے تک: on Saturday, by Saturday, and perhaps the week. ہفتے نہیں، اتوار کو and ہفتہ اتوار: beside another day it is
     * one too.
     *
     * @return Got
     */
    private function saturday(int $i): ?array
    {
        if (! $this->b->has('saturday', $this->word($i)) || $this->b->has('saturday_not_after', $this->word($i - 1))) {
            return null;
        }
        $day = function (int $step) use ($i): bool {
            for ($k = $i + $step; abs($k - $i) <= 4 && isset($this->toks[$k]); $k += $step) {
                if ($this->at('weekday', $k) !== null) {
                    return true;
                }
                if (! $this->b->has('saturday_between', $this->word($k)) && ! $this->b->has('not', $this->word($k))) {
                    return false;
                }
            }

            return false;
        };
        $then = $this->b->has('saturday_then', $this->word($i + 1));

        return $then || $day(1) || $day(-1) ? [new Fact('weekday', 'saturday', twoMeanings: ['week', 'saturday']), $then ? $i + 2 : $i + 1] : null;
    }

    /**
     * شهر ثلاثة is March, as the Gulf says it. شهر واحد is one month as well, and "every month 5" is no May.
     *
     * @return array{0: string, 1: int}|null
     */
    private function monthByNumber(int $i): ?array
    {
        $word = $this->word($i);
        $named = $this->b->has('month_word', $word)
            || array_any(Text::arabicPrefixes($word), fn (array $form): bool => ! str_ends_with($form[0], 'ال') && $this->b->has('month_word', $form[1]));
        if ($this->lang !== 'ar' || ! $named || ($i > 0 && $this->b->has('month_word_not_after', $this->word($i - 1))) || ! $this->joined($i + 1)) {
            return null;
        }
        $n = $this->number($i + 1);

        return $n !== null && Text::isWhole($n['value']) && $n['value'] >= 2 && $n['value'] <= 12 && ! $this->unitAt($n['next']) && ! $this->thingAfter($n['next'] - 1)
            ? [Text::str($n['value']), $n['next']] : null;
    }

    /**
     * The month behind a day: "15 January", "15th of January", 15 من يناير, يوم 15 شهر 3.
     *
     * @return array{0: string, 1: int}|null
     */
    private function monthBehind(int $j): ?array
    {
        $at = in_array($this->word($j), self::ORDINAL, true) ? $j + 1 : $j;
        $link = $this->b->has('month_link', $this->word($at));
        $at += $link ? 1 : 0;
        if ($at >= $this->n || (! $link && ! $this->mayJoin($at))) {
            return null;
        }
        $month = $this->monthByNumber($at);
        if ($month !== null) {
            return $month;
        }
        $at += $this->b->has('month_word', $this->word($at)) ? 1 : 0;
        $hit = $this->at('month', $at);
        ['letter' => $letter, 'behind' => $behind] = $this->b->monthJoined;
        if ($hit === null && $letter !== '' && $j >= 2 && isset($behind[$this->word($j - 2)]) && str_starts_with($this->word($at), $letter)) {
            $hit = $this->at('month', $at, true); // 7 ليونيو
        }

        return $hit === null ? null : [(string) $hit[0], $at + $hit[1]];
    }

    /**
     * یکم دسمبر, پہلی دسمبر, پہلی تاریخ: the first of a month.
     *
     * @return Got
     */
    private function firstOfMonth(int $i): ?array
    {
        $always = $this->b->has('first_day', $this->word($i));
        if (! $always && ! $this->b->has('first_day_before_month', $this->word($i))) {
            return null;
        }
        $month = $this->monthBehind($i + 1);
        if ($month !== null) {
            return $this->withYear(1, ...$month);
        }
        $date = $this->b->has('date_word', $this->word($i + 1));

        return $always || $date ? [new Fact('date', '1'), $date ? $i + 2 : $i + 1] : null;
    }

    /**
     * A month, with its day when one follows: "October 4th", "January 15, 2027". In other letters only an ordinal (مارچ
     * سکسٹینتھ) or a number that counts nothing: نبدأ ماي 6.
     *
     * @return array{0: Fact, 1: int}
     */
    private function monthFact(int $i, string $month, int $next): array
    {
        $latin = $this->toks[$i]->latin;
        $next = $latin && $this->word($next) === 'the' && $this->ordinal($next + 1) !== null ? $next + 1 : $next; // May the fifth
        if (str_starts_with($this->lang, 'ur')) {
            $n = $this->number($next + 1);
            $day = $n !== null ? [$n['value'], $n['next']] : $this->ordinal($next + 1) ?? ($this->b->has('first_day_before_month', $this->word($next + 1)) ? [1, $next + 2] : null);
            if ($day !== null && self::isDay($day[0]) && $this->b->has('date_word', $this->word($day[1]))) {
                return $this->withYear($day[0], $month, $day[1] + 1); // نومبر کی پچیس تاریخ, مارچ کی پہلی تاریخ
            }
        }
        $gap = $this->toks[$next]->gap ?? ',';
        $day = str_contains($gap, ',') ? null : $this->ordinal($next);
        if ($day !== null && ($latin || isset($this->b->words->loanOrdinal[$this->word($day[1] - 1)]))) {
            return $this->withYear($day[0], $month, $day[1]);
        }
        $n = preg_match('/[,،]/u', $gap) === 1 ? null : $this->number($next);
        if ($n !== null && self::isDay($n['value'])) {
            $after = $n['next'];
            if ($latin || ! isset($this->toks[$after]) || preg_match('/[.,،?؟!۔:]/u', $this->toks[$after]->gap) === 1 || $this->b->has('month_first', $this->word($after))) {
                return $this->withYear($n['value'], $month, in_array($this->word($after), self::ORDINAL, true) ? $after + 1 : $after);
            }
        }

        // march, may, جون; "in May" is the month
        $sure = isset($this->b->monthSureAfter[$this->word($i - 1)][$this->word($i)]);

        return [new Fact('month', $month, weak: $this->b->has('month_needs_day', $this->word($i)) && ! $sure), $next];
    }

    private static function isDay(int|float $v): bool
    {
        return Text::isWhole($v) && $v >= 1 && $v <= 31;
    }

    /** يوم اثنين وعشرين is the 22nd, يوم اثنين مايو the 2nd of May; يوم الاثنين is Monday. */
    private function isDayNumber(int $n): bool
    {
        if ($this->lang !== 'ar' || str_starts_with($this->word($n - 1), 'ال')) {
            return false;
        }
        $k = $this->look($n);

        return ($k !== null && $k[2] && $k[0] === 'value' && $k[1] >= 20) || $this->at('month', $n) !== null;
    }

    /** "during Eid", عید پر: a date. "Eid Mubarak" is not. */
    private function isEventNear(int $i, int $count): bool
    {
        $after = $this->word($i + $count);

        return ! $this->b->has('event_not_before', $after) && ($this->b->has('event_after', $this->word($i - 1)) || $this->b->has('event_before', $after));
    }

    /**
     * کل رقم ساڑھے چار لاکھ, کل رقم کتنی ہے, کل ساٹھ لاکھ بنتے ہیں: kul, "in total", written like kal. As soon as somebody does
     * something (کل کتنے پیسے دیں گے, کل 5 لاکھ دیں گے تو 10 لاکھ بنتے ہیں) it is a day.
     */
    private function isTotal(int $j): bool
    {
        $has = fn (string $list, int $n): bool => $this->b->has($list, $this->word($n));
        $sumsUp = static fn (int $n): bool => $has('total_comes_to', $n);
        if ($has('total_always', $j) || ($has('total_how_many', $j) && $this->isThen($j + 1, $sumsUp))) {
            return true;
        }
        if ($has('total_before_number', $j)
            && ($this->number($j + 1) !== null || ($has('total_how_many', $j + 1) && $this->isThen($j + 2, static fn (int $n): bool => $has('total_is', $n) || $sumsUp($n))))) {
            return true;
        }
        $sum = $this->number($j);

        return $sum !== null && $this->isThen($sum['next'], $sumsUp);
    }

    /** کل کتنے جوڑے چاہییں, کل خرچہ کتنا آئے گا: "in total" or tomorrow, and nobody can read which. کل کتنے بجے is a day. */
    private function mayBeTotal(int $j): bool
    {
        $has = fn (string $list, int $n): bool => $this->b->has($list, $this->word($n));
        $is = static fn (int $n): bool => $has('total_is', $n);
        $willBe = fn (int $n): bool => $has('total_will_be', $n) || ($this->isInThisPart($n + 1) && $this->b->has('total_will_be', $this->word($n).' '.$this->word($n + 1)));

        return ! $this->isTotal($j) && (($has('total_how_many', $j) && $this->isThen($j + 1, $is))
            || ($has('total_before_number', $j) && $has('total_how_many', $j + 1) && $this->isThen($j + 2, $willBe)));
    }

    private function isInThisPart(int $n): bool
    {
        return $n < $this->n && ! $this->beginsPart($n);
    }

    /**
     * The verb right here, or behind the one word that is counted: روپے, جوڑے.
     *
     * @param  Closure(int): bool  $verb
     */
    private function isThen(int $n, Closure $verb): bool
    {
        $isDone = fn (int $n): bool => array_any(['future', 'past', 'done', 'plan'], fn (string $k): bool => isset(Lists::all()->kal[$k][Text::fold($this->word($n), 'ur')]));

        return $this->isInThisPart($n) && ! $this->b->has('total_clock', $this->word($n))
            && ($verb($n) || ($this->isInThisPart($n + 1) && ! $isDone($n) && $verb($n + 1)));
    }

    /**
     * 15 January 2027: the year is the unit.
     *
     * @return array{0: Fact, 1: int}
     */
    private function withYear(int|float $day, string $month, int $j): array
    {
        $year = $this->number($j);
        $said = $year !== null && Text::isWhole($year['value']) && $year['value'] >= 1990 && $year['value'] <= 2100;

        return [new Fact('date', Text::str($day).'-'.$month, $said ? Text::str($year['value']) : null), $said ? $year['next'] : $j];
    }

    /**
     * One digit of a code, also "double five" and "triple zero": what it writes, and the next word.
     *
     * @return array{0: string, 1: int}|null
     */
    private function saidDigit(int $j): ?array
    {
        if (! isset($this->toks[$j])) {
            return null;
        }
        $again = null;
        foreach ($this->lists($j) as $l) {
            $again ??= $l->again[$this->word($j)] ?? null;
        }
        $at = $again === null ? $j : $j + 1;
        $k = $this->look($at);
        $digit = match (true) {
            $k === null => null,
            $k[0] === 'value' && Text::isWhole($k[1]) && $k[1] <= 9 && ! $k[2] => Text::str($k[1]),
            $k[0] === 'digits' && strlen($this->word($at)) === 1 => $this->word($at),
            default => null,
        };
        if ($digit === null || in_array($this->look($at + 1)[0] ?? '', ['hundred', 'scale'], true)) {
            return null; // صفر تین سو پینتالیس
        }

        return [str_repeat($digit, (int) ($again ?? 1)), $at + 1];
    }

    /**
     * صفر تین سو پینتالیس، بارہ چونتیس: a number that begins with a zero goes on in groups behind [$digits].
     *
     * @return Got
     */
    private function codeInGroups(string $digits, int $j): ?array
    {
        [$whole, $at] = [$digits, $j];
        while (isset($this->toks[$at]) && in_array(Text::strip($this->toks[$at]->gap), ['', ',', '،', '-'], true)) {
            // a single digit only when more of the number follows it, or nothing at all
            $group = $this->saidDigit($at);
            if ($group === null || (! $this->endsPart($group[1]) && $this->look($group[1]) === null)) {
                $n = $this->number($at);
                $group = $n !== null && Text::isWhole($n['value']) && $n['value'] >= 10 ? [Text::str($n['value']), $n['next']] : null;
            }
            if ($group === null || $this->hasUnitAfter($group[1]) || strlen($whole.$group[0]) > 15) {
                break;
            }
            $whole .= $group[0];
            $at = $group[1];
        }

        return $at > $j && strlen($whole) >= 7 ? [new Fact('code', $whole), $at] : null;
    }

    /**
     * "zero five five one two..." is a phone or order number: keep the digits, do not add them up.
     *
     * @return Got
     */
    private function spelledCode(int $i): ?array
    {
        $digits = '';
        $j = $i;
        while (($said = $this->saidDigit($j)) !== null) {
            $digits .= $said[0];
            $j = $said[1];
        }
        $code = str_starts_with($digits, '0') ? $this->codeInGroups($digits, $j) : null;
        if ($code !== null || strlen($digits) >= 4) {
            return $code ?? [new Fact('code', $digits), $j];
        }
        $w = $this->word($i);
        if (! Text::allDigits($w)) {
            return null;
        }
        // 055-123-4567, +971 50 123 4567, 0300 1234567; at most 15 digits, and the price behind a whole number is no part of it
        $whole = $w;
        $dashed = true;
        for ($j = $i + 1; Text::allDigits($part = $this->word($j)) && strlen($part) >= 2 && strlen($part) <= 10 && strlen($whole.$part) <= 15
            && in_array($this->toks[$j]->gap, [' ', '-'], true) && ! (strlen($whole) >= 9 && $this->hasUnitAfter($j + 1)); $j++) {
            $whole .= $part;
            $dashed = $dashed && $this->toks[$j]->gap === '-';
        }
        $groups = $j - $i;
        if ($groups > 1 && strlen($whole) >= 9
            && (($w[0] === '0' && strlen($w) > 1) || str_ends_with($this->toks[$i]->gap, '+') || ($dashed && $groups >= 3))) {
            return [new Fact('code', $whole), $j];
        }
        $money = $this->hasUnitAfter($i + 1) || $this->unitBefore($i) !== null || (str_ends_with($w, '000') && $w[0] !== '0');
        if ((strlen($w) >= 7 || (strlen($w) > 1 && $w[0] === '0')) && ! ($money && strlen($w) < 10)) {
            return [new Fact('code', $w), $i + 1];
        }

        return null;
    }

    /**
     * 15/1/2027, 2027-01-15, 15.01.2027, 15/3: the day and the month, and the year when it was said.
     *
     * @return Got
     */
    private function digitDate(int $i): ?array
    {
        $w = $this->word($i);
        $slash = str_contains($w, '/');
        $dash = fn (int $n): bool => Text::allDigits($this->word($n)) && $this->toks[$n]->gap === '-';
        if ($slash) {
            [$parts, $next] = [explode('/', $w), $i + 1];
        } elseif (substr_count($w, '.') === 2) {
            [$parts, $next] = [explode('.', $w), $i + 1];
        } elseif (Text::allDigits($w) && $dash($i + 1) && $dash($i + 2)) {
            [$parts, $next] = [[$w, $this->word($i + 1), $this->word($i + 2)], $i + 3];
        } else {
            return null;
        }
        $year = static fn (string $x): ?string => match (true) {
            ! Text::allDigits($x) => null,
            strlen($x) === 4 && (int) $x >= 1900 && (int) $x <= 2100 => $x,
            strlen($x) === 2 && $slash => (string) (2000 + (int) $x),
            default => null,
        };
        $date = static function (string $a, string $b): ?string {
            if (! Text::allDigits($a) || ! Text::allDigits($b)) {
                return null;
            }
            [$d, $m] = (int) $b > 12 && (int) $a <= 12 ? [(int) $b, (int) $a] : [(int) $a, (int) $b]; // 1/15/2027

            return $d >= 1 && $d <= 31 && $m >= 1 && $m <= 12 ? "{$d}-{$m}" : null;
        };
        $nothing = $slash ? [null, $next] : null;
        if (count($parts) === 3) {
            [$a, $b, $c] = $parts;
            if (strlen($a) === 4 && $year($a) !== null && $date($c, $b) !== null) {
                return [new Fact('date', $date($c, $b), $year($a)), $next];
            }

            return $date($a, $b) !== null && ($slash || $year($c) !== null) ? [new Fact('date', $date($a, $b), $year($c)), $next] : $nothing;
        }
        // 15/3 is a date, 24/7 and 1/2 are not; 5/3 may be one: it is compared, not listed
        if (count($parts) === 2 && ! in_array($w, ['1/2', '1/3', '1/4', '2/3', '3/4', '24/7'], true) && ($value = $date($parts[0], $parts[1])) !== null) {
            return [new Fact('date', $value, weak: (int) $parts[0] <= 12 && (int) $parts[1] <= 12), $next];
        }

        return $nothing;
    }

    /**
     * يومين ثلاث = two or three days, ألفين ثلاثة = two or three thousand: a bare three after a word that means two. Gives
     * the size of the "two" and its kind and unit.
     *
     * @return array{0: int|float, 1: array{0: string, 1: string|null}|null}|null
     */
    private function afterAPair(int $i, ?Fact $last): ?array
    {
        $k = $this->look($i);
        if ($last === null || $k === null || $this->lang !== 'ar' || ! $this->joined($i) || $k[0] !== 'value' || $k[1] != 3 || $k[2]
            || $last->start !== $this->toks[$i - 1]->start || $last->end !== $this->toks[$i - 1]->end) {
            return null;
        }
        $value = Text::number($last->value);
        if (($this->look($i - 1)[0] ?? '') === 'dual') {
            return $value === null ? null : [$value / 2, null];
        }

        return $value == 2 && in_array($last->kind, ['duration', 'amount'], true) ? [1, [$last->kind, $last->unit]] : null;
    }

    /** The word stands alone in front of [$i]: no other fact used it and no list knows it. */
    private function isUnknownBefore(int $i): bool
    {
        return $i > 0 && $i > $this->used && $this->joined($i) && $this->look($i - 1) === null && ! $this->known($i - 1);
    }

    /** A word of another list: money, a week, a day, "after", "not". */
    private function known(int $i): bool
    {
        return $this->isAny(['currency', 'percent', 'duration', 'per', 'weekday', 'month', 'day', 'prayer', 'event', 'before', 'after', 'maybe_not'], $i, $this->lang === 'ar')
            || $this->b->has('not', $this->word($i));
    }

    /** The word before a bare "thousand" looks like an English number in other letters, spelled in a way no list has. */
    private function looksLikeNumber(string $word): bool
    {
        $chars = mb_str_split($word);
        $close = static function (string $x, float $from, int $least) use ($word, $chars): bool {
            if ($x === '' || mb_substr($x, 0, 1) !== mb_substr($word, 0, 1)) {
                return false;
            }
            $y = mb_str_split($x);
            [$n, $m] = [count($chars), count($y)];

            // No row of equal letters is longer than the shorter word.
            return $m >= $least && 2 * min($n, $m) / ($n + $m) >= $from && (new Matcher($chars, $y))->ratio() >= $from;
        };

        return (count($chars) >= 4 && array_any($this->b->words->loan, static fn (string $x): bool => $close($x, 0.75, 1)))
            || (count($chars) >= 5 && array_any(array_keys($this->b->words->value), static fn (int|string $x): bool => $close((string) $x, 0.8, 5)));
    }

    /**
     * Where a number begins that nobody can read whole, although a part of it can be read: سیوون تھاؤزنڈ is no 1000, ساھے تین
     * لاکھ no 300,000, and "one lakh pachs thousand" neither 100,000 nor 1,000.
     */
    private function unreadFrom(int $i, bool $bare, ?Fact $last): ?int
    {
        if (! $this->isUnknownBefore($i)) {
            return null;
        }
        $l = $this->b->words;
        $word = $this->word($i - 1);
        if (isset($l->likeNoNumber[$word]) || str_ends_with($word, Book::OTHER)) {
            return null;
        }
        $first = mb_substr($word, 0, 1);
        $near = static fn (int|string $k, int $least): bool => mb_substr((string) $k, 0, 1) === $first && mb_strlen((string) $k) >= $least && Text::oneSlip((string) $k, $word);
        if (mb_strlen($word) >= 4 && ! isset($l->partOrAll[$word]) && array_any(array_keys($l->prefixPart), static fn (int|string $k): bool => $near($k, 5))) {
            return $this->toks[$i - 1]->start;
        }
        if (! $bare) {
            return null;
        }
        $before = $last !== null && $i >= 2 && $last->kind === 'number' && Text::number($last->value) !== null && $last->end === $this->toks[$i - 2]->end && $this->joined($i - 1) ? $last : null;
        // آون for باون: the first letter is lost
        $end = self::oneWord('', $word);
        $headless = static fn (int|string $k): bool => mb_substr((string) $k, 1) === $end;
        if ($this->looksLikeNumber($word) || (mb_strlen($word) >= 3 && array_any(array_keys($l->value), $headless))) {
            return $before->start ?? $this->toks[$i - 1]->start;
        }
        // سٹر سٹھ ہزار: a number word in two pieces, and one letter of it is another
        if ($i >= $this->used + 2 && $this->joined($i - 1)) {
            $both = self::oneWord($this->word($i - 2), $word);
            if (array_any(array_keys($l->value), static fn (int|string $k): bool => mb_strlen((string) $k) >= 5 && mb_substr((string) $k, 0, 1) === mb_substr($both, 0, 1) && Text::oneSlip((string) $k, $both))) {
                return $this->toks[$i - 2]->start;
            }
        }

        return $before !== null && mb_strlen($word) >= 3 && array_any([...array_keys($l->value), ...array_keys($l->hundreds)], static fn (int|string $k): bool => $near($k, 3))
            ? $before->start : null;
    }

    /**
     * @param  list<Fact>  $facts
     * @return Got
     */
    private function numberFact(int $i, ?Fact $last, array $facts): ?array
    {
        $t = $this->toks[$i];
        $digits = Text::startsWithDigit($t->word);
        $special = ($digits ? $this->digitDate($i) : null) ?? $this->spelledCode($i) ?? $this->arabicDay($i) ?? $this->arabicDayInWords($i, $facts);
        if ($special !== null) {
            return $special;
        }
        if ($digits && preg_match('/^(\d{1,2}):(\d{2})$/', $t->word, $m) && (int) $m[1] <= 24 && (int) $m[2] < 60) {
            return $this->timeFact((int) $m[1] + (int) $m[2] / 60, $i + 1, $i);
        }
        $part = $this->partOfPayment($i, $facts);
        if ($part !== null) {
            return $part;
        }
        $ordinal = $this->ordinal($i);
        if ($ordinal !== null) {
            return $this->ordinalFact($i, ...$ordinal);
        }
        $n = $this->number($i);
        if ($n === null) {
            return $this->oneUnit($i);
        }
        ['value' => $value, 'next' => $j, 'also' => $also, 'size' => $size, 'range' => $range, 'bare' => $bare] = $n;
        $single = $j === $i + 1;
        $asHour = ($single ? $this->hourWithDot($i) : null) ?? $value;
        $two = $single ? $this->afterAPair($i, $last) : null;
        if ($two !== null) {
            $value = Text::tidy($value * $two[0]);
            $range = $two[0];
        }
        $from = $this->unreadFrom($i, $bare, $last);
        if ($from !== null) {
            return $this->unread($from, $j);
        }
        if ($bare && $i > 0 && $this->joined($i) && array_any($this->lists($i - 1), fn (Words $l): bool => isset($l->vague[$this->word($i - 1)]))) {
            // "a few thousand": compared with what the other ear heard, never listed
            $start = $this->toks[$i - 1]->start;

            return [new Fact('number', $this->slice($start, $this->toks[$j - 1]->end), start: $start, weak: true), $j];
        }
        if ($bare && $this->isPlural($i)) {
            // خمشة آلاف ريال: the number in front is lost. آلاف الريالات and "thousands of riyals" are none
            if ($this->lang === 'ar' && $this->at('currency', $j) !== null) {
                return $this->unread($this->toks[$this->isLikeANumberBefore($i) ? $i - 1 : $i]->start, $j);
            }

            return [new Fact('number', $this->slice($t->start, $this->toks[$j - 1]->end), weak: true), $j];
        }
        $time = $this->minutesAndHour($i, $value, $j);
        if ($time !== null) {
            return $time;
        }
        $oh = $this->afterOh($i, $value, $j);
        if ($oh !== null) {
            return $this->timeFact($value + $oh[0] / 60, $oh[1], $i); // five oh five pm
        }
        // حداشر وتلت: nothing else is counted in thirds, unless a unit stands behind it
        $third = self::isHour($value) ? $this->andAThird($j) : null;
        if ($third !== null && ! $this->hasUnitAfter($third) && ! $this->thingAfter($third - 1)) {
            return $this->timeFact($value + 1 / 3, $third, $i);
        }
        $behind = $j;
        $couple = $this->word($j - 1) === 'couple';
        if ($value < 1 || $couple) { // half a percent, half a riyal, a couple of days
            $k = $this->word($j) === 'of' ? $j + 1 : $j;
            $k = self::small($this->word($k)) ? $k + 1 : $k;
            if ($k > $j && $this->isAny(['percent', 'currency', 'duration'], $k)) {
                $j = $k;
            }
        }
        $point = $two === null || $two[1] === null ? $this->threeAfterPoint($i, $j) : null;
        if ($point !== null) {
            [$value, $range, $also] = [$point, 1, []];
        }
        if (! $this->hasUnitAfter($j)) {
            $at = $this->word($i - 1) === 'at';
            $rate = $at && $this->isRate($i - 1);
            $clock = $rate ? null : array_find($also, static fn (array $a): bool => $a[0] === 'time');
            if ($clock !== null && ($this->isTimeNear($i) || $this->partOfDay($j) !== null)) {
                // "meeting at nine forty five", "nine forty five in the morning"
                [$fact, $next] = $this->timeFact($clock[1] / 60, $j, $i);
                $fact->also = [['number', $value]];

                return [$fact, $next];
            }
            if ($value > 0 && $value <= 12 && in_array($this->lang, ['ar', 'en'], true) && $this->joined($j) && $this->partOfDay($j) !== null) {
                return $this->timeFact($asHour, $j, $i); // خمسة العصر, ten in the morning
            }
            $sure = $value >= 1 && $value < 13 ? $this->beforeHour($i, $value, $last) : null;
            if ($sure !== null && $this->hourEnds($j, $sure)) {
                if ($this->hourForm($i, $value)) {
                    [$fact, $next] = $this->timeFact($asHour, $j, $i);
                    $fact->also = [['number', $value]];

                    return [$fact, $next];
                }
                $also[] = ['time', Text::tidy($asHour * 60)]; // على سبعة, قبل 7
            }
            if ($at && ! $rate && $asHour !== $value && $this->endsPart($j)) {
                return $this->timeFact($asHour, $j, $i); // at 5.30
            }
            if ($at && ! $rate && Text::isWhole($value) && $value >= 1 && $value <= 12) {
                $also[] = ['time', $value * 60]; // "at ten" may be ten o'clock
            }
        }
        $dated = $this->dayOrHour($i, $value, $asHour, $j);
        if ($dated !== null) {
            return $dated;
        }
        if ($this->at('percent', $j) !== null) {
            return [new Fact('percent', $value, also: $also), $j + $this->at('percent', $j)[1]];
        }
        $unit = $this->at('currency', $j, $this->lang === 'ar');
        if ($unit !== null) {
            $small = $this->withSmallMoney($value, (string) $unit[0], $j + $unit[1]);
            if ($small !== null) {
                return [new Fact('amount', $small[0], $unit[0]), $small[1]];
            }
            $hundreds = $this->withHundreds($value, (string) $unit[0], $j + $unit[1]);
            if ($hundreds !== null) {
                return [new Fact('amount', $hundreds[0], $unit[0]), $hundreds[1]];
            }
            $half = $this->partAnd($j + $unit[1]); // تسعة دنانير ونص = 9.5, مليون ريال ونص = 1,500,000

            return [
                new Fact('amount', $half === null ? $value : Text::tidy($value + $half * $size), $unit[0], also: $also, size: $range, bare: $bare),
                $j + $unit[1] + ($half === null ? 0 : 1),
            ];
        }
        $k = $j;
        while ($k < $j + 2 && in_array($this->word($k), ['business', 'working', 'calendar', 'full', 'more', 'كامله', 'مكمل'], true)) {
            $k++;
        }
        $unit = isset($this->toks[$k]) && Text::strip($this->toks[$k]->gap) !== '/' ? $this->durationAt($k) : null;
        // 5000 يوم 25 is 5,000 on the 25th and no 5,000 days; 30 يوم 25, ألف يوم 25 and مدة العقد 1000 يوم 20 may be both, and
        // 5000 يوم واحد is for one day, so they ask
        $which = $unit !== null && $this->saysWhichDay($k, $facts);
        if ($unit !== null && (! $which || $value < 1000 || ($bare && $single) || $this->isOneAlone($k + 1) || $this->mayCountDays($i, $k, $facts))) {
            $half = $this->partAnd($k + $unit[1]); // ساعة ونص

            return [
                new Fact('duration', Text::tidy($value + ($half ?? 0)), $unit[0], also: $also, soft: $half === null && ($value == 1 || $couple), odd: $which),
                $k + $unit[1] + ($half === null ? 0 : 1),
            ];
        }
        $front = $this->unitBefore($i);
        if ($front !== null) {
            $small = $this->withSmallMoney($value, $front[0], $behind);
            if ($small !== null) {
                return [new Fact('amount', $small[0], $front[0], start: $this->toks[$front[1]]->start, bare: $bare), $small[1]];
            }

            return [new Fact('amount', $value, $front[0], start: $this->toks[$front[1]]->start, also: $also, size: $range, bare: $bare), $behind];
        }
        if ($two !== null && $two[1] !== null) {
            return [new Fact($two[1][0], $value, $two[1][1]), $behind];
        }
        $fact = new Fact('number', $value, also: $also, size: $range, bare: $bare);
        $correction = $value >= 100 && $i > 0 && $this->b->has('not', $this->word($i - 1)); // مو ألف
        // ألف إلا خمسين, سبعة إلا عشر: both are a part of the question, and none is left out as a word without weight
        $isLess = fn (int $k): bool => ($this->look($k)[0] ?? '') === 'less';
        $ends = fn (Fact $f): bool => in_array($f->kind, ['number', 'time', 'amount'], true) && $f->end === $this->toks[$i - 2]->end;
        $besideLess = $single && ($isLess($j) || ($i > 1 && $isLess($i - 1) && array_any(array_slice($facts, -2), $ends)));
        if ($single && ! $correction && $this->isWeak($i) && ! $this->countsThings($i) && ! $this->footLong($j) && ! $besideLess) {
            // "between two and three"
            $between = isset(Lists::all()->between[$this->word($i - 1)]) && ($this->look($j)[0] ?? '') === 'and';
            $k = $between || $this->b->has('range', $this->word($j)) ? $j + 1 : $j;
            $second = isset($this->toks[$k]) && $this->mayJoin($k) ? $this->number($k) : null;
            // نو سے پانچ بجے: nine is an hour here
            $hour = $k > $j && $second !== null && ($this->at('clock_after', $second['next']) !== null || $this->partOfDay($second['next']) !== null);
            $fact->weak = ($second === null || $second['value'] <= $value) && ! $hour;
            $fact->maybe = ! $fact->weak; // دو تین دن: "two" counts only as the start of "two or three days"
            // "between two and three thousand" is plain. "Between one and one fifty" may be 100 and 150, and "between one and two hundred" one, or a hundred
            $fact->odd = $between && $fact->maybe && $second !== null && $second['value'] / ($second['size'] >= 1000 ? $second['size'] : 1) > 12;
        }

        return [$fact, $behind];
    }

    /** "The euro is at 4.10", "interest stands at 4.25", and not "the price meeting is at 4.10": what stands in front of "at". */
    private function isRate(int $i): bool
    {
        for ($k = $i - 1; $this->word($i) === 'at' && $k >= max(0, $i - 6); $k--) {
            if (preg_match('/[,،.!?؟;۔\\n]/u', $this->toks[$k + 1]->gap) === 1 || $this->b->has('time_near', $this->word($k))) {
                return false;
            }
            if ($this->b->has('no_hour', $this->word($k))) {
                return true;
            }
        }

        return false;
    }

    /** مؤكدة, "confirmed", is no مو كده. */
    private function holdsHamza(int $i): bool
    {
        return str_contains($this->toks[$i]->text, 'ؤ');
    }

    /** "at", or a word like "meeting" up to three words before. */
    private function isTimeNear(int $i): bool
    {
        return $this->word($i - 1) === 'at'
            || array_any([1, 2, 3], fn (int $n): bool => $i >= $n && $this->word($i - $n) !== 'at' && $this->b->has('time_near', $this->word($i - $n)));
    }

    /**
     * A number with what makes it a day or an hour behind it: 13th of May, 5 مايو, 15 تاریخ, نو بجے, 5 pm.
     *
     * @return Got
     */
    private function dayOrHour(int $i, int|float $value, int|float $hour, int $j): ?array
    {
        $after = $this->word($j);
        if (in_array($after, self::ORDINAL, true)) {
            $month = $this->monthBehind($j);
            if ($month !== null) {
                return $this->withYear($value, ...$month);
            }

            // "the 3rd time" counts, "the 3rd" is a day
            return [$this->ordinalCounts($j + 1) ? new Fact('number', $value, weak: true) : new Fact('date', Text::str($value)), $j + 1];
        }
        if (! isset($this->toks[$j])) {
            return null;
        }
        if (self::isDay($value)) {
            $month = $this->monthBehind($j);
            if ($month !== null) {
                return $this->withYear($value, ...$month);
            }
            $event = $value <= 30 ? $this->at('event', $j) : null;
            if ($event !== null && $event[0] === 'ramadan') {
                return [new Fact('date', Text::str($value).'-ramadan'), $j + $event[1]];
            }
            if ($this->at('of_month', $j) !== null) {
                return [new Fact('date', Text::str($value)), $j]; // 15 من كل شهر
            }
            if ($this->b->has('date_word', $after)) {
                return [new Fact('date', Text::str($value)), $j + 1];
            }
        }
        $clock = $value > 0 && $value <= 24 ? $this->at('clock_after', $j) : null;
        if ($clock !== null) {
            return $this->timeFact($hour, $j + $clock[1], $i);
        }

        return $this->toks[$j]->latin && in_array($after, ['am', 'pm', 'a.m', 'p.m'], true) && $value > 0 && $value <= 12 ? $this->timeFact($hour, $j, $i) : null;
    }

    /**
     * يوم 15, تاريخ خمسة مايو: the day of a month.
     *
     * @return Got
     */
    private function arabicDay(int $i): ?array
    {
        if ($this->lang !== 'ar' || ! in_array($this->word($i), ['تاريخ', 'يوم'], true) || $this->isOneAlone($i + 1) || $this->at('weekday', $i + 1) !== null) {
            return null;
        }
        if ($this->look($i + 1)[2] ?? false) {
            return null; // يوم وثلاث ساعات: a day and three hours
        }
        $n = $this->number($i + 1);
        if ($n === null || ! self::isDay($n['value']) || ($this->ordinal($i + 1)[1] ?? 0) > $n['next']) {
            return null; // يوم twenty seventh of January: the seventh belongs to the twenty
        }
        $next = $n['next'];
        $month = $this->monthBehind($next);
        // يوم خمسة ثلاثة: the 5th of March. يوم 25 الاثنين is Monday the 25th, and not February
        if ($month === null && ($this->toks[$next]->gap ?? '') === ' ' && $this->at('weekday', $next) === null) {
            $m = $this->number($next);
            $month = $m !== null && self::isHour($m['value']) && ! $this->unitAt($m['next']) && ! $this->thingAfter($m['next'] - 1) ? [Text::str($m['value']), $m['next']] : null;
        }
        if ($month !== null) {
            return $this->withYear($n['value'], ...$month);
        }

        return [new Fact('date', Text::str($n['value'])), in_array($this->word($next), self::ORDINAL, true) ? $next + 1 : $next];
    }

    /**
     * يوم الخامس والعشرين, يوم الواحد والعشرين, يوم الخامس عشر: the day of the month in words that count it. يوم الثاني may be the next day too, so one to ten
     * asks. With its month behind it is read with the month.
     *
     * @param  list<Fact>  $facts
     * @return Got
     */
    private function arabicDayInWords(int $i, array $facts): ?array
    {
        $at = $i + 1;
        if ($this->lang !== 'ar' || $this->word($i) !== 'يوم' || ! $this->joined($at) || $this->at('weekday', $at) !== null || ! str_starts_with($this->word($at), 'ال')) {
            return null;
        }
        $both = $this->oneAndTen($at, $facts);
        [$day, $next] = $both !== null ? [$both[1], $both[0] + 1] : $this->ordinal($at) ?? [0, $at];
        $counted = $this->joined($next) && ($this->unitAt($next) || $this->isSize($next));
        if (! self::isDay($day) || $counted || $this->monthBehind($next) !== null || $this->at('of_month', $next) !== null) {
            return null;
        }

        return [new Fact('date', Text::str($day), odd: $day <= 10), $next];
    }

    /**
     * سیوون تھاؤزنڈ روپے: the words themselves are the value, never 1000. With its unit when one follows.
     *
     * @return array{0: Fact, 1: int}
     */
    private function unread(int $from, int $j): array
    {
        $text = $this->slice($from, $this->toks[$j - 1]->end);
        $unit = $this->at('currency', $j) ?? $this->at('currency', $j, $this->lang === 'ar');

        return [new Fact($unit === null ? 'number' : 'amount', $text, $unit[0] ?? null, start: $from), $j + ($unit[1] ?? 0)];
    }

    /**
     * thirteenth, twenty first, السابع, الرابع عشر, الخامس والعشرين: the number and the next token.
     *
     * @return array{0: int|float, 1: int}|null
     */
    private function ordinal(int $i): ?array
    {
        $t = $this->toks[$i] ?? null;
        if ($t === null) {
            return null;
        }
        $l = $t->latin && in_array($this->lang, ['ar', 'ur', 'en'], true) ? $this->b->en : $this->b->words;
        $near = isset($this->toks[$i + 1]) && in_array(Text::strip($this->toks[$i + 1]->gap), ['', '-'], true);
        $next = $this->word($i + 1);
        if ($l->lang === 'en') {
            if (isset($l->ordinal[$t->word])) {
                return [$l->ordinal[$t->word], $i + 1];
            }
            $tens = $l->value[$t->word] ?? null;
            $ones = $l->ordinal[$next] ?? null;

            return $near && $ones !== null && $ones < 10 && ($tens == 20 || $tens == 30) ? [$tens + $ones, $i + 2] : null;
        }
        $tens = $l->value[$t->word] ?? null;
        $ones = $l->loanOrdinal[$next] ?? null;
        if ($near && $ones !== null && $ones < 10 && ($tens == 20 || $tens == 30) && in_array($t->word, $l->loan, true)) {
            return [$tens + $ones, $i + 2]; // ٹوینٹی فرسٹ
        }
        $v = null;
        foreach ([$t->word, ...($l->lang === 'ar' ? array_column(Text::arabicPrefixes($t->word), 1) : [])] as $w) {
            $v ??= $l->ordinal[$w] ?? $l->loanOrdinal[$w] ?? self::endedNumber($l, $w);
        }
        if ($v === null) {
            return null;
        }
        if ($l->lang === 'ar' && $near) {
            if ($next === 'عشر' || $next === 'عشره') {
                return [$v + 10, $i + 2];
            }
            foreach (Text::arabicPrefixes($next) as [$front, $w]) {
                $tens = str_starts_with($front, 'و') ? $l->value[$w] ?? null : null;
                if ($tens !== null) {
                    return ($tens == 20 || $tens == 30) && $v < 10 ? [$v + $tens, $i + 2] : [$v, $i + 1];
                }
            }
        }

        return [$v, $i + 1];
    }

    /** پندرہویں: a number word up to 31 with the ending of an ordinal. */
    private static function endedNumber(Words $l, string $w): int|float|null
    {
        foreach ($l->ordinalEnd as $end) {
            $v = str_ends_with($w, $end) ? $l->value[substr($w, 0, -strlen($end))] ?? null : null;
            if ($v !== null) {
                return Text::isWhole($v) && $v <= 31 ? $v : null;
            }
        }

        return null;
    }

    /**
     * An ordinal is a day of a month when the month follows, or in English from "fourth" on, as "13th" is. Anything else
     * ("the first time", السابع) is a weak number.
     *
     * @return array{0: Fact, 1: int}
     */
    private function ordinalFact(int $i, int|float $day, int $after): array
    {
        $month = $day <= 31 ? $this->monthBehind($after) : null;
        if ($month !== null) {
            return $this->withYear($day, ...$month);
        }
        if ($day <= 31 && $this->b->has('date_word', $this->word($after))) {
            return [new Fact('date', Text::str($day)), $after + 1]; // پانچویں تاریخ
        }
        if ($day <= 31 && $this->at('of_month', $after) !== null) {
            return [new Fact('date', Text::str($day)), $after]; // the first of the month
        }
        $loan = array_any(range($i, $after - 1), fn (int $n): bool => isset($this->b->words->loanOrdinal[$this->word($n)]));
        $english = ($this->toks[$i]->latin && in_array($this->lang, ['ar', 'ur', 'en'], true)) || ($day > 3 && $loan);
        // "a fifth" is a part, "the fifth floor" a floor; "on the third" with nothing behind it is a day, "the third" may be anything
        $part = in_array($this->word($i - 1), ['a', 'an', 'one', 'two', 'three', 'four'], true);
        $onThe = $this->word($i - 1) === 'the' && $this->b->has('ordinal_day_after', $this->word($i - 2)) && $this->endsPart($after);
        $weak = $after === $i + 1 && isset($this->b->en->ordinalWeak[$this->word($i)]) && ! $onThe;

        return [$english && ! $part && ! $weak && ! $this->ordinalCounts($after) ? new Fact('date', Text::str($day)) : new Fact('number', $day, weak: true), $after];
    }

    /** "the fifth floor", "the 3rd time": what stands at [$j] is counted by the ordinal before it. */
    private function ordinalCounts(int $j): bool
    {
        return $this->joined($j) && $this->b->has('ordinal_not_before', $this->word($j));
    }

    /**
     * 12.500 دينار is twelve and a half: Kuwait, Bahrain and Oman write three digits after the point. "12.500 riyals" is 12,500.
     * The number is the word at [$i], and its coin stands at [$j] or in front of it.
     */
    private function threeAfterPoint(int $i, int $j): int|float|null
    {
        $small = $j === $i + 1 ? self::smallPoint($this->word($i)) : null;
        if ($small === null) {
            return null;
        }
        $unit = ($this->at('currency', $j) ?? $this->at('currency', $j, $this->lang === 'ar') ?? $this->unitBefore($i))[0] ?? null;

        return $unit !== null && isset(Lists::all()->threeDecimals[(string) $unit]) ? $small : null;
    }

    /** The 12.5 of "12.500": what it is when three digits stand after the point. */
    private static function smallPoint(string $word): int|float|null
    {
        $w = str_replace('٫', '.', $word);

        return preg_match('/^\d{1,3}\.\d{3}$/', $w) === 1 ? Text::tidy($w) : null;
    }

    /**
     * SAR 9,000 or $500 or Rs. 5000 or ريال 500: the currency and its first token.
     *
     * @return array{0: string, 1: int}|null
     */
    private function unitBefore(int $i): ?array
    {
        for ($n = 1; $n <= 3 && $i >= $n + $this->used; $n++) {
            $hit = $this->at('currency', $i - $n);
            if ($hit !== null && $hit[1] === $n && ($this->toks[$i - $n]->latin || $n > 1 || in_array($this->toks[$i - $n]->text, ['$', '€', '£', '₹'], true) || $this->isCoinInFront($i))
                && ! preg_match('/[,،]/u', $this->toks[$i]->gap)) {
                return [$hit[0], $i - $n];
            }
        }

        return null;
    }

    /**
     * "a week", "an hour and a half", ساعة ونص, "one" left out.
     *
     * @return Got
     */
    private function oneUnit(int $i): ?array
    {
        $a = self::small($this->word($i));
        // ثمن دولارات ونص is eight and a half, and ثمن is no number for us: the one and a half stays, and is never clear
        $more = $this->b->has('never_one', $this->word($a ? $i + 1 : $i));
        $first = $this->word($a ? $i + 1 : $i);
        $isIn = $this->lang === 'ar' && str_starts_with($first, 'ب') && ! str_starts_with($first, 'بال'); // السعر بدرهم ونص
        $in = $isIn ? $this->at('currency', $a ? $i + 1 : $i, true) : null; // not بدرهم وربع مليون
        $coin = $this->at('currency', $a ? $i + 1 : $i) ?? ($in !== null && ! $this->ownsThePart(($a ? $i + 1 : $i) + $in[1] + 1) ? $in : null);
        $hit = $coin ?? $this->at('duration', $a ? $i + 1 : $i);
        if ($hit === null) {
            return null;
        }
        $next = ($a ? $i + 1 : $i) + $hit[1];
        $half = $this->partAnd($next);
        // "a dollar and a half", "an hour and three quarters". Not "a dollar and a quarter of the rest", "a month and a quarter deposit"
        $has = fn (int $n): bool => $this->lineEnds($n) || ($coin !== null && ! $this->ownsThePart($n));
        $isClosed = array_any([$next, $next + 1, $next + 2], fn (int $n): bool => $this->lineEnds($n));
        $said = $half !== null || ! $a ? null : match (implode(' ', [$this->word($next), $this->word($next + 1), $this->word($next + 2)])) {
            'and a half' => 0.5,
            // not "after a month, and a quarter after two months"
            'and a quarter' => $has($next + 3) && ! $isClosed ? 0.25 : null,
            'and three quarters' => $has($next + 3) && ! $isClosed ? 0.75 : null,
            default => null,
        };
        if ($coin !== null && (($half === null && $said === null) || ($this->isUnknownBefore($i) && $this->looksLikeNumber($this->word($i - 1))))) {
            return null; // a number word that nobody could read is no "one"
        }
        if ($half !== null || $said !== null) { // ساعة ونص, السعر ريال ونص, "a dollar and a half"
            return [new Fact($coin === null ? 'duration' : 'amount', Text::tidy(1 + ($half ?? $said)), $hit[0], odd: $more), $next + ($half === null ? 3 : 1)];
        }
        // لمدة شهر: compared, not listed
        $after = ! $a && $hit[1] === 1 && $this->b->has('one_unit_after', $this->word($i - 1)) && $this->at('weekday', $next) === null;

        // أول شهر وعشرة أيام: the first month
        $smaller = $this->hasSmallerUnit($hit[0], $next) && ! ($i > 0 && $this->joined($i) && $this->b->has('breath_not_one', $this->word($i - 1)));

        return $a || $after || $smaller ? [new Fact('duration', 1, $hit[0], soft: true, weak: $after && ! $smaller), $next] : null;
    }

    /** سنة وستة أشهر, ساعة وعشر دقائق, أسبوع ويومين: a smaller length with its "and" stands at word [$n], so the bare one before it is one. */
    private function hasSmallerUnit(string $unit, int $n): bool
    {
        if ($this->lang !== 'ar' || ! isset($this->toks[$n])) {
            return false;
        }
        if ($this->b->has('breath_the_one', $this->word($n)) && ($this->oneNumber($n + 1) ?? 20) < 20) {
            $n++; // سنة واحدة وستة أشهر
        }
        if (! $this->joined($n) || ! str_starts_with($this->word($n), 'و')) {
            return false;
        }
        if ($this->word($n) === 'و' && $this->joined($n + 1)) {
            $n++;
        }
        $two = $this->at('duration_dual', $n, true);
        $counted = $two === null ? $this->number($n) : null;
        $other = $two[0][0] ?? ($counted === null ? null : $this->at('duration', $counted['next'])[0] ?? null);

        return $other !== null && self::isShorter($other, $unit);
    }

    /** A month is shorter than a year. */
    private static function isShorter(string $unit, string $than): bool
    {
        $units = ['second', 'minute', 'hour', 'day', 'week', 'month', 'year'];

        return in_array($unit, array_slice($units, 0, (int) array_search($than, $units, true)), true);
    }

    /**
     * "15,000" → [15000, []]; "1,50,000" → [150000, []]; "15.000" → [15000, [15]]; "2.5" → [2.5, []].
     *
     * @return array{0: int|float, 1: list<array{0: string, 1: int|float}>}|null
     */
    public static function readDigits(string $word): ?array
    {
        $w = strtr($word, ['٬' => ',', '،' => ',', '٫' => '.']);
        if (preg_match('/^\d{1,3}(?:,\d{2,3})*,\d{3}(?:\.\d+)?$/', $w)) {
            return [Text::tidy(str_replace(',', '', $w)), []];
        }
        if (preg_match('/^\d{1,3}(?:\.\d{3})+$/', $w)) {
            return [Text::tidy(str_replace('.', '', $w)), substr_count($w, '.') === 1 ? [['number', Text::tidy($w)]] : []];
        }
        if (preg_match('/^(\d{1,3}(?:\.\d{3})+),(\d{1,2})$/', $w, $m)) { // 1.234,56
            return [Text::tidy(str_replace('.', '', $m[1]).'.'.$m[2]), []];
        }
        if (preg_match('/^\d+,\d{1,2}$/', $w)) {
            return [Text::tidy(str_replace(',', '.', $w)), []];
        }

        return preg_match('/^\d+(?:\.\d+)?$/', $w) ? [Text::tidy($w), []] : null;
    }

    /**
     * "10 to 15 thousand", دس پندرہ ہزار, "four to five hundred", "between 5 and 10,000": the first number takes the thousand
     * and the unit of the second. "12 thousand and 15 thousand dollars": only the unit. "SAR 4,000 to 5,000", "$4 to 5
     * million": the money stands in front, and the second number takes it. نو سے پانچ بجے: both are hours.
     *
     * @param  list<Fact>  $facts
     */
    private function shareRange(array $facts): void
    {
        $digits = static fn (Fact $f): bool => preg_match('/\p{Nd}/u', $f->text) === 1;
        foreach (array_slice($facts, 1) as $n => $b) {
            $a = $facts[$n];
            [$av, $bv] = [Text::number($a->value), Text::number($b->value)];
            $inFront = $a->kind === 'amount' && $b->kind === 'number' && $this->isMoneyInFront($a) && ! $this->thingAfter($this->tokenAt($b->end - 1) ?? $this->n);
            if (($a->kind !== 'number' && ! $inFront) || ! in_array($b->kind, [...self::COUNTED, 'time'], true) || $av === null || $bv === null) {
                continue;
            }
            // "10.500 to 12.500 KWD": both ends have three digits after the point
            $three = fn (Fact $own, Fact $other): int|float|null => $own->kind === 'number' && $other->kind === 'amount' && isset(Lists::all()->threeDecimals[$other->unit ?? ''])
                ? self::smallPoint(Text::fold($own->text, $this->lang)) : null;
            [$smallA, $smallB] = [$three($a, $b), $inFront ? $three($b, $a) : null];
            [$av, $bv] = [$smallA ?? $av, $smallB ?? $bv];
            $raw = $this->slice($a->end, $b->start);
            $link = preg_replace('/^[ \-–ـ]+|[ \-–ـ]+$/u', '', $raw) ?? $raw;
            $middle = Text::fold($link, 'ar');
            $hyphen = preg_match('/[-–]/u', $raw) === 1;
            $size = $b->size ?? 1;
            // "4 10,000 riyal cheques": two numbers in digits with only a space between are a range when they are close
            $apart = $digits($a) && $digits($b) && ! $hyphen && $bv > 3 * $av * $size;
            $and = in_array($middle, ['and', 'و', 'اور', 'aur'], true);
            $joined = ($middle === '' && ! $apart) || $middle === 'ل' || $this->b->has('range', Text::fold($link, $this->lang)) || ($and && $this->isBetween($a->start));
            $bare = $middle === '' && ! $hyphen;
            // "the big one two hundred", ایک پچاس روپے: not "one or fifty rupees"
            if ($bare && $av == 1 && ($bv > 2 * $size || $this->namesAThing($this->tokenAt($a->start) ?? 0))) {
                continue;
            }
            if ($b->kind === 'time') {
                // a doubtful time makes no hour of the number beside it
                if (! $b->odd && $joined && self::isHour($av) && (! $bare || Text::mod($av, 12) + 1 == floor($bv / 60))) {
                    [$a->kind, $a->value, $a->also] = ['time', $av * 60, []]; // the half of the day is the other one's: 9 to 5 pm
                }

                continue;
            }
            $scaled = $joined && $size > 1 && $av < $bv / $size && $av < 1000;
            $whole = $scaled ? Text::tidy($av * $size) : $av;
            // من خمسة إلى ستة آلاف إلا مية: beside a number that asks, the five asks for its thousand too
            if ($scaled && ($this->look(($this->tokenAt($b->end - 1) ?? $this->n) + 1)[0] ?? '') === 'less') {
                $a->odd = true;
            }
            if (($inFront && (! $joined || $bare || $whole >= $bv)) || (! $joined && ! ($and && $size > 1 && $a->size == $b->size))) {
                continue; // SAR 4,000, 5 times
            }
            foreach ([[$a, $smallA], [$b, $smallB]] as [$end, $point]) {
                if ($point !== null) {
                    [$end->value, $end->also] = [$point, []];
                }
            }
            if ($scaled) {
                if (str_contains($b->text, '000') || ($digits($b) && str_contains(Text::fold($b->text, 'ar'), '000'))) {
                    $a->also[] = ['number', $av]; // or five riyals to 10,000
                }
                $av = $a->value = $whole;
            }
            if ($inFront) {
                [$b->kind, $b->unit] = [$a->kind, $a->unit];
            } elseif ($b->kind === 'percent' || (($av < $bv || ! $joined || isset(Lists::all()->or[$middle])) && $b->unit !== null && $b->unit !== '')) {
                $a->kind = $b->kind;
                $a->unit = $b->unit;
                $a->soft = $a->soft || ($a->kind === 'duration' && $av == 1 && $bv == 2); // ایک دو دن is "a couple of days" too
            }
        }
    }

    /** SAR 4,000, $4: the money stands before its number. */
    private function isMoneyInFront(Fact $f): bool
    {
        $at = $this->tokenAt($f->start);

        return $at !== null && $this->at('currency', $at) !== null;
    }

    /** "between" or بين is one of the last two words before that place. */
    private function isBetween(int $start): bool
    {
        $from = max(0, $start - 24);
        $words = array_slice(Text::tokens($this->slice($from, $start), 'ar'), -2);

        return array_any($words, static fn (Token $t): bool => isset(Lists::all()->between[$t->word]));
    }

    // ---- for comparing two lines

    /** The line with everything a comparison needs. */
    public function line(): Line
    {
        [$facts, $weak] = $this->factsAndWeak();
        $every = [...$facts, ...$weak];
        usort($every, static fn (Fact $a, Fact $b): int => $a->start <=> $b->start);
        $numbers = [];
        $loose = [];
        $maybeNot = null;
        $include = false;
        $but = false;
        foreach ($this->toks as $i => $t) {
            $k = $this->look($i)[0] ?? null;
            if (preg_match('/[0-9]/', $t->word)) {
                $numbers[$i] = 'digits';
            } elseif (($k !== null && ! in_array($k, ['digits', 'point', 'and', 'small', 'less'], true)) || $this->ordinal($i) !== null) {
                $numbers[$i] = 'number';
            }
            $loose[$i] = $this->number($i)['value'] ?? null;
            $include = $include || $this->b->has('include', $t->word);
            $but = $but || $this->b->has('except_but', $t->word);
            $hit = $maybeNot === null ? $this->at('maybe_not', $i) : null;
            if ($hit !== null) {
                $end = $this->toks[$i + $hit[1] - 1]->end;
                $maybeNot = new Fact('not', 'not', text: $this->slice($t->start, $end), start: $t->start, end: $end);
            }
        }

        return new Line($this->text, $this->toks, $every, $numbers, $loose, $maybeNot, $include, $but, $this->wordsBeforeADay($every));
    }
}
