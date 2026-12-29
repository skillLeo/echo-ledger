<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Agreed\Body;
use App\Services\Madad\Agreed\PageDay;
use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\QuoteGate;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;

/**
 * The lines of a page before anybody saw them. A model wrote their words, so they go through the gates once more, in each
 * language, and every line has to fit on a real page by itself (Body::checked). Its value, its proof and its questions come
 * from the point, never from what was written. No word is repaired. What is wrong is left out with its reason; what is only in
 * doubt stays with one more question to the owner, and stands on no page before the tap (body). Words with another "not" or "if"
 * than the call are wrong until a second reader says that they mean the same, and then they are still asked about.
 *
 * Nothing in here knows a model, a clock or the database.
 *
 * @phpstan-import-type Value from Point
 * @phpstan-import-type Call from PointGate
 * @phpstan-import-type Sent from PageWriter
 * @phpstan-import-type Shown from SecondReader
 * @phpstan-import-type Missed from SecondReader
 * @phpstan-import-type Verdict from SecondReader
 *
 * @phpstan-type Row array{ref: string, words: string, side: string|null, start_ms: int, why: string, fact: string|null}
 * @phpstan-type Draft array{id: string, group: string, who: string|null, topic: string|null, label: array<string, string>, text: array<string, string>, value: Value, note: array<string, string>, asks: list<string>, options: list<Value>, proof: non-empty-list<array{0: string, 1: string}>, start_ms: int, end_ms: int, fact: string|null, suggests?: array<string, string|true>, gift?: bool, only_you?: list<string>}
 * (gift: something free or in the price, with its name and no words; true: its owner can say by a tap that it is in the price)
 */
final class PageLines
{
    /** The two of a call. A page names them by these ids. */
    public const PEOPLE = [['id' => 'me'], ['id' => 'them']];

    /** A label of four words and a text of fourteen are asked for; Arabic and Urdu need a few more. */
    private const LABEL = 7;

    private const TEXT = 22;

    /** Questions that ask "is it agreed?" already: nobody is asked the same thing twice about one line. */
    private const ASKS_THE_SAME = [Problem::Agreed, Problem::Fits, Problem::Differs, Problem::OneSide, Problem::Maybe];

    /** What the owner is asked about a gift. That it is agreed, or in the price, is never asked: only its name stands there. */
    private const ASKS_OF_A_GIFT = [Problem::Red, Problem::Doubt, Problem::TwoAnswers, Problem::TwoDays, Problem::Time, Problem::MoreSaid];

    /** A weekday in the words of these is a day to tap, or stands for one: only a rule holds longer. */
    private const NO_RULES = ['price', 'payment', 'date', 'promise', 'place'];

    /** The owner looks through no longer list. A call of an hour has about fifteen things that only one side said. */
    private const LEFT_OUT = 60;

    /**
     * What the writer gets of the points: the words of the call that say them, and what the program will print beside.
     *
     * @param  list<Point>  $points
     * @param  Call  $call
     * @return list<Sent>
     */
    public static function sent(array $points, array $call): array
    {
        return array_map(static function (Point $point) use ($call): array {
            $all = [$point->value, ...$point->options];
            $prints = array_keys(array_filter(['a price' => array_column($all, 'money') !== [], 'a percent' => array_column($all, 'percent') !== [], 'a day' => self::printsADay($point), 'how often it is paid, and the tax' => $point->note !== []]));

            return ['id' => $point->id, 'group' => $point->group, 'who' => $point->who, 'about' => $point->topic,
                'quotes' => array_map(static fn (array $proof): array => ['who' => $call['lines'][$proof[0]]['side'], 'words' => $proof[1]], $point->proof), 'program_writes' => $prints];
        }, $points);
    }

    /**
     * @param  Call  $call
     * @param  array<string, array<string, array{label: string, text: string}>>  $written  what PageWriter gave
     * @param  non-empty-list<string>  $languages
     * @return array{lines: list<Draft>, left_out: list<Row>}
     */
    public static function written(Points $points, array $call, array $written, array $languages): array
    {
        $lines = [];
        $leftOut = $points->leftOut;
        $doubts = array_merge([], ...array_map(static fn (Point $point): array => $point->says === 'included' ? $point->later : [], $points->points));
        // A percent is counted from the line of its price, so the prices come first.
        $byPrice = [...array_filter($points->points, static fn (Point $point): bool => ! isset($point->value['of'])), ...array_filter($points->points, static fn (Point $point): bool => isset($point->value['of']))];
        foreach ($byPrice as $point) {
            $line = self::made($point, $written[$point->id] ?? [], $call, $languages, $lines);
            if (is_array($line)) {
                // "But the delivery only when my boss agrees" stands under the gift for its owner alone. As a rule of its own it waits for them too.
                $isDoubt = ! isset($line['only_you']) && ! in_array($point->kind, ['price', 'payment'], true) && array_any($doubts, static fn (string $said): bool => self::overlap($point->beside[0], $said));
                $lines[$point->id] = $isDoubt ? self::held($line, $point) : $line;
            } else {
                $first = $point->proof[0];
                $leftOut[] = new LeftOut($first[0], $first[1], $call['lines'][$first[0]]['side'], $point->startMs, $line, $point->factId);
            }
        }
        $inOrder = array_values(array_filter(array_map(static fn (Point $point): ?array => $lines[$point->id] ?? null, $points->points)));

        return ['lines' => $inOrder, 'left_out' => self::rows($leftOut)];
    }

