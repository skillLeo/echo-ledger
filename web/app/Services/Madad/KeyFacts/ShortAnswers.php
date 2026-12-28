<?php

namespace App\Services\Madad\KeyFacts;

/**
 * Short answers that hold a yes word and a no word: "yeah, no", طبعًا لا and جی بالکل نہیں are a no, "no problem", ما في مشكلة and
 * کوئی مسئلہ نہیں are a yes, and "ok نہیں" nobody can know. `short_answers.json` has the sure ones; every other answer with both is ASK
 * and never a yes. The app and the relay read the same table with the same rules (services/madad-core/src/short_answers.rs).
 */
final class ShortAnswers
{
    public const YES = 'yes';

    public const NO = 'no';

    /** It holds a yes and a no, and nobody can know which of them is meant. */
    public const ASK = 'ask';

    /** "Why not": a yes to a question (asksForYes), and behind anything else a question of its own. */
    public const WHY_NOT = 'why not';

    /** "Absolutely not an issue", جی بالکل نہیں آئیں گے: the sentence of the no goes on. Its yes word is no yes, and it is no sure no either. */
    public const GOES_ON = 'goes on';

    /** The longest form of the lists, in words. */
    private const LONGEST = 6;

    private const LANGS = ['ar', 'ur', 'ur-Latn', 'en'];

    private const STOP = 2;

    private const COMMA = 1;

    /** @var array<string, self> */
    private static array $all = [];

    /** @var array<string, true> */
    private readonly array $beside;

    /** @var array<string, array<string, true>> yes, no, goes_on, why_not, yes_words, no_words, neither */
    private readonly array $forms;

    /** @var array<string, true> "I", "we": they begin a sentence of their own behind a no */
    private readonly array $speakers;

    /** @var array<string, true> a "no" that may stand inside a yes */
    private readonly array $inside;

    /** @var array<string, true> how a question begins that a yes answers */
    private readonly array $asks;

    /** @var array<string, true> "what", "when" and a کیا further on ask for something else */
    private readonly array $asksWhat;

    private function __construct(string $lang)
    {
        $own = Book::table('short_answers');
        $shared = Book::data();
        $meaning = $shared['meaning'];
        $notIn = array_map('strval', $shared['not_in'][$lang] ?? []);
        $words = static fn (string $phrase): array => array_map(static fn (Token $token): string => $token->word, Text::tokens($phrase, $lang));
        $known = static fn (array $list): array => array_values(array_diff(array_map('strval', $list), $notIn));
        // Nothing is left out here: لا is "bring" in Urdu, but an Arabic line that is called Urdu says no with it.
        $all = static fn (array $lists): array => array_merge(...array_map(static fn (string $one): array => array_map('strval', $lists[$one]), self::LANGS));
        $beside = [];
        foreach ($all($own['beside']) as $phrase) {
            $beside[implode(' ', $words($phrase))] = true;
        }
        unset($beside['']);
        $this->beside = $beside;
        $forms = function (array $phrases) use ($words): array {
            $out = [];
            foreach ($phrases as $phrase) {
                $of = $words($phrase);
                $out[implode(' ', array_map(static fn (int $at): string => $of[$at], $this->kept($of)))] = true;
            }
            unset($out['']);

            return $out;
        };
        $singles = static fn (array $phrases): array => array_fill_keys(array_filter(array_map(static fn (string $phrase): string => $words($phrase)[0] ?? '', $phrases), static fn (string $word): bool => $word !== ''), true);
        $goesOn = $forms($all($own['forms']['no_goes_on']));
        $this->forms = [
            'yes' => $forms($all($own['forms']['yes'])),
            'no' => $forms($all($own['forms']['no'])) + $goesOn,
            'goes_on' => $goesOn,
            'why_not' => $forms($all($own['forms']['why_not'])),
            // These count in a longer line too. The others are a yes only when the line is nothing else.
            'sure_yes' => $forms($known($meaning['answer']['yes'])),
            'yes_words' => $forms([...$known($meaning['answer']['yes']), ...$known($meaning['answer_short']['words']), ...$all($own['words']['yes'])]),
            'no_words' => $forms([...$known($meaning['answer']['no']), ...$all($own['words']['no'])]),
            'neither' => $forms([...$known($meaning['answer']['not a no']), ...$known($meaning['answer_never_mind']['words'])]),
        ];
        $this->speakers = $singles($all($own['goes_on']));
        $this->inside = $singles(array_map('strval', $own['inside']['words']));
        $this->asks = $singles(array_map('strval', $meaning['answer_asks']['words']));
        // Not the words of all languages: the Arabic "who" is written like an Urdu "in".
        $what = $meaning['answer_short']['question'];
        $this->asksWhat = $singles(array_map('strval', [...$what[$lang], ...$what['en']]));
    }

