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
 * from the point, never from what was written. A line that does not pass is left out with its reason, never repaired.
 *
 * Nothing in here knows a model, a clock or the database.
 *
 * @phpstan-import-type Value from Point
 * @phpstan-import-type Call from PointGate
 * @phpstan-import-type Sent from PageWriter
 * @phpstan-import-type Shown from SecondReader
 * @phpstan-import-type Verdict from SecondReader
 *
 * @phpstan-type Row array{ref: string, words: string, side: string|null, start_ms: int, why: string, fact: string|null}
 * @phpstan-type Draft array{id: string, group: string, who: string|null, topic: string|null, label: array<string, string>, text: array<string, string>, value: Value, note: array<string, string>, asks: list<string>, options: list<Value>, proof: non-empty-list<array{0: string, 1: string}>, start_ms: int, end_ms: int, fact: string|null}
 */
final class PageLines
{
    /** The two of a call. A page names them by these ids. */
    public const PEOPLE = [['id' => 'me'], ['id' => 'them']];

    /** A label of four words and a text of fourteen are asked for; Arabic and Urdu need a few more. */
    private const LABEL = 7;

    private const TEXT = 22;

    /** The owner looks through no longer list. */
    private const LEFT_OUT = 30;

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
            $prints = array_keys(array_filter(['a price' => array_column($all, 'money') !== [], 'a percent' => array_column($all, 'percent') !== [], 'a day' => array_column($all, 'date') !== [], 'how often it is paid, and the tax' => $point->note !== []]));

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
        // A percent is counted from the line of its price, so the prices come first.
        $byPrice = [...array_filter($points->points, static fn (Point $point): bool => ! isset($point->value['of'])), ...array_filter($points->points, static fn (Point $point): bool => isset($point->value['of']))];
        foreach ($byPrice as $point) {
            $why = self::whyNot($point, $written[$point->id] ?? [], $call, $languages, $lines);
            $words = $written[$point->id] ?? [];
            if ($why !== null && self::byCode($point, $languages) !== []) {
                // "Website" beside its price says what the price is for, and no model is needed for that. What the writer had there
                // and may not stand ("until the opening", "for at least 20 photos") is never lost without a word.
                $isShorter = array_any($words, static fn (array $one): bool => trim($one['label'].$one['text']) !== '');
                $point = $isShorter ? $point->with(asks: [Problem::MoreSaid]) : $point;
                $words = self::byCode($point, $languages);
                $why = self::whyNot($point, $words, $call, $languages, $lines);
            }
            if ($why === null) {
                $lines[$point->id] = self::line($point, $words, $languages);
            } else {
                $first = $point->proof[0];
                $leftOut[] = new LeftOut($first[0], $first[1], $call['lines'][$first[0]]['side'], $point->startMs, $why, $point->factId);
            }
        }
        $inOrder = array_values(array_filter(array_map(static fn (Point $point): ?array => $lines[$point->id] ?? null, $points->points)));

        return ['lines' => $inOrder, 'left_out' => self::rows($leftOut)];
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