    /**
     * Whether the second reader looks at a call of which no point was made: only when an amount, a part or a day was spoken of. Small
     * talk costs nothing.
     *
     * @param  list<Line>  $lines
     */
    public static function isWorthALook(array $lines): bool
    {
        return array_any($lines, static fn (Line $line): bool => array_any($line->facts(), static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'percent', 'date', 'weekday'], true)));
    }

    /**
     * What the second reader sees of the lines.
     *
     * @param  list<Draft>  $lines
     * @return list<Shown>
     */
    public static function shown(array $lines): array
    {
        $labels = array_column($lines, 'label', 'id');
        $words = static function (array $line): array {
            $languages = array_keys($line['label'] + $line['text']);

            return array_combine($languages, array_map(static fn (string $language): string => trim(($line['label'][$language] ?? '').': '.($line['text'][$language] ?? ''), ': '), $languages));
        };

        return array_map(static fn (array $line): array => [
            'id' => $line['id'], 'group' => $line['group'], 'who' => $line['who'],
            // It has the sentence that was said to look at: the page has the name alone.
            'words' => $words(($line['gift'] ?? false) ? [...$line, 'text' => [array_key_first($line['label']) ?? 'en' => $line['only_you'][0]]] : $line),
            'value' => self::said($line, $labels), 'quotes' => array_column($line['proof'], 1),
            // Not that code doubts the words: whoever looks at them a second time looks with their own eyes.
            'open' => array_values(array_map(static fn (string $ask): string => Problem::from($ask)->words()['en'], array_filter($line['asks'], static fn (string $ask): bool => ! in_array($ask, [Problem::Fits->value, Problem::Differs->value], true)))),
            'choices' => array_values(array_filter(array_map(static fn (array $value): ?string => self::said(['value' => $value, 'note' => []] + $line, $labels), $line['options']))),
        ], $lines);
    }

    /**
     * What the second reader calls wrong goes. What it is not sure of, or did not look at, is a question to the owner, and so is a line
     * in two languages of which it does not say that both are the same. What only one side said, by our own rules and by the second
     * reader too, is no question: it goes to the owner's list ([isOnlyTalk]). What it
     * misses goes there as well, and only when its words really stand in the call. What it misses and calls agreed is a line
     * with a question ([missed]), and never one without.
     *
     * @param  array{lines: list<Draft>, left_out: list<Row>}  $draft
     * @param  Verdict  $verdict
     * @param  list<Line>  $lines
     * @param  Call  $call
     * @param  Points|null  $points  those the lines were made of; null: what is missing only goes to the list
     * @param  list<string>  $languages  those of the page, the one of the owner first
     * @return array{lines: list<Draft>, left_out: list<Row>}
     */
    public static function checked(array $draft, array $verdict, array $lines, array $call, ?Points $points = null, array $languages = []): array
    {
        $isSame = static fn (array $line): bool => ($verdict['same'][$line['id']] ?? false) === true;
        $stays = array_filter($draft['lines'], static fn (array $line): bool => ! in_array($line['id'], $verdict['wrong'] ?? [], true) && ($isSame($line) || ! in_array(Problem::Differs->value, $line['asks'], true)));
        // Half of a price that is gone is half of nothing.
        $stays = array_filter($stays, static fn (array $line): bool => ! isset($line['value']['of']) || in_array($line['value']['of'], array_column($stays, 'id'), true));
        $nobody = [...$verdict['nobody'] ?? [], ...array_column(array_filter($stays, static fn (array $line): bool => isset($verdict['yes'][$line['id']]) && ! self::isYes($line, $verdict['yes'][$line['id']], $call)), 'id')];
        $talk = array_filter($stays, static fn (array $line): bool => self::isOnlyTalk($line, $nobody, $stays));
        $stays = array_diff_key($stays, $talk);
        $out = array_map(static fn (array $line): LeftOut => new LeftOut($line['proof'][0][0], $line['proof'][0][1], $call['lines'][$line['proof'][0][0]]['side'], $line['start_ms'], Problem::OtherMeaning, $line['fact']), array_values(array_diff_key($draft['lines'], $stays, $talk)));
        $only = array_map(static fn (array $line): LeftOut => new LeftOut($line['proof'][0][0], $line['proof'][0][1], $call['lines'][$line['proof'][0][0]]['side'], $line['start_ms'], Problem::NotAgreed, $line['fact']), array_values($talk));
        // Our own rule read a yes, and the second reader says that there is none: one of the two is wrong.
        $isDenied = static fn (array $line): bool => count($line['proof']) > 1 && in_array($line['id'], $verdict['nobody'] ?? [], true);
        $isAsked = static fn (array $line): bool => array_intersect(array_column(self::ASKS_THE_SAME, 'value'), $line['asks']) !== [];
        $asked = array_map(static fn (array $line): array => ($isSame($line) && ! $isDenied($line)) || $isAsked($line) ? $line : [...$line, 'asks' => [...$line['asks'], Problem::Agreed->value]], array_values($stays));
        // Each of the two reads one language only. What code cannot compare ("two doors and one window") a reader has to call the same.
        $isInOne = static fn (array $line): bool => ($line['label'] === [] ? count($languages) : count($line['label'])) < 2;
        $asked = array_map(static fn (array $line): array => $isInOne($line) || ($verdict['both'][$line['id']] ?? false) === true ? $line : [...$line, 'asks' => [...$line['asks'], Problem::BothLanguages->value]], $asked);
        // A gift stands there with its name alone, and nobody has to say yes to a name.
        $asked = array_map(static fn (array $line): array => ($line['gift'] ?? false) ? [...$line, 'asks' => array_values(array_intersect($line['asks'], array_column(self::ASKS_OF_A_GIFT, 'value')))] : $line, $asked);
        $byRef = [];
        foreach ($lines as $line) {
            $byRef[$line->ref] = $line;
        }
        $stopped = self::fromRows($draft['left_out']);
        $leftOut = [...$stopped, ...$out, ...$only];
        // The facts of a call can change while somebody reads: then its points are not those of these lines any more.
        $isSameCall = $points !== null && $languages !== [] && array_all($draft['lines'], static fn (array $line): bool => array_any($points->points, static fn (Point $point): bool => $point->id === $line['id'] && $point->factId === $line['fact'] && $point->proof === $line['proof']));
        $standing = $isSameCall ? array_values(array_filter($points->points, static fn (Point $point): bool => in_array($point->id, array_column($asked, 'id'), true))) : [];
        $before = count($standing);
        foreach ($verdict['missing'] as $n => $one) {
            $line = $byRef[$one['line']] ?? null;
            $quote = $line === null ? null : QuoteGate::find($line, $one['quote']);
            if ($line === null || ! $quote instanceof Span || array_any($asked, static fn (array $known): bool => self::holds($known, array_find($standing, static fn (Point $point): bool => $point->id === $known['id'])?->kind, $quote, $one))) {
                continue;
            }
            $isIt = static fn (LeftOut $row): bool => $row->ref === $line->ref && self::overlap($row->words, $quote->text());
            $found = $isSameCall && ($one['agreed'] ?? false) && count($asked) < Points::MOST
                ? self::missed($points, "m{$n}", $one, $quote, array_any($stopped, $isIt), $verdict['wrong'] ?? [], $call, $languages[0], array_column($asked, null, 'id')) : null;
            if ($found !== null) {
                [$standing[], $asked[]] = $found;
                $leftOut = array_filter($leftOut, static fn (LeftOut $row): bool => ! $isIt($row));
            } elseif (! array_any($leftOut, $isIt)) {
                $leftOut[] = new LeftOut($line->ref, $quote->text(), $line->side, (int) $line->startMs, self::whyMissing($quote, $call));
            }
        }
        // Half of the only price was half of that one. With a price more it is a question, also when nobody knows yet how much that one is.
        if (array_any(array_slice($standing, $before), static fn (Point $point): bool => $point->kind === 'price')) {
            $prices = Points::prices($standing);
            $asked = array_map(static fn (array $line): array => ! isset($line['value']['of']) ? $line : [...$line, 'asks' => array_values(array_unique([...$line['asks'], Problem::OfWhat->value])),
                'options' => array_map(static fn (Point $price): array => [...$line['value'], 'of' => $price->id], $prices)], $asked);
        }
        $asked = array_map(static fn (array $line): array => self::leavesOut($line, $call) ? [...$line, 'asks' => [...$line['asks'], Problem::Fits->value]] : $line, $asked);
        usort($asked, static fn (array $one, array $other): int => $one['start_ms'] <=> $other['start_ms']);
        $asked = array_map(static fn (array $line): array => [...$line, ...array_filter(['suggests' => Suggested::to($line, $verdict['who'][$line['id']] ?? null, $byRef[$line['proof'][0][0]] ?? null, $call)])], $asked);

        return ['lines' => $asked, 'left_out' => self::rows(array_values($leftOut))];
    }

    /**
     * Whether a line holds only what one side said: our own rule found no yes, and the second reader read the call to its end and found
     * none either. One of the two alone decides nothing, for each of them misses a yes now and then. Two answers in the call and a price
     * that a part is counted from stay questions, and so does what one of them promised: that needs no yes.
     *
     * @param  Draft  $line
     * @param  list<string>  $nobody  the ids of the lines to which nobody said yes
     * @param  array<int, Draft>  $lines  those that stay
     */
    private static function isOnlyTalk(array $line, array $nobody, array $lines): bool
    {
        return in_array($line['id'], $nobody, true) && count($line['proof']) === 1 && in_array(Problem::OneSide->value, $line['asks'], true) && ! in_array(Problem::TwoAnswers->value, $line['asks'], true)
            && ! array_any($lines, static fn (array $other): bool => in_array($line['id'], array_column([$other['value'], ...$other['options']], 'of'), true));
    }

    /**
     * Whether the line that the second reader names as the yes to this one can be it ([NamedYes]). An agreed amount is never put away by
     * a rule of ours. Where it names no line of the call it did not look, and the question stays.
     *
     * @param  Draft  $line
     * @param  Call  $call
     */
    private static function isYes(array $line, string $yes, array $call): bool
    {
        $is = $call['lines'][$yes] ?? null;

        return $is === null || NamedYes::canBe($is, $call['lines'][$line['proof'][0][0]], $line['proof'][0][1])
            || array_any([$line['value'], ...$line['options']], static fn (array $value): bool => isset($value['money']) || isset($value['percent']));
    }

    /**
     * Whether an amount of the quote stands neither in the value nor in the words of its line. "The deposit is kept" is right, and nobody
     * reads in it how much is kept. A question about the whole line shows the quote already, so there it needs no second one.
     *
     * @param  Draft  $line
     * @param  Call  $call
     */
    private static function leavesOut(array $line, array $call): bool
    {
        if (($line['gift'] ?? false) || array_intersect([Problem::MoreSaid->value, ...array_column(self::ASKS_THE_SAME, 'value')], $line['asks']) !== []) {
            return false;
        }
        [$ref, $quote] = $line['proof'][0];
        // A bare number is an amount only when it is a big one: "in one folder", "at 5".
        $said = array_filter(KeyFacts::read($quote, $call['lines'][$ref]['lang']), static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'percent'], true) || ($fact->kind === 'number' && $fact->value >= 100));
        $isValue = static fn (Fact $fact): bool => array_any([$line['value'], ...$line['options']], static fn (array $value): bool => (isset($value['money'], $value['unit']) && PointGate::isMoney($fact, $value['money'], $value['unit'])) || (isset($value['percent']) && $fact->value == $value['percent']));
        $reads = array_map(static fn (string $language): array => KeyFacts::read($line['label'][$language].'. '.($line['text'][$language] ?? ''), $language), array_keys($line['label']));

        return array_any($said, static fn (Fact $fact): bool => ! $isValue($fact) && array_any($reads, static fn (array $words): bool => ! array_any($words, static fn (Fact $one): bool => $one->value == $fact->value)));
    }

    /**
     * A line for something agreed that no line holds. A point that only lost its words is still there, with its yes and its days; one
     * with an amount, and one whose line was called wrong, is made again of the quote (Points::missed): the old name and thing are gone.
     * What our own code left out for another reason than its words stays out: it was taken back, it speaks to Madad, the number is
     * private. The words come from the second reader, and nobody looks at them after it but the owner. So there are some only in the
     * language of the owner, they go through the gates like all others, another "not" or "if" is not taken here, and the owner is
     * always asked.
     *
     * @param  Missed  $one
     * @param  Span  $quote  its words as they stand in the call
     * @param  bool  $isStopped  our own code left it out
     * @param  list<string>  $wrong  the ids of the lines that the second reader calls wrong
     * @param  Call  $call
     * @param  string  $language  the one of the owner
     * @param  array<string, Draft>  $lines  those that stay, by id
     * @return array{Point, Draft}|null
     */
    private static function missed(Points $points, string $id, array $one, Span $quote, bool $isStopped, array $wrong, array $call, string $language, array $lines): ?array
    {
        $kind = $one['kind'] ?? '';
        $words = ($one['words'] ?? []) + ['label' => '', 'text' => ''];
        $old = array_find($points->points, static fn (Point $point): bool => ! isset($lines[$point->id]) && ! in_array($point->id, $wrong, true) && self::holds(self::line($point, [], []), $point->kind, $quote, $one));
        // The amount of the old one belongs to the thing that the reading found, and the second reader may name another.
        $isPriced = $old !== null && array_any([$old->value, ...$old->options], static fn (array $value): bool => isset($value['money']) || isset($value['percent']));
        $point = match (true) {
            $old !== null && ! $isPriced => $old,
            $old === null && $isStopped => null,
            default => $points->missed($id, $one['line'], $quote->text(), $kind, $words['label']),
        };
        if (! $point instanceof Point) {
            return null;
        }
        $line = self::made($point->with(asks: [Problem::Agreed]), [$language => $words], $call, [$language], $lines);
        if (! is_array($line) || in_array(Problem::Differs->value, $line['asks'], true)) {
            return null;
        }
        $isGift = ($line['gift'] ?? false) === true;
        $isOnlyAName = $line['group'] !== 'not_included' && array_filter($line['text']) === [];
        // "Photos" alone says neither what somebody does nor which rule holds, and nobody sees that "Hosting" is in the price.
        if ($isOnlyAName && ! $isGift && ($line['group'] !== 'price_dates' || $point->says !== null)) {
            return null;
        }
        // One question about what is missing is enough: which day it is, or what goes with it.
        if (($isOnlyAName || $isGift) && [$line['value'], $line['options']] === [[], []] && array_intersect(array_column([Problem::MoreSaid, Problem::TwoDays, Problem::Time], 'value'), $line['asks']) === []) {
            $line['asks'] = [Problem::MoreSaid->value, ...$line['asks']];
        }
        $same = array_intersect(array_column(self::ASKS_THE_SAME, 'value'), $line['asks']);

        return [$point, count($same) === 1 ? $line : [...$line, 'asks' => array_values(array_diff($line['asks'], [Problem::Agreed->value]))]];
    }

    /**
     * Whether a line says what stands in these words of the call. One about a price holds no day of the same words, and the other way
     * round. A price without its amount is there only under the same name: "the deposit on Sunday and the rest on Thursday" are two, and
     * a line too many is better than one that is lost.
     *
     * @param  Draft  $line
     * @param  string|null  $is  the kind of its point; null: not known
     * @param  Missed  $one  what the second reader found in the quote
     */
    private static function holds(array $line, ?string $is, Span $quote, array $one): bool
    {
        $kind = $one['kind'] ?? '';
        $prints = array_merge(...[$line['value'], ...$line['options']]);
        $names = array_map(static fn (string $name): string => mb_strtolower(Said::squeezed($name)), [$one['words']['label'] ?? '', ...$line['label']]);

        return array_any($line['proof'], static fn (array $known): bool => $known[0] === $quote->line->ref && self::overlap($known[1], $quote->text())) && match ($kind) {
            'price', 'payment' => isset($prints['money']) || isset($prints['percent']) || ($is === $kind && in_array($names[0], array_slice($names, 1), true)),
            'date' => isset($prints['date']) || in_array(Problem::TwoDays->value, $line['asks'], true),
            default => true,
        };
    }

    /**
     * The lines as the owner gets them. An id is made of everything that stands on the line, so a tap counts for those words and
     * that value only: a page that is made again gives another line another id, and the same line the same one.
     *
     * @param  array{lines: list<Draft>, left_out: list<Row>}  $draft
     * @return array{lines: list<Draft>, left_out: list<Row>}
     */
    public static function named(array $draft): array
    {
        /** @var array<string, string> $ids */
        $ids = [];
        $lines = $draft['lines'];
        // A percent names the line of its price, so the prices get their ids first.
        foreach ([false, true] as $isPart) {
            foreach ($lines as $n => $line) {
                if (isset($line['value']['of']) !== $isPart) {
                    continue;
                }
                $line['value'] = self::renamed($line['value'], $ids);
                // A part of a price that is not on the draft is no answer to tap.
                $line['options'] = array_values(array_map(static fn (array $value): array => self::renamed($value, $ids), array_filter($line['options'], static fn (array $value): bool => ! isset($value['of']) || isset($ids[$value['of']]))));
                $seen = json_encode(array_diff_key($line, ['id' => 0, 'fact' => 0, 'start_ms' => 0, 'end_ms' => 0]), JSON_THROW_ON_ERROR);
                $id = 'l'.substr(hash('sha256', $seen), 0, 16);
                $same = count(array_filter($ids, static fn (string $other): bool => str_starts_with($other, $id))); // the very same line twice
                $ids[$line['id']] = $id.($same === 0 ? '' : "-{$same}");
                // The name and its value say all of such a line. Without one of them it keeps the place for words: "half now" is answered there.
                $lines[$n] = [...$line, 'id' => $ids[$line['id']], 'text' => array_filter($line['text']) === [] && $line['value'] !== [] && $line['label'] !== [] ? [] : $line['text']];
            }
        }

        return [...$draft, 'lines' => $lines];
    }

    /**
     * Whether two languages of a line say something else, with the people of the page. "I will send it" names nobody, also when the
     * other one is called Will: a name in Latin letters has its capital.
     *
     * @param  Call  $call
     */
    private static function differ(string $first, string $firstLang, string $second, string $secondLang, array $call): bool
    {
        $isNoName = static function (string $name) use ($first, $second): bool {
            $count = preg_match_all('/(?<!\p{L})'.preg_quote($name, '/').'(?!\p{L})/iu', "{$first}\n{$second}", $found);

            return $count > 0 && array_all($found[0], static fn (string $word): bool => preg_match('/^\p{Ll}/u', $word) === 1);
        };
        $people = array_map(static fn (array $names): array => array_filter($names, static fn (string $name): bool => ! $isNoName($name)), $call['people'] ?? []);

        return TwoLanguages::differ($first, $firstLang, $second, $secondLang, $people) !== [];
    }

    /**
     * @param  Value  $value
     * @param  array<string, string>  $ids  the new one by the old one
     * @return Value
     */
    private static function renamed(array $value, array $ids): array
    {
        return isset($value['of']) ? [...$value, 'of' => $ids[$value['of']] ?? $value['of']] : $value;
    }

    /**
     * The page as Body wants it: the lines the owner looked at, and of those only what he need not be asked about any more. A part of
     * a price goes with its price or not at all.
     *
     * @param  list<Draft>  $lines
     * @param  list<string>  $lookedAt  their ids
     * @return array{people: list<array{id: string}>, points: list<array<string, mixed>>}
     */
    public static function body(array $lines, array $lookedAt): array
    {
        $ready = array_filter($lines, static fn (array $line): bool => in_array($line['id'], $lookedAt, true) && $line['asks'] === []);
        $ids = array_column($ready, 'id');
        $ready = array_filter($ready, static fn (array $line): bool => ! isset($line['value']['of']) || in_array($line['value']['of'], $ids, true));

        return ['people' => self::PEOPLE, 'points' => array_map(self::publicLine(...), array_values($ready))];
    }

    /**
     * The line of a point: the written words when nothing speaks against them, else the thing beside its value by code, else the
     * written words that are only in doubt, with a question.
     *
     * @param  array<string, array{label: string, text: string}>  $words  by language
     * @param  Call  $call
     * @param  non-empty-list<string>  $languages
     * @param  array<string, Draft>  $lines  those that passed, by id
     * @return Draft|Problem
     */
    private static function made(Point $point, array $words, array $call, array $languages, array $lines): array|Problem
    {
        if (isset($point->value['of']) && ! isset($lines[$point->value['of']])) {
            return Problem::Unsure;
        }
        // A price says all with its amount. What the writer put beside it about something free stays away, and its owner is asked.
        $isPrice = $point->group !== 'not_included' && in_array($point->kind, ['price', 'payment'], true);
        $ours = array_intersect_key($words, array_flip($languages));
        $saysSo = static fn (array $one, string $language): bool => GiftWords::areInName($one['label'], $language) || GiftWords::areIn($one['text'], $language);
        if ($point->says === 'included' || ($isPrice && (($point->isFree && array_any($ours, static fn (array $one): bool => trim($one['text']) !== '')) || array_any($ours, $saysSo)))) {
            return self::byItsName($point, $words, $call, $languages, $lines);
        }
        $line = self::asWritten($point, $words, $call, $languages, $lines);
        if (! is_array($line)) {
            return $line;
        }
        // A promise or a rule is nothing without its words. When it says that something is free they stay, and wait for the yes of its owner.
        $isFree = $point->isFree || ($point->group !== 'not_included' && array_any($line['label'], GiftWords::areInName(...))) || array_any($line['text'], GiftWords::areIn(...));

        return $isFree ? self::held($line, $point) : $line;
    }

    /**
     * @param  Draft  $line
     * @return Draft it waits for the yes of its owner, who sees what was said under it. A name that only says "free" is none: they write it
     */
    private static function held(array $line, Point $point): array
    {
        $isNoName = array_filter($line['text']) === [] && array_any($line['label'], GiftWords::areInName(...));

        return [...$line, 'label' => $isNoName ? [] : $line['label'], 'gift' => false, 'only_you' => self::whatWasSaid($point), 'asks' => array_values(array_unique([...$line['asks'], Problem::MoreSaid->value]))];
    }

    /**
     * @param  array<string, array{label: string, text: string}>  $words  by language
     * @param  Call  $call
     * @param  non-empty-list<string>  $languages
     * @param  array<string, Draft>  $lines
     * @return Draft|Problem
     */
    private static function asWritten(Point $point, array $words, array $call, array $languages, array $lines): array|Problem
    {
        $looks = array_combine($languages, array_map(static fn (string $language): array => self::looked($point, $words[$language] ?? null, $language, $call), $languages));
        $why = array_find(array_merge(...array_values($looks)), static fn (Problem $problem): bool => $problem->stops());
        if ($why === null && count($languages) === 2 && self::differ(self::says($words[$languages[0]]), $languages[0], self::says($words[$languages[1]]), $languages[1], $call)) {
            $why = Problem::Languages;
        }
        $fits = static fn (array $languages): bool => self::fitsAPage($point, array_intersect_key($words, array_flip($languages)), $languages, $lines);
        if ($why === null && $fits($languages)) {
            return self::line($point->with(asks: array_values(array_unique(array_merge(...array_values($looks)), SORT_REGULAR))), $words, $languages);
        }
        $isMadeUp = array_any(array_merge(...array_values($looks)), static fn (Problem $problem): bool => $problem->stops() && ! $problem->isDoubt());
        $byCode = self::byCode($point, $words, $isMadeUp, $call, $languages, $lines);
        if ($byCode !== null) {
            return $byCode;
        }
        // Somebody whom nobody named stands in the words: then the same can stand in the other language, and nobody can see it there.
        if ($why !== null && in_array(Problem::OtherMeaning, array_merge(...array_values($looks)), true)) {
            return $why;
        }
        $level = static fn (array $problems): int => max([0, ...array_map(static fn (Problem $problem): int => match (true) {
            ! $problem->stops() => 0,
            $problem->isDoubt() => 1,
            default => 2,
        }, $problems)]);
        $best = min(array_map($level, $looks));
        $kept = $best === 2 ? [] : array_values(array_filter($languages, static fn (string $language): bool => $level($looks[$language]) === $best));
        // The owner reads the first language. They are not asked about words that they may not be able to read, and what the other one
        // says beside theirs nobody would see.
        if (! in_array($languages[0], $kept, true)) {
            return $why ?? Problem::NotWritten;
        }
        $kept = count($kept) === 2 && self::differ(self::says($words[$kept[0]]), $kept[0], self::says($words[$kept[1]]), $kept[1], $call) ? [$kept[0]] : $kept;
        if (! $fits($kept)) {
            return $why ?? Problem::NotWritten;
        }
        $asks = array_filter(array_merge(...array_map(static fn (string $language): array => $looks[$language], $kept)), static fn (Problem $problem): bool => ! $problem->stops());

        return self::line($point->with(asks: [...array_values($asks), $best === 1 ? Problem::Differs : Problem::Fits]), $words, $kept);
    }

    /**
     * The line of something that is free or in the price, or of a price beside it: its name, and no word of the call. No rule can tell from every "but" behind it
     * whether it still holds, nor which words may go to the other person. So its owner says by a tap whether it is in the price.
     *
     * @param  array<string, array{label: string, text: string}>  $words  by language
     * @param  Call  $call
     * @param  non-empty-list<string>  $languages
     * @param  array<string, Draft>  $lines
     * @return Draft|Problem
     */
    private static function byItsName(Point $point, array $words, array $call, array $languages, array $lines): array|Problem
    {
        $why = array_find(PointGate::problems($point->asked(null, $languages[0]), $call), static fn (Problem $problem): bool => $problem->stops() && ! $problem->isDoubt());
        if ($why !== null) {
            return $why;
        }
        $isGift = $point->says === 'included';
        [$names, $isKnown] = self::namesOfGift($point, array_intersect_key($words, array_flip($languages)), $call, $languages);
        $line = [...self::line($point, array_fill_keys($languages, ['label' => '', 'text' => '']), $languages), 'label' => $names, 'gift' => $isGift, 'only_you' => self::whatWasSaid($point)];
        if ($names !== [] && ! self::isOnPage($line['value'] === [] && $line['options'] !== [] ? ['value' => $line['options'][0]] + $line : $line, $lines)) {
            return Problem::NotWritten;
        }
        // Which day it is, or for how long, does not stand there. Without a name nobody can read what it is, so its owner writes the words.
        // Only the name that the memory has goes out by itself: one that the writer made can have more of the call in it.
        if ($isGift) {
            [$line['asks'], $line['options']] = [array_values(array_diff($line['asks'], [Problem::TwoDays->value, Problem::Time->value])), []];
        }

        return $isGift && $isKnown ? $line : [...$line, 'asks' => array_values(array_unique([...$line['asks'], Problem::MoreSaid->value]))];
    }

    /**
     * For the owner alone: first the sentence itself, then what was said about it later. [publicLine] and [CheckPage::body] do not know
     * the field `only_you`.
     *
     * @return non-empty-list<string>
     */
    private static function whatWasSaid(Point $point): array
    {
        return array_map(static fn (string $said): string => GiftWords::quoted([$said]), [$point->beside[0], ...$point->later]);
    }

    /**
     * What a gift is called: its name from the memory, else what the writer called it when nobody made anything up in it. A name that says
     * itself that the thing is free is none.
     *
     * @param  array<string, array{label: string, text: string}>  $written  by language
     * @param  Call  $call
     * @param  non-empty-list<string>  $languages
     * @return array{0: array<string, string>, 1: bool} in all languages of the page, or in none; whether the memory has it
     */
    private static function namesOfGift(Point $point, array $written, array $call, array $languages): array
    {
        $isGood = static fn (string $name, string $language): bool => trim($name) !== '' && ! GiftWords::areInName($name, $language)
            && ! array_any(self::looked($point, ['label' => $name, 'text' => ''], $language, $call), static fn (Problem $problem): bool => $problem->stops() && ! in_array($problem, [Problem::LostNot, Problem::LostIf], true));
        foreach ([$point->topic, array_map(static fn (array $one): string => $one['label'], $written)] as $n => $names) {
            if (! array_all($languages, static fn (string $language): bool => $isGood($names[$language] ?? '', $language) && ($n === 0 || ! GiftWords::isMoreThanAName($names[$language], $language)))) {
                continue;
            }
            $names = array_map(static fn (string $language): string => Said::squeezed(mb_strtoupper(mb_substr($names[$language], 0, 1, 'UTF-8'), 'UTF-8').mb_substr($names[$language], 1, null, 'UTF-8')), array_combine($languages, $languages));
            if (count($names) < 2 || ! self::differ($names[$languages[0]], $languages[0], $names[$languages[1]], $languages[1], $call)) {
                return [$names, $n === 0];
            }
        }

        return [[], false];
    }

    /**
     * What speaks against the words of one language, and what the owner is asked because of them.
     *
     * @param  array{label: string, text: string}|null  $words
     * @param  Call  $call
     * @return list<Problem>
     */
    private static function looked(Point $point, ?array $words, string $language, array $call): array
    {
        $count = static fn (string $text): int => count(Text::tokens($text, $language));
        if ($words === null || trim($words['label']) === '' || $count($words['label']) > self::LABEL || $count($words['text']) > self::TEXT) {
            return [Problem::NotWritten];
        }
        $says = self::says($words);
        $problems = array_filter(PointGate::problems($point->asked($says, $language), $call), static fn (Problem $problem): bool => $problem->stops() || in_array($problem, [Problem::Fits, Problem::MoreSaid, Problem::Maybe], true));
        if (self::namesADay($says, $language)) {
            // "Not on Fridays": a day that no program prints is a part of the rule. It never goes out before the owner looked at it.
            $problems[] = self::printsADay($point) || in_array($point->kind, self::NO_RULES, true) ? Problem::NotWritten : Problem::Fits;
        }
        if ($language === 'en' && self::namesSomebody($says, $point)) {
            $problems[] = Problem::OtherMeaning;
        }

        return array_values(array_unique($problems, SORT_REGULAR));
    }

    /** @param  array{label: string, text: string}  $words */
    private static function says(array $words): string
    {
        return trim("{$words['label']}. {$words['text']}", '. ');
    }

    /** Whether the day of this line is printed by the program, or will be when the owner has tapped it. */
    private static function printsADay(Point $point): bool
    {
        return array_column([$point->value, ...$point->options], 'date') !== [] || in_array(Problem::TwoDays, $point->asks, true);
    }

    /**
     * @param  array<string, array{label: string, text: string}>  $words
     * @param  non-empty-list<string>  $languages
     * @param  array<string, Draft>  $lines
     */
    private static function fitsAPage(Point $point, array $words, array $languages, array $lines): bool
    {
        // A value that the owner still has to tap is checked as if it stood there: "on Thursday" in the words would not go with it.
        return self::isOnPage(self::line($point->value === [] && $point->options !== [] ? $point->with($point->options[0]) : $point, $words, $languages), $lines);
    }

    /**
     * @param  Draft  $line
     * @param  array<string, Draft>  $lines
     */
    private static function isOnPage(array $line, array $lines): bool
    {
        try {
            $price = isset($line['value']['of'], $lines[$line['value']['of']]) ? [self::publicLine($lines[$line['value']['of']])] : [];
            Body::checked(['people' => self::PEOPLE, 'points' => [...$price, self::publicLine($line)]]);
        } catch (Refused) {
            return false;
        }

        return true;
    }

    /**
     * "In the office on Thursday": the day of a page is always the one that the owner tapped, so no words may name one, whatever the
     * line is about. They are read as what they are written for and as what they look like.
     */
    private static function namesADay(string $text, string $language): bool
    {
        return array_any(array_unique([$language, KeyFacts::guessLang($text)]), static fn (string $as): bool => array_any(KeyFacts::read($text, $as), static fn (Fact $fact): bool => in_array($fact->kind, ['weekday', 'month', 'date'], true)));
    }

    /** A name or a brand that nobody said. In a quote of another writing nobody can compare it; the second reader looks at those. */
    private static function namesSomebody(string $text, Point $point): bool
    {
        $known = mb_strtolower(implode(' ', [...array_column($point->proof, 1), $point->beside[0], ...array_values($point->topic)]), 'UTF-8');
        if (preg_match('/\p{Arabic}/u', $known) === 1) {
            return false;
        }
        preg_match_all('/(?<![.!?:]\s)(?<!^)\b\p{Lu}[\p{L}\']+/u', $text, $names);

        return array_any($names[0], static fn (string $name): bool => ! str_contains($known, mb_strtolower($name, 'UTF-8')));
    }

    /**
     * "Website" beside its price says what the price is for, "Start" beside a day that the owner taps, and "Delivery" under "Not
     * included": no model is needed for that. What the writer had there and may not stand ("until the opening", "for at least 20
     * photos") is never lost without a word. The thing has its name from the memory. Without one it is what the writer called it, when
     * nothing in its words was made up.
     *
     * @param  array<string, array{label: string, text: string}>  $words  what was written
     * @param  bool  $isMadeUp  a number, a day or a name in them that nobody said
     * @param  Call  $call
     * @param  non-empty-list<string>  $languages
     * @param  array<string, Draft>  $lines
     * @return Draft|null null: code has no words for it
     */
    private static function byCode(Point $point, array $words, bool $isMadeUp, array $call, array $languages, array $lines): ?array
    {
        $isPrice = $point->kind === 'price';
        $isOut = $point->group === 'not_included';
        $hasDay = array_intersect(array_column([Problem::TwoDays, Problem::Time], 'value'), array_column($point->asks, 'value')) !== [];
        if (! $isOut && (! in_array($point->kind, ['price', 'payment', 'date'], true) || (! $isPrice && $point->value === [] && $point->options === [] && ! $hasDay))) {
            return null;
        }
        $isName = static fn (string $name): bool => trim($name) !== '';
        $names = array_filter(array_intersect_key($point->topic, array_flip($languages)), $isName);
        if (count($names) < count($languages) && ! $isMadeUp) {
            $names = array_filter(array_map(static fn (array $one): string => $one['label'], array_intersect_key($words, array_flip($languages))), $isName);
            // "Website without hosting" beside "الموقع مع الاستضافة": the owner would read only one of them.
            if (count($names) === 2 && self::differ($names[$languages[0]], $languages[0], $names[$languages[1]], $languages[1], $call)) {
                return null;
            }
        }
        // "Not included: no delivery" can be read as both.
        if (count($names) < count($languages) || ($isOut && array_any($names, static fn (string $name, string $language): bool => Said::isNot($name, $language)))) {
            return null;
        }
        $written = array_map(static fn (string $name): array => ['label' => mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8').mb_substr($name, 1, null, 'UTF-8'), 'text' => ''], $names);
        $looks = array_merge(...array_map(static fn (string $language): array => self::looked($point, $written[$language], $language, $call), $languages));
        // What stands beside an "if" is asked about with all that was said, and "not included" says the "not" itself.
        $stops = array_filter($looks, static fn (Problem $problem): bool => $problem->stops() && $problem !== Problem::LostIf && ! ($isOut && $problem === Problem::LostNot));
        if ($stops !== [] || ! self::fitsAPage($point, $written, $languages, $lines)) {
            return null;
        }
        // The writer leaves a day or a payment empty when it says more than the thing and its value.
        $isMore = ! $isPrice || array_intersect(array_column([Problem::MoreSaid, Problem::LostIf], 'value'), array_column($looks, 'value')) !== [] || array_any($words, static fn (array $one): bool => trim($one['label'].$one['text']) !== '');
        $day = ! $isPrice && ! $isOut && $point->value === [] && $point->options === [] ? [Problem::TwoDays] : [];

        return self::line($point->with(asks: [...$day, ...$isMore ? [Problem::MoreSaid] : []]), $written, $languages);
    }

    /**
     * @param  array<string, array{label: string, text: string}>  $words
     * @param  list<string>  $languages
     * @return Draft
     */
    private static function line(Point $point, array $words, array $languages): array
    {
        $of = static fn (string $part): array => array_map(static fn (array $one): string => Said::squeezed($one[$part]), array_intersect_key($words, array_flip($languages)));

        return ['id' => $point->id, 'group' => $point->group, 'who' => $point->who, 'topic' => $point->topicId, 'label' => $of('label'), 'text' => $of('text'), 'value' => $point->value,
            'note' => array_intersect_key($point->note, array_flip($languages)), 'asks' => array_map(static fn (Problem $ask): string => $ask->value, $point->asks), 'options' => $point->options,
            'proof' => $point->proof, 'start_ms' => $point->startMs, 'end_ms' => $point->endMs, 'fact' => $point->factId];
    }

    /**
     * @param  Draft  $line
     * @return array<string, mixed>
     */
    private static function publicLine(array $line): array
    {
        return array_filter(['id' => $line['id'], 'group' => $line['group'], 'topic' => $line['topic'], 'who' => $line['who'], 'label' => $line['label'], 'text' => array_filter($line['text'], static fn (string $text): bool => $text !== ''),
            'value' => $line['value'], 'note' => $line['note']], static fn (mixed $is): bool => $is !== null && $is !== []);
    }

    /**
     * The value in words, for whoever checks the line.
     *
     * @param  Draft  $line
     * @param  array<string, array<string, string>>  $labels
     */
    private static function said(array $line, array $labels): ?string
    {
        $value = $line['value'];
        $parts = [
            isset($value['money'], $value['unit']) ? PageMoney::write($value['money'], $value['unit'], 'en') : null,
            isset($value['percent']) ? $value['percent'].'% of: '.(array_first($labels[$value['of'] ?? ''] ?? []) ?? 'the price') : null,
            isset($value['date']) ? PageDay::write($value['date'], 'en') : null,
            $line['note']['en'] ?? array_first($line['note']),
        ];
        $said = implode(', ', array_filter($parts));

        return $said === '' ? null : $said;
    }

    /** @param  Call  $call */
    private static function whyMissing(Span $quote, array $call): Problem
    {
        $sentence = $quote->sentence()->text();
        $lang = $quote->line->lang();

        return match (true) {
            isset($call['ordered'][$quote->line->ref]) => Problem::Order,
            Said::isMaybe($sentence, $lang) => Problem::Maybe,
            count(DayOnPage::in($quote->line->text, $quote->from, $quote->to, $lang, $call['day'], PointGate::near($call['lines'], $quote->line->ref))) > 0 => Problem::TwoDays,
            default => Problem::Missing,
        };
    }

    private static function overlap(string $one, string $other): bool
    {
        [$one, $other] = [Said::squeezed($one), Said::squeezed($other)];

        return str_contains($one, $other) || str_contains($other, $one);
    }

    /**
     * @param  list<LeftOut>  $all
     * @return list<Row>
     */
    private static function rows(array $all): array
    {
        return array_map(static fn (LeftOut $one): array => $one->toArray(), LeftOut::tidy($all, self::LEFT_OUT));
    }

    /**
     * @param  list<Row>  $rows
     * @return list<LeftOut>
     */
    private static function fromRows(array $rows): array
    {
        return array_map(static fn (array $row): LeftOut => new LeftOut($row['ref'], $row['words'], $row['side'], $row['start_ms'], Problem::from($row['why']), $row['fact']), $rows);
    }
}