    public static function forget(): void
    {
        self::$all = [];
    }

    private static function for(string $lang): self
    {
        $lang = Book::language($lang);
        $lang = in_array($lang, self::LANGS, true) ? $lang : 'en';

        return self::$all[$lang] ??= new self($lang);
    }

    /**
     * What the line answers, when it holds a yes and a no at the place of an answer, and its first and last word. Null: it holds only one of
     * them there, or none.
     *
     * @param  list<Token>  $toks
     * @param  string  $tail  what stands behind the last word
     * @return array{0: string, 1: int, 2: int}|null
     */
    public static function read(array $toks, string $tail, string $lang): ?array
    {
        return self::for($lang)->says($toks, $tail);
    }

    /** Whether this line asks something that a yes answers: "why not" behind it is one. With a "not" in it nobody knows. */
    public static function asksForYes(string $text, ?string $lang = null): bool
    {
        $lang ??= KeyFacts::guessLang($text);
        $own = self::for($lang);
        $all = array_map(static fn (Token $token): string => $token->word, Text::tokens($text, Book::language($lang)));
        $words = array_map(static fn (int $at): string => $all[$at], $own->kept($all));
        if ($words === []) {
            return false;
        }
        $begins = isset($own->asks[$words[0]]);
        $asksWhat = (! $begins && isset($own->asksWhat[$words[0]])) || array_any(array_slice($words, 1), static fn (string $word): bool => isset($own->asksWhat[$word]));

        return ($begins || self::isAsked($text)) && ! $asksWhat && ! array_any(KeyFacts::read($text, $lang), static fn (Fact $fact): bool => $fact->kind === 'not');
    }

