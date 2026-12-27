<?php

declare(strict_types=1);

namespace App\Services\Madad\Voice;

use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Fact;
use App\Stt\WordAlign;
use RuntimeException;

/**
 * What stands around a spoken value and is in no change ("per month", "at least"), so that he sees it under what was left out: every
 * word that is not known to be harmless (resources/madad/voice/plain.json), names no line that is meant and no person of the page.
 * This only marks. No list of words knows all that takes a price back or limits it, so none decides whether a value counts: he is
 * asked about each one (SaidChanges).
 */
final class PlainWords
{
    /** Signs that say something about a number: "4,500+", "~4,500", "-3,000". */
    private const SIGNS = '/[+~<>=≈≤≥±−*\/\x{2013}\x{2014}-]/u';

    /** @var array<string, array<string, list<string>>>|null */
    private static ?array $table = null;

    /** @var array<string, list<list<string>>> phrases as folded words, the longest first */
    private static array $phrases = [];

    /** They want less or more by this number, so the number is not the new value. */
    public bool $isMove = false;

    /** @var list<string> from the first to the last word that is not known, as the first one heard it and as the second did */
    public array $odd = [];

    /** @var list<Span> what he only takes back, as each of the two heard it: the 5,000 in "4,500, not 5,000" */
    public array $old = [];

    /** The sentence of the second one, when it has a word that is not known and that the first did not hear; else empty. */
    public string $second = '';

    /**
     * @param  Span  $here  the words that were said for the line
     * @param  list<array{0: Span, 1: list<string>}>  $values  places whose numbers and days are read, and the kinds of facts that their lines take: those of every wish in this sentence
     * @param  list<Span>  $own  places that are shown word by word, so nothing in them is lost
     * @param  list<string>  $names  the line's own words and those of the people
     * @param  list<string>  $others  the words of lines that nobody means here
     * @param  callable(Fact): bool  $isOld  a value that stands there already: "40%, not 50"
     * @param  bool  $mayHang  the "if" is another change of the list
     */
    public function __construct(BothEars $ears, Span $here, array $values, array $own, array $names, array $others, callable $isOld, bool $mayHang)
    {
        $sentence = $here->sentence(PHP_INT_MAX);
        [$names, $others] = [array_map(self::bare(...), self::keysOf($names)), array_map(self::bare(...), self::keysOf($others))];
        $others = array_diff($others, $names);
        $odd = self::look($sentence, $values, $own, $names, $others, $isOld, $mayHang);
        $beside = $ears->sentenceBeside($sentence);
        $oddToo = $beside === null ? [] : self::look($beside, array_merge(...array_map(static fn (array $value): array => array_map(static fn (Span $span): array => [$span, $value[1]], $ears->besideAll([$value[0]])), $values)), $ears->besideAll($own), $names, $others, $isOld, $mayHang);
        // Beside words of the first only when the second heard another one.
        $keys = array_map(self::bare(...), array_column($odd, 'key'));
        $this->second = array_any($oddToo, static fn (array $word): bool => ! in_array(self::bare($word['key']), $keys, true)) ? (string) $beside?->text() : '';
        $oddToo = $this->second === '' ? [] : $oddToo;
        foreach (array_filter([[$sentence, $odd], [$beside, $oddToo]], static fn (array $one): bool => $one[1] !== []) as [$in, $words]) {
            // One word alone ("if", "not") says nothing without its sentence, and neither do words that only the second one heard.
            $this->odd[] = count($words) === 1 || $in === $beside ? $in->text() : (new Span($in->line, $words[0]['from'], $words[count($words) - 1]['to']))->text();
        }
        foreach (array_filter([$sentence, $beside]) as $one) {
            $facts = array_filter($one->line->facts(), static fn (Fact $fact): bool => $one->holds($fact->start, $fact->end) && in_array($fact->kind, ['amount', 'number', 'percent'], true) && $isOld($fact) && self::notAt($one->line, $fact) !== null);
            $this->old = [...$this->old, ...array_values(array_map(static fn (Fact $fact): Span => new Span($one->line, $fact->start, $fact->end), $facts))];
        }
        $this->isMove = self::moves($sentence) || ($beside !== null && self::moves($beside));
    }

