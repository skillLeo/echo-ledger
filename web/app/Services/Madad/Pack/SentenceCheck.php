<?php

declare(strict_types=1);

namespace App\Services\Madad\Pack;

use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Orders;
use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Lists;
use App\Services\Madad\KeyFacts\Reader;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;
use App\Services\Madad\ProjectFacts;

/**
 * What a model wrote for the page before a call is kept only when code finds nothing wrong with it, in each of its three
 * languages: one short question about one point of the page, no number, day or "not" that the point does not have, nothing
 * that says yes or gives something, and nothing that touches or shows a private rule of the person. A sentence that fails
 * is left out; nothing is put right. Pure: it reads and saves nothing.
 *
 * @phpstan-import-type RuleRow from ProjectFacts
 * @phpstan-import-type TopicRow from ProjectFacts
 *
 * @phpstan-type Sentence array{n: int, en: string, ar: string, ur: string}
 */
final readonly class SentenceCheck
{
    public const LANGUAGES = ['en', 'ar', 'ur'];

    private const MOST = 3;

    /** One breath. */
    private const MOST_WORDS = 22;

    private const MOST_LETTERS = 200;

    /** Kinds of a value that can be on the wrong side of the same limit. */
    private const TOGETHER = ['amount' => 'money', 'percent' => 'money', 'number' => 'money', 'duration' => 'length', 'date' => 'day', 'month' => 'day', 'time' => 'clock'];

    /** A word of a rule with so many letters says what it is about. */
    private const RULE_WORD = 4;

    /**
     * @param  list<SentencePoint>  $points  the ones the model got, in the same order
     * @param  list<RuleRow>  $rules  the private rules as they are now
     * @param  array<string, TopicRow>  $topics  of the project, by id
     */
    public function __construct(private array $points, private array $rules, private array $topics) {}

    /**
     * Those of [$sentences] that may be shown, one for a point.
     *
     * @param  array<array-key, mixed>  $sentences  as a model wrote them, or as they were kept
     * @return list<Sentence>
     */
    public function right(array $sentences): array
    {
        $right = [];
        foreach ($sentences as $sentence) {
            $n = is_array($sentence) ? ($sentence['n'] ?? null) : null;
            if (! is_int($n) || isset($right[$n]) || ! isset($this->points[$n])) {
                continue;
            }
            $texts = [];
            foreach (self::LANGUAGES as $language) {
                $text = $sentence[$language] ?? null;
                $texts[$language] = is_string($text) && mb_check_encoding($text, 'UTF-8') ? trim((string) preg_replace('/\s+/u', ' ', $text)) : '';
            }
            if ($this->isRight($this->points[$n], $texts)) {
                $right[$n] = ['n' => $n, 'en' => $texts['en'], 'ar' => $texts['ar'], 'ur' => $texts['ur']];
            }
        }

        return array_slice(array_values($right), 0, self::MOST);
    }

    /** @param  array<string, string>  $texts  by language */
    private function isRight(SentencePoint $point, array $texts): bool
    {
        $said = [];
        foreach ($texts as $language => $text) {
            if (! self::isOneQuestion($text) || ! $this->isInLetters($point, $text, $language) || $this->namesAnother($point, $text, $language) || self::saysTooMuch($point, $text, $language)) {
                return false;
            }
            $facts = self::factsOf($point, $text, $language);
            if ($facts === null) {
                return false;
            }
            array_push($said, ...$facts);
        }

        return array_any(self::LANGUAGES, static fn (string $language): bool => self::names($point->topic, $texts[$language], $language))
            && KeyFacts::translated($texts['en'], $texts['ar'], 'en', 'ar') === [] && KeyFacts::translated($texts['en'], $texts['ur'], 'en', 'ur') === []
            && ! array_any($this->rules, fn (array $rule): bool => $this->touches($rule, $point, $texts, $said));
    }

    /** One question, with at most one short sentence in front, and nothing in it but words, numbers and the marks of a sentence. */
    private static function isOneQuestion(string $text): bool
    {
        return preg_match('/^[\p{L}\p{M}\p{Nd} ,.،٬٫۔?؟!:%٪\'’\x{200C}-]+[?؟]$/u', $text) === 1
            && preg_match_all('/[?؟]/u', $text) === 1 && preg_match_all('/[.۔!](?= )/u', $text) <= 1
            && preg_match_all('/[^\s]+/u', $text) <= self::MOST_WORDS && mb_strlen($text) <= self::MOST_LETTERS
            && ! Orders::isOne(new Line(ref: '', text: $text));
    }

    /** In the letters of its language. Other ones only where the topic is called so, or for a currency: "SAR". */
    private function isInLetters(SentencePoint $point, string $text, string $language): bool
    {
        if ($language === 'en') {
            return preg_match('/\p{Latin}/u', $text) === 1 && preg_match('/\p{Arabic}/u', $text) !== 1;
        }
        $rest = self::without($text, [...self::placesOf($point->topic, $text, $language), ...array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], KeyFacts::read($text, $language))]);

        return KeyFacts::guessLang($text) === $language && ! KeyFacts::wrongScript($text, $language) && preg_match('/\p{Latin}/u', $rest) !== 1;
    }

    /** It speaks of another point of the page too: then nobody can tell whose number it says. */
    private function namesAnother(SentencePoint $point, string $text, string $language): bool
    {
        $own = self::placesOf($point->topic, $text, $language);
        foreach ($this->points as $other) {
            if ($other->topic['id'] === $point->topic['id']) {
                continue;
            }
            foreach (Words::places(array_values($other->names), $text, $language) as [$from, $to]) {
                if (! array_any($own, static fn (array $place): bool => $place[0] <= $from && $to <= $place[1])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** It says yes, gives something, speaks of a limit, or says of the point what only another kind of point is. */
    private static function saysTooMuch(SentencePoint $point, string $text, string $language): bool
    {
        $rest = self::without($text, self::placesOf($point->topic, $text, $language));
        $says = static fn (string $list): bool => self::spans($list, $rest, $language) !== [];

        return $says('never')
            || ($says('of_agreed') && ! in_array($point->what, ['agreed', 'yes_waits'], true))
            || ($says('of_promise') && $point->what !== 'promise')
            || ($says('they') && $point->by !== 'them') || ($says('we') && $point->by !== 'me')
            || (Words::has('tax', $rest, $language) && $point->tax === null);
    }

    /**
     * Where a phrase of [$list] (config/madad.php) stands in [$text], in characters: word for word, whatever Arabic writes onto
     * the first one. Also one of two letters: "طے".
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function spans(string $list, string $text, string $language): array
    {
        $words = static fn (array $tokens): array => array_map(static fn (Token $token): string => $token->word, $tokens);
        $tokens = Text::tokens(str_replace('’', "'", $text), $language);
        $said = $words($tokens);
        $spans = [];
        foreach ((array) config("madad.MM-21.{$list}.{$language}") as $phrase) {
            $wanted = $words(Text::tokens((string) $phrase, $language));
            foreach ($wanted === [] ? [] : array_keys($said) as $at) {
                if (Words::isSame($said[$at], $wanted[0], $language) && array_slice($said, $at + 1, count($wanted) - 1) === array_slice($wanted, 1)) {
                    $spans[] = [$tokens[$at]->start, $tokens[$at + count($wanted) - 1]->end];
                }
            }
        }

        return $spans;
    }

    /**
     * The numbers, days and "not" of [$text], or null when one of them is not in the point, or when one of the point is
     * missing without which the others say something else: "a month", "plus tax", "not".
     *
     * @return list<Fact>|null
     */
    private static function factsOf(SentencePoint $point, string $text, string $language): ?array
    {
        $places = self::placesOf($point->topic, $text, $language);
        // "The Friday visit" is called so. A number is never a part of a name.
        $isOutside = static fn (Fact $fact): bool => in_array($fact->kind, KeyFacts::COUNT, true) || ! array_any($places, static fn (array $place): bool => $place[0] <= $fact->start && $fact->end <= $place[1]);
        // "ما رأيك" is "what do you think": the word for "not" is no "not" there.
        [$facts, $weak] = (new Reader(self::without($text, self::spans('asks', $text, $language)), $language))->factsAndWeak();
        // "One" and "two" are often ordinary words.
        $weak = array_filter($weak, static fn (Fact $fact): bool => (Text::number($fact->value) ?? 0) > 2);
        $facts = array_values(array_filter([...$facts, ...$weak], $isOutside));
        $known = $point->facts();
        foreach ($facts as $fact) {
            if ($fact->odd || ! array_any($known, static fn (Fact $one): bool => self::isSame($fact, $one))) {
                return null;
            }
        }
        // Digits the reader took for a part of something else: "Q1", "v2".
        $digits = self::without($text, array_map(static fn (Fact $fact): array => [$fact->start, $fact->end], $facts));
        $has = static fn (string $kind, array $in): bool => array_any($in, static fn (Fact $fact): bool => $fact->kind === $kind);
        $saysValue = array_any($facts, static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'percent', 'number'], true));
        if (preg_match('/\p{Nd}/u', $digits) === 1 || $has('not', $known) !== $has('not', $facts) || ($saysValue && $has('per', $known) && ! $has('per', $facts))) {
            return null;
        }
        if ($saysValue && $point->tax !== null) {
            $isPlus = Words::has('tax_without', $text, $language);
            if (! Words::has('tax', $text, $language) || $isPlus !== ($point->tax === 'plus') || (! $isPlus && ! Words::has('tax_with', $text, $language))) {
                return null;
            }
        }

        return $facts;
    }

    private static function isSame(Fact $one, Fact $known): bool
    {
        // "5,000" may stand without its currency, and never with another one.
        return $one->kind === 'not' || $one->kind === 'per' || $known->kind === 'not' || $known->kind === 'per'
            ? $one->kind === $known->kind && ($one->kind === 'not' || $one->value === $known->value)
            : KeyFacts::same($one, $known);
    }

    /**
     * The sentence shows a rule or goes against it: it says the number of one, whatever it is about; or it is about what a
     * rule is about and says a value on the wrong side of its limit, or one nobody can compare with it. A rule without a
     * number keeps its whole topic out.
     *
     * @param  RuleRow  $rule
     * @param  array<string, string>  $texts
     * @param  list<Fact>  $said
     */
    private function touches(array $rule, SentencePoint $point, array $texts, array $said): bool
    {
        $value = $rule['value'] ?? [];
        $limit = isset($value['kind'], $value['value']) ? new Fact((string) $value['kind'], $value['value'], isset($value['unit']) ? (string) $value['unit'] : null) : null;
        if ($limit !== null && array_any($said, static fn (Fact $fact): bool => $fact->kind !== 'not' && $fact->kind !== 'per' && KeyFacts::same($fact, $limit))) {
            return true;
        }
        $topic = $this->topics[$rule['topic_id'] ?? ''] ?? null;
        if ($topic !== null && $topic['id'] !== $point->topic['id'] && ! in_array($topic['id'], $point->topic['holds'], true) && ! in_array($point->topic['id'], $topic['holds'], true)
            && ! array_any(self::LANGUAGES, static fn (string $language): bool => self::placesOf($topic, $texts[$language], $language) !== [])) {
            return false;
        }
        if ($limit === null) {
            return $topic !== null || self::shareAWord($rule['text'], $texts);
        }

        return $rule['op'] !== 'never' && array_any($said, static fn (Fact $fact): bool => (self::TOGETHER[$fact->kind] ?? '') === (self::TOGETHER[$limit->kind] ?? '-') && ! self::isWithin($fact, $limit, $rule['op']));
    }

    /** [$fact] is on the right side of [$limit]. False also when nobody can tell: another currency, a day without its year. */
    private static function isWithin(Fact $fact, Fact $limit, string $op): bool
    {
        [$is, $most] = [self::size($fact), self::size($limit)];
        $canCompare = $is !== null && $most !== null && ($fact->kind === $limit->kind || in_array('number', [$fact->kind, $limit->kind], true))
            && ($fact->kind === 'duration' || $fact->kind === 'date' || $fact->unit === null || $limit->unit === null || Lists::all()->sameMoney($fact->unit, $limit->unit));

        return $canCompare && ($op === 'at_least' ? $is >= $most : $is <= $most);
    }

    private static function size(Fact $fact): int|float|null
    {
        if ($fact->kind === 'date') {
            [$day, $month] = [...explode('-', (string) $fact->value), null];

            return $fact->unit === null || ! is_numeric($month) ? null : (int) $fact->unit * 10_000 + (int) $month * 100 + (int) $day;
        }
        $value = Text::number($fact->value);
        $length = $fact->kind === 'duration' ? (Lists::all()->lengths[$fact->unit ?? ''] ?? null) : null;

        // Days and months are no fixed number of each other, but far enough apart for a limit.
        return $fact->kind !== 'duration' ? $value : ($value === null || $length === null ? null : $value * $length[1] * ($length[0] === 'month' ? 30 * 1440 : 1));
    }

    /** @param  array<string, string>  $texts */
    private static function shareAWord(string $rule, array $texts): bool
    {
        $words = static fn (string $text): array => array_filter(array_map(static fn (Token $token): string => $token->word, Text::tokens($text, KeyFacts::guessLang($text))), static fn (string $word): bool => mb_strlen($word) >= self::RULE_WORD);
        $small = array_map(static fn (string $word): string => Text::fold($word, KeyFacts::guessLang($word)), array_merge(...array_values((array) config('madad.MM-21.small'))));
        $said = array_merge(...array_values(array_map($words, $texts)));

        return array_any($words($rule), static fn (string $word): bool => ! in_array($word, $small, true) && array_any($said, static fn (string $other): bool => Words::isAlike($word, $other, KeyFacts::guessLang($word))));
    }

    /**
     * [$text] says a word of [$topic].
     *
     * @param  TopicRow  $topic
     */
    private static function names(array $topic, string $text, string $language): bool
    {
        $tokens = Text::tokens($text, $language);
        foreach ([...array_values($topic['names']), ...array_merge(...array_values($topic['words']))] as $name) {
            foreach (Text::tokens($name, $language) as $word) {
                if (mb_strlen($word->word) > 2 && array_any($tokens, static fn (Token $token): bool => Words::isAlike($word->word, $token->word, $language))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Where [$topic] is called by one of its names or words, in characters.
     *
     * @param  TopicRow  $topic
     * @return list<array{0: int, 1: int}>
     */
    private static function placesOf(array $topic, string $text, string $language): array
    {
        return Words::places([...array_values($topic['names']), ...array_merge(...array_values($topic['words']))], $text, $language);
    }

    /** @param  list<array{0: int, 1: int}>  $places  in characters */
    private static function without(string $text, array $places): string
    {
        $letters = mb_str_split($text);
        foreach ($places as [$from, $to]) {
            for ($i = $from; $i < $to; $i++) {
                $letters[$i] = ' ';
            }
        }

        return implode('', $letters);
    }
}