    /**
     * @param  list<Token>  $toks
     * @return array{0: string, 1: int, 2: int}|null
     */
    private function says(array $toks, string $tail): ?array
    {
        $kept = $this->kept(array_map(static fn (Token $token): string => $token->word, $toks));
        $count = count($kept);
        if ($count === 0) {
            return null;
        }
        $words = array_map(static fn (int $at): string => $toks[$at]->word, $kept);
        // What stands before each word, also around the words that are left out, and behind the last one.
        $gaps = [];
        $pauses = [];
        $apart = [];
        for ($n = 0; $n <= $count; $n++) {
            $from = $n === 0 ? 0 : $kept[$n - 1] + 1;
            $to = isset($kept[$n]) ? $kept[$n] + 1 : count($toks);
            $gaps[$n] = implode(' ', array_map(static fn (Token $token): string => $token->gap, array_slice($toks, $from, $to - $from))).($n === $count ? $tail : '');
            $pauses[$n] = $n === 0 || $n === $count ? self::STOP : self::pause($gaps[$n]);
            $apart[$n] = $n > 0 && $n < $count && ($pauses[$n] !== 0 || $kept[$n] !== $kept[$n - 1] + 1);
            // "Yeah, no we can't": the no is an answer, and a sentence begins behind it.
            if ($pauses[$n] === 0 && isset($this->speakers[$words[$n]], $this->forms['no_words'][$words[$n - 1]])) {
                $pauses[$n] = self::COMMA;
            }
        }
        // Nothing but an answer: an engine writes a full stop where it likes, "Yeah. No."
        if (! array_any(array_slice($gaps, 1), self::isAsked(...)) && $this->isCovered($words, ...self::every())) {
            $said = $this->answer($words, $apart);
            $isTorn = $said !== null && $this->isTorn($said[0], $words, $apart, 0, $count);

            return $said === null || ($said[1] && ! $isTorn) ? null : [$isTorn ? self::ASK : $said[0], $kept[0], $kept[$count - 1]];
        }
        $found = [];
        for ($from = 0; $from < $count; $from = $end) {
            $end = $from + 1;
            while ($pauses[$end] !== self::STOP) {
                $end++;
            }
            $said = self::isAsked($gaps[$end]) ? null : $this->atBegin($words, $apart, $pauses, $from, $end);
            if ($said !== null) {
                $found[] = $this->isTorn($said[0], $words, $apart, $said[2], $said[3]) ? [self::ASK, false, $said[2], $said[3]] : $said;
            }
            // "Okay, bring it, no no": a no further on is one when it stands there alone.
            $begins = array_values(array_filter(range($from + 1, $end), static fn (int $n): bool => $n === $end || $pauses[$n] !== 0));
            $behind = $found === [] ? $from : $found[count($found) - 1][3];
            foreach (self::isAsked($gaps[$end]) ? [] : array_slice($begins, 0, -1) as $n => $at) {
                $part = array_slice($words, $at, $begins[$n + 1] - $at);
                $isNo = $this->isCovered($part, 'no', 'no_words');
                if ($at >= $behind && ($isNo || array_any(range(1, min(self::LONGEST, count($part))), fn (int $many): bool => isset($this->forms['goes_on'][implode(' ', array_slice($part, 0, $many))])))) {
                    $found[] = [$isNo ? self::NO : self::GOES_ON, true, $at, $begins[$n + 1]];
                }
            }
        }
        // Each part of the line says what it says; a yes here and a no there are both.
        $values = array_column($found, 0);
        $isBoth = array_intersect([self::NO, self::GOES_ON], $values) !== [] && array_intersect([self::YES, self::WHY_NOT], $values) !== [];
        $one = array_find($found, static fn (array $said): bool => $said[0] === self::ASK && ! $said[1]) ?? array_find($found, static fn (array $said): bool => ! $said[1] && $said[0] !== self::GOES_ON)
            ?? array_find($found, static fn (array $said): bool => ! $said[1])
            ?? ($isBoth ? array_find($found, static fn (array $said): bool => $said[0] === self::NO) ?? array_find($found, static fn (array $said): bool => $said[0] === self::GOES_ON) : null);
        if ($one === null) {
            return null;
        }
        $value = match (true) {
            // "Okay, thank you. No, that is all": two answers to two things, and the no counts. A yes behind it may take it back.
            $one[0] === self::NO && $one[1] && ! array_any($found, static fn (array $said): bool => in_array($said[0], [self::YES, self::WHY_NOT], true) && $said[2] >= $one[3]) => self::NO,
            $isBoth => self::ASK,
            // "Sure. I mean, why not."
            $one[0] === self::WHY_NOT && in_array(self::YES, $values, true) => self::YES,
            default => $one[0],
        };

        return [$value, $kept[$one[2]], $kept[$one[3] - 1]];
    }

    /**
     * Whether this yes is one only because words were left out or a pause was not looked at: "No, sir, problem" is no "no problem", and
     * کیوں بھائی، نہیں no "why not". "No, no problem" holds one whose words stand together.
     *
     * @param  list<string>  $words
     * @param  array<int, bool>  $apart  whether something stands before this word: a pause, or a word that was left out
     */
    private function isTorn(string $value, array $words, array $apart, int $start, int $end): bool
    {
        if ($value !== self::YES && $value !== self::WHY_NOT) {
            return false;
        }
        [$torn, $together] = [[], []];
        for ($from = $start; $from < $end; $from++) {
            for ($to = $from + 2; $to <= min($end, $from + self::LONGEST); $to++) {
                $part = array_slice($words, $from, $to - $from);
                $isOne = array_any($part, fn (string $word): bool => isset($this->inside[$word]))
                    && array_any(['yes', 'yes_words', 'why_not'], fn (string $name): bool => isset($this->forms[$name][implode(' ', $part)]));
                if ($isOne && array_any(array_slice($apart, $from + 1, $to - $from - 1), static fn (bool $is): bool => $is)) {
                    $torn[] = [$from, $to];
                } elseif ($isOne) {
                    $together[] = [$from, $to];
                }
            }
        }

        return array_any($torn, static fn (array $one): bool => ! array_any($together, static fn (array $other): bool => $other[0] >= $one[0] && $other[1] <= $one[1]));
    }