    /**
     * @param  list<array{0: Span, 1: list<string>}>  $values
     * @param  list<Span>  $own
     * @param  list<string>  $names
     * @param  array<string>  $others
     * @param  callable(Fact): bool  $isOld
     * @return list<array{key: string, from: int, to: int}> the words that are not known
     */
    private static function look(Span $sentence, array $values, array $own, array $names, array $others, callable $isOld, bool $mayHang): array
    {
        $line = $sentence->line;
        $free = array_map(static fn (Span $span): array => [$span->from, $span->to], $own);
        foreach ($line->facts() as $fact) {
            if (! $fact->weak && array_any($values, static fn (array $value): bool => in_array($fact->kind, $value[1], true) && $value[0]->touches($fact->start, $fact->end))) {
                $free[] = [$fact->start, $fact->end];
            }
            if (in_array($fact->kind, ['amount', 'number', 'percent'], true) && $isOld($fact) && ($not = self::notAt($line, $fact)) !== null) {
                array_push($free, [$fact->start, $fact->end], $not);
            }
        }
        if ($mayHang) {
            array_push($free, ...Words::spans('condition', $line->text, $line->lang()));
        }
        $words = self::words($sentence, $free);
        $keys = array_column($words, 'key');
        [$plain, $page, $lines] = array_map(static fn (string $list): array => array_fill_keys(self::found($list, $keys), true), ['plain', 'page', 'lines']);
        $nots = array_filter($line->facts(), static fn (Fact $fact): bool => $fact->kind === 'not');
        $each = array_filter($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, ['per', 'duration'], true));
        $known = [];
        foreach ($words as $n => ['key' => $key, 'from' => $from, 'to' => $to]) {
            // A line can hold a "no" itself. Said about a value it is still one.
            if (array_any($each, static fn (Fact $fact): bool => $from < $fact->end && $to > $fact->start)) {
                continue; // "a day" behind an amount is each day
            }
            $isName = in_array(self::bare($key), $names, true) && ! array_any($nots, static fn (Fact $not): bool => $from < $not->end && $to > $not->start);
            if ($isName || isset($page[$n]) || (isset($lines[$n]) && ! in_array(self::bare($key), $others, true)) || isset($plain[$n])) {
                $known[$n] = true;
            }
        }