        return array_map(static fn (array $line): array => [
            'id' => $line['id'], 'group' => $line['group'], 'who' => $line['who'],
            'words' => array_combine(array_keys($line['label']), array_map(static fn (string $label, string $text): string => trim("{$label}: {$text}", ': '), array_values($line['label']), array_values($line['text']))),
            'value' => self::said($line, $labels), 'quotes' => array_column($line['proof'], 1),
        ], $lines);
    }

    /**
     * Only what the second reader said "same" to stays. What it misses goes to the owner's list and never onto the page by itself,
     * and only when its words really stand in the call.
     *
     * @param  array{lines: list<Draft>, left_out: list<Row>}  $draft
     * @param  Verdict  $verdict
     * @param  list<Line>  $lines
     * @param  Call  $call
     * @return array{lines: list<Draft>, left_out: list<Row>}
     */
    public static function checked(array $draft, array $verdict, array $lines, array $call): array
    {
        $stays = array_filter($draft['lines'], static fn (array $line): bool => $verdict['same'][$line['id']] ?? false);
        // Half of a price that is gone is half of nothing.
        $stays = array_filter($stays, static fn (array $line): bool => ! isset($line['value']['of']) || in_array($line['value']['of'], array_column($stays, 'id'), true));
        $out = array_map(static fn (array $line): LeftOut => new LeftOut($line['proof'][0][0], $line['proof'][0][1], $call['lines'][$line['proof'][0][0]]['side'], $line['start_ms'], Problem::OtherMeaning, $line['fact']), array_values(array_diff_key($draft['lines'], $stays)));
        $byRef = [];
        foreach ($lines as $line) {
            $byRef[$line->ref] = $line;
        }
        $there = [...array_merge(...array_column($draft['lines'], 'proof') ?: [[]]), ...array_map(static fn (array $row): array => [$row['ref'], $row['words']], $draft['left_out'])];
        foreach ($verdict['missing'] as $one) {
            $line = $byRef[$one['line']] ?? null;
            $quote = $line === null ? null : QuoteGate::find($line, $one['quote']);
            if ($line === null || ! $quote instanceof Span || array_any($there, static fn (array $known): bool => $known[0] === $line->ref && self::overlap($known[1], $quote->text()))) {
                continue;
            }
            $out[] = new LeftOut($line->ref, $quote->text(), $line->side, (int) $line->startMs, self::whyMissing($quote, $call));
        }

        return ['lines' => array_values($stays), 'left_out' => self::rows([...self::fromRows($draft['left_out']), ...$out])];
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
                $line['options'] = array_map(static fn (array $value): array => self::renamed($value, $ids), $line['options']);
                $seen = json_encode(array_diff_key($line, ['id' => 0, 'fact' => 0, 'start_ms' => 0, 'end_ms' => 0]), JSON_THROW_ON_ERROR);
                $id = 'l'.substr(hash('sha256', $seen), 0, 16);
                $same = count(array_filter($ids, static fn (string $other): bool => str_starts_with($other, $id))); // the very same line twice
                $ids[$line['id']] = $id.($same === 0 ? '' : "-{$same}");
                $lines[$n] = [...$line, 'id' => $ids[$line['id']]];
            }
        }

        return [...$draft, 'lines' => $lines];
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
     * The page as Body wants it: the lines the owner looked at, and of those only what he need not be asked about any more.
     *
     * @param  list<Draft>  $lines
     * @param  list<string>  $lookedAt  their ids
     * @return array{people: list<array{id: string}>, points: list<array<string, mixed>>}
     */
    public static function body(array $lines, array $lookedAt): array
    {
        $ready = array_filter($lines, static fn (array $line): bool => in_array($line['id'], $lookedAt, true) && $line['asks'] === []);

        return ['people' => self::PEOPLE, 'points' => array_map(self::publicLine(...), array_values($ready))];
    }

    /**
     * @param  array<string, array{label: string, text: string}>  $words  by language
     * @param  Call  $call
     * @param  non-empty-list<string>  $languages
     * @param  array<string, Draft>  $lines  those that passed, by id
     */
    private static function whyNot(Point $point, array $words, array $call, array $languages, array $lines): ?Problem
    {
        $says = [];
        foreach ($languages as $language) {
            $one = $words[$language] ?? null;
            $count = static fn (string $text): int => count(Text::tokens($text, $language));
            if ($one === null || trim($one['label']) === '' || $count($one['label']) > self::LABEL || $count($one['text']) > self::TEXT) {
                return Problem::NotWritten;
            }
            $says[$language] = trim("{$one['label']}. {$one['text']}", '. ');
            $problems = PointGate::problems($point->asked($says[$language], $language), $call);
            $stop = array_find($problems, static fn (Problem $problem): bool => $problem->stops());
            if ($stop !== null) {
                return $stop;
            }
            if (self::namesADay($says[$language], $language)) {
                return Problem::NotWritten;
            }
            // Beside a value the owner is asked. Without one only the words can say that it was maybe.
            if ($point->value === [] && $point->options === [] && in_array(Problem::Maybe, $problems, true)) {
                return Problem::OtherMeaning;
            }
        }
        if (count($says) === 2 && TwoLanguages::differ($says[$languages[0]], $languages[0], $says[$languages[1]], $languages[1]) !== []) {
            return Problem::Languages;
        }
        if (isset($says['en']) && self::namesSomebody($says['en'], $point)) {
            return Problem::OtherMeaning;
        }
        if (isset($point->value['of']) && ! isset($lines[$point->value['of']])) {
            return Problem::Unsure;
        }
        try {
            $price = isset($point->value['of']) ? [self::publicLine($lines[$point->value['of']])] : [];
            // A value that the owner still has to tap is checked as if it stood there: "on Thursday" in the words would not go with it.
            $filled = $point->value === [] && $point->options !== [] ? $point->with($point->options[0]) : $point;
            Body::checked(['people' => self::PEOPLE, 'points' => [...$price, self::publicLine(self::line($filled, $words, $languages))]]);
        } catch (Refused) {
            return Problem::NotWritten;
        }

        return null;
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
     * @param  non-empty-list<string>  $languages
     * @return array<string, array{label: string, text: string}> empty: code has no words for it
     */
    private static function byCode(Point $point, array $languages): array
    {
        $names = array_filter(array_intersect_key($point->topic, array_flip($languages)), static fn (string $name): bool => trim($name) !== '');

        return $point->kind !== 'price' || count($names) < count($languages) ? [] : array_map(static fn (string $name): array => ['label' => mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8').mb_substr($name, 1, null, 'UTF-8'), 'text' => ''], $names);
    }

    /**
     * @param  array<string, array{label: string, text: string}>  $words
     * @param  non-empty-list<string>  $languages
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