    /**
     * Whether a pause stands inside these words, which are a yes only together: "No. Problem is the price."
     *
     * @param  list<Token>  $toks
     */
    public static function isApart(array $toks, string $lang): bool
    {
        $inside = self::for($lang)->inside;

        return array_any($toks, static fn (Token $token): bool => isset($inside[$token->word]))
            && array_any(array_slice($toks, 1), static fn (Token $token): bool => self::pause($token->gap) !== 0);
    }

    /**
     * The answer that this part of a line begins with: up to a pause, "yeah, no, we can't", or a no whose sentence goes on.
     *
     * @param  list<string>  $words
     * @param  array<int, bool>  $apart
     * @param  array<int, int>  $pauses
     * @return array{0: string, 1: bool, 2: int, 3: int}|null what, whether it holds only one of the two, from, to
     */
    private function atBegin(array $words, array $apart, array $pauses, int $from, int $to): ?array
    {
        $places = array_map(static fn (int $at): int => $from + $at, $this->reached(array_slice($words, $from, $to - $from), ...self::every()));
        $end = $places[count($places) - 1];
        if ($end > $from && $end < $to && $pauses[$end] === 0) {
            if (isset($this->forms['goes_on'][implode(' ', array_slice($words, $from, $end - $from))])) {
                // "جی بالکل، نہیں آئیں گے": the comma may be the engine's.
                $isOne = array_all(range($from, $end - 1), static fn (int $n): bool => $n === $from || $pauses[$n] === 0);

                return [$isOne ? self::GOES_ON : self::ASK, false, $from, $end];
            }
            // "Yeah, absolutely not going to work": the yes in front of it is none.
            foreach (array_slice($places, 1, -1) as $at) {
                if (isset($this->forms['goes_on'][implode(' ', array_slice($words, $at, $end - $at))]) && $this->holds(array_slice($words, $from, $at - $from), array_slice($apart, $from, $at - $from), true)[0]) {
                    return [self::ASK, false, $from, $end];
                }
            }
            $before = array_filter($places, static fn (int $n): bool => $n > $from && $pauses[$n] !== 0);
            $end = $before === [] ? $from : max($before);
        }
        $part = array_slice($words, $from, $end - $from);
        $said = $part === [] ? null : $this->answer($part, array_slice($apart, $from, $end - $from));
        if ($said === null) {
            return null;
        }

        // "We have no problem. The price is not fixed": alone it is a yes, before another sentence nobody knows.
        return [$said[0], $said[1] || ($said[0] === self::YES && ! $this->isCovered($part, 'yes', 'sure_yes')), $from, $end];
    }

    /**
     * Whether these words hold a yes and whether they hold a no. [$withForms]: "absolutely not" is a no there, and its "absolutely" no yes.
     *
     * @param  list<string>  $words
     * @param  list<bool>  $apart
     * @return array{0: bool, 1: bool}
     */
    private function holds(array $words, array $apart, bool $withForms): array
    {
        $count = count($words);
        $isIn = fn (int $at, int $to, string ...$forms): bool => array_any($forms, fn (string $form): bool => isset($this->forms[$form][implode(' ', array_slice($words, $at, $to - $at))]));
        $hasNo = fn (int $at, int $to): bool => array_any(array_slice($words, $at, $to - $at), fn (string $word): bool => isset($this->inside[$word]));
        // "Yes. No. Objection." holds a no, and no "no objection".
        $isOne = static fn (int $at, int $to): bool => ! in_array(true, array_slice($apart, $at + 1, $to - $at - 1), true) || ! $hasNo($at, $to);
        $isYes = static fn (int $at, int $to): bool => $isOne($at, $to) && ($isIn($at, $to, 'yes_words', 'why_not') || ($withForms && $isIn($at, $to, 'yes')));
        // "Yeah no problem" is no "yeah no".
        $isCut = static function (int $at, int $end) use ($count, $hasNo, $isYes): bool {
            for ($from = $at + 1; $from < $end; $from++) {
                for ($to = $end + 1; $to <= min($count, $from + self::LONGEST); $to++) {
                    if ($hasNo($from, $to) && $isYes($from, $to)) {
                        return true;
                    }
                }
            }

            return false;
        };
        $yes = $no = false;
        for ($at = 0; $at < $count; $at = $next) {
            $next = $at + 1;
            for ($to = min($count, $at + self::LONGEST); $to > $at; $to--) {
                $hereYes = $isYes($at, $to);
                $hereNo = $isIn($at, $to, 'no_words') || ($withForms && $isIn($at, $to, 'no') && ! $isCut($at, $to));
                if ($hereYes || $hereNo || ($isOne($at, $to) && $isIn($at, $to, 'neither'))) {
                    $yes = $yes || $hereYes;
                    $no = $no || ($hereNo && ! $hereYes);
                    $next = $to;
                    break;
                }
            }
        }

        return [$yes, $no];
    }