        return array_values(array_filter($words, static fn (int $n): bool => ! isset($known[$n]), ARRAY_FILTER_USE_KEY));
    }

    /**
     * The "not" that is for the old value and for nothing else: right before it in English and Arabic ("not 50"), right behind it
     * in Urdu ("پچاس نہیں"), where a number that follows without a stop could be the one that is meant.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function notAt(Line $line, Fact $old): ?array
    {
        [$before, $behind] = [mb_substr($line->text, 0, $old->start, 'UTF-8'), mb_substr($line->text, $old->end, null, 'UTF-8')];
        if (preg_match('/(?<=\s)(\S+)\s+\z/u', $before, $found, PREG_OFFSET_CAPTURE) === 1 && self::isOneOf('not_before', $found[1][0])) {
            $from = mb_strlen(substr($before, 0, $found[1][1]), 'UTF-8');

            return [$from, $from + mb_strlen($found[1][0], 'UTF-8')];
        }
        if (preg_match('/\A\s+(\S+)(\s+\S+)?/u', $behind, $found) !== 1 || ! self::isOneOf('not_behind', $found[1])) {
            return null;
        }
        $from = $old->end + mb_strpos($behind, $found[1], 0, 'UTF-8');
        $to = $from + mb_strlen($found[1], 'UTF-8');
        $isForNext = preg_match('/[\p{P}]\z/u', $found[1]) !== 1 && array_any($line->facts(), static fn (Fact $fact): bool => $fact->start > $to && trim(mb_substr($line->text, $to, $fact->start - $to, 'UTF-8')) === '');

        return $isForNext ? null : [$from, $to];
    }

    private static function moves(Span $sentence): bool
    {
        $words = self::words($sentence, []);
        $keys = array_column($words, 'key');
        if (self::found('moves', $keys) === []) {
            return false;
        }
        // "Reduce the price to 4,500" names the new one.
        $to = array_map(static fn (int $n): int => $words[$n]['to'], self::found('to', $keys));
        $numbers = array_filter($sentence->line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'number', 'percent'], true) && $sentence->holds($fact->start, $fact->end));

        return ! array_all($numbers, static fn (Fact $fact): bool => array_any($to, static fn (int $end): bool => $end <= $fact->start && trim(mb_substr($sentence->line->text, $end, $fact->start - $end, 'UTF-8')) === ''));
    }

    /**
     * The words of [$sentence] outside of [$free]. What is left of one that is half in it counts, and so does a sign at a number.
     *
     * @param  list<array{0: int, 1: int}>  $free
     * @return list<array{key: string, from: int, to: int}>
     */
    private static function words(Span $sentence, array $free): array
    {
        preg_match_all('/\S+/u', $sentence->text(), $found, PREG_OFFSET_CAPTURE);
        $words = [];
        foreach ($found[0] as [$word, $byte]) {
            $from = $sentence->from + mb_strlen(substr($sentence->text(), 0, $byte), 'UTF-8');
            $rest = '';
            $isCut = false;
            foreach (mb_str_split($word) as $n => $letter) {
                $isFree = array_any($free, static fn (array $span): bool => $from + $n >= $span[0] && $from + $n < $span[1]);
                $isCut = $isCut || $isFree;
                $rest .= $isFree ? '' : $letter;
            }
            $key = self::key($rest);
            if ($key === '' && preg_match(self::SIGNS, $rest) === 1 && ($isCut || preg_match('/\A[\p{Pd}]+\z/u', $rest) !== 1)) {
                $key = $rest;
            }
            if ($key !== '') {
                $words[] = ['key' => $key, 'from' => $from, 'to' => $from + mb_strlen($word, 'UTF-8')];
            }
        }

        return $words;
    }

    /**
     * Which of [$keys] stand in a phrase of [$list].
     *
     * @param  list<string>  $keys
     * @return list<int>
     */
    private static function found(string $list, array $keys): array
    {
        $found = [];
        foreach (self::phrases($list) as $phrase) {
            for ($n = 0; $n + count($phrase) <= count($keys); $n++) {
                if (array_slice($keys, $n, count($phrase)) === $phrase) {
                    array_push($found, ...range($n, $n + count($phrase) - 1));
                }
            }
        }

        return array_values(array_unique($found));
    }

    private static function isOneOf(string $list, string $word): bool
    {
        return self::found($list, [self::key($word)]) !== [];
    }

    /** @return list<list<string>> */
    private static function phrases(string $list): array
    {
        self::$table ??= json_decode((string) file_get_contents(resource_path('madad/voice/plain.json')), true, flags: JSON_THROW_ON_ERROR);

        return self::$phrases[$list] ??= array_map(static fn (string $phrase): array => self::keysOf([$phrase]), array_merge(...array_values(self::$table[$list] ?? throw new RuntimeException("No list of words named {$list}."))));
    }

    /**
     * @param  array<string>  $texts
     * @return list<string>
     */
    private static function keysOf(array $texts): array
    {
        return array_map(self::key(...), array_merge(...array_map(WordAlign::tokens(...), array_values($texts))));
    }

    /** The word without the "and" that Arabic writes onto it. */
    private static function key(string $word): string
    {
        $key = WordAlign::key($word);

        return preg_replace('/\A[وف](?=(?:ال|لل)\p{L}{2}|\p{L}{4})/u', '', $key) ?? $key;
    }

    /** A name of a line or a person also without its "the": "إطلاق" is "الإطلاق". But "اليوم" is today, and "يوم" is a day. */
    private static function bare(string $key): string
    {
        return preg_replace('/\A(?:ال|لل)(?=\p{L}{2})/u', '', $key) ?? $key;
    }
}