    /**
     * What these words answer, and whether they hold only one of the two: then the reader of the whole line knows it already.
     *
     * @param  list<string>  $words
     * @param  list<bool>  $apart
     * @return array{0: string, 1: bool}|null
     */
    private function answer(array $words, array $apart): ?array
    {
        [$hasYes, $hasNo] = $this->holds($words, $apart, false);
        $yes = $this->isCovered($words, 'yes', 'yes_words');
        $no = $this->isCovered($words, 'no', 'no_words');

        return match (true) {
            $yes && $no => [self::ASK, false],
            $no => [self::NO, ! $hasYes && ! $this->isCovered($words, 'no')],
            $yes => [self::YES, ! array_any($words, fn (string $word): bool => isset($this->inside[$word]))],
            $this->isCovered($words, 'why_not') => [self::WHY_NOT, false],
            $this->isCovered($words, 'yes', 'yes_words', 'why_not') => [self::YES, false],
            ($hasYes && $hasNo) || ($inForms = $this->holds($words, $apart, true)) === [true, true] => [self::ASK, false],
            // "Yes, no objection."
            $inForms[0] => [self::YES, true],
            default => null,
        };
    }

    /** @return list<string> */
    private static function every(): array
    {
        return ['yes', 'no', 'why_not', 'yes_words', 'no_words', 'neither'];
    }

    /** @param list<string> $words */
    private function isCovered(array $words, string ...$forms): bool
    {
        return in_array(count($words), $this->reached($words, ...$forms), true);
    }

    /**
     * The places among these words that rows of forms lead to, in their order, the first one too.
     *
     * @param  list<string>  $words
     * @return non-empty-list<int>
     */
    private function reached(array $words, string ...$forms): array
    {
        $reached = [0 => true];
        for ($at = 0; $at < count($words); $at++) {
            if (! isset($reached[$at])) {
                continue;
            }
            for ($many = 1; $many <= min(self::LONGEST, count($words) - $at); $many++) {
                $phrase = implode(' ', array_slice($words, $at, $many));
                if (array_any($forms, fn (string $name): bool => isset($this->forms[$name][$phrase]))) {
                    $reached[$at + $many] = true;
                }
            }
        }
        ksort($reached);

        return array_keys($reached);
    }

    /**
     * Which of these words are left without "sir", "well", يا أخي and صاحب.
     *
     * @param  list<string>  $words
     * @return list<int>
     */
    private function kept(array $words): array
    {
        $out = [];
        for ($at = 0; $at < count($words);) {
            $many = min(self::LONGEST, count($words) - $at);
            while ($many > 0 && ! isset($this->beside[implode(' ', array_slice($words, $at, $many))])) {
                $many--;
            }
            if ($many === 0) {
                $out[] = $at;
            }
            $at += max($many, 1);
        }

        return $out;
    }

    /** How the words on both sides of these signs belong together. */
    private static function pause(string $gap): int
    {
        return match (true) {
            preg_match('/[.!?؟۔;؛:…\n]/u', $gap) === 1 => self::STOP,
            preg_match('/[,،—–]| - /u', $gap) === 1 => self::COMMA,
            default => 0,
        };
    }

    private static function isAsked(string $gap): bool
    {
        return preg_match('/[?؟]/u', $gap) === 1;
    }
}
