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
 * doubt stays with one more question to the owner, and stands on no page before the tap (body).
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

    /** Questions that ask "is it agreed?" already: nobody is asked the same thing twice about one line. */
    private const ASKS_THE_SAME = [Problem::Agreed, Problem::Fits, Problem::OneSide, Problem::Maybe];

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
        // A percent is counted from the line of its price, so the prices come first.
        $byPrice = [...array_filter($points->points, static fn (Point $point): bool => ! isset($point->value['of'])), ...array_filter($points->points, static fn (Point $point): bool => isset($point->value['of']))];
        foreach ($byPrice as $point) {
            $line = self::made($point, $written[$point->id] ?? [], $call, $languages, $lines);
            if (is_array($line)) {
                $lines[$point->id] = $line;
            } else {
                $first = $point->proof[0];
                $leftOut[] = new LeftOut($first[0], $first[1], $call['lines'][$first[0]]['side'], $point->startMs, $line, $point->factId);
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
            // Not that code doubts the words: whoever looks at them a second time looks with their own eyes.
            'open' => array_values(array_map(static fn (string $ask): string => Problem::from($ask)->words()['en'], array_filter($line['asks'], static fn (string $ask): bool => $ask !== Problem::Fits->value))),
            'choices' => array_values(array_filter(array_map(static fn (array $value): ?string => self::said(['value' => $value, 'note' => []] + $line, $labels), $line['options']))),
        ], $lines);
    }

    /**
     * What the second reader calls wrong goes. What it is not sure of, or did not look at, is a question to the owner. What it
     * misses goes to the owner's list and never onto the page by itself, and only when its words really stand in the call.
     *
     * @param  array{lines: list<Draft>, left_out: list<Row>}  $draft
     * @param  Verdict  $verdict
     * @param  list<Line>  $lines
     * @param  Call  $call
     * @return array{lines: list<Draft>, left_out: list<Row>}
     */
    public static function checked(array $draft, array $verdict, array $lines, array $call): array
    {
        $stays = array_filter($draft['lines'], static fn (array $line): bool => ! in_array($line['id'], $verdict['wrong'] ?? [], true));
        // Half of a price that is gone is half of nothing.
        $stays = array_filter($stays, static fn (array $line): bool => ! isset($line['value']['of']) || in_array($line['value']['of'], array_column($stays, 'id'), true));
        $out = array_map(static fn (array $line): LeftOut => new LeftOut($line['proof'][0][0], $line['proof'][0][1], $call['lines'][$line['proof'][0][0]]['side'], $line['start_ms'], Problem::OtherMeaning, $line['fact']), array_values(array_diff_key($draft['lines'], $stays)));
        $isAsked = static fn (array $line): bool => array_intersect(array_column(self::ASKS_THE_SAME, 'value'), $line['asks']) !== [];
        $asked = array_map(static fn (array $line): array => ($verdict['same'][$line['id']] ?? false) || $isAsked($line) ? $line : [...$line, 'asks' => [...$line['asks'], Problem::Agreed->value]], array_values($stays));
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

        return ['lines' => $asked, 'left_out' => self::rows([...self::fromRows($draft['left_out']), ...$out])];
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
        $looks = array_combine($languages, array_map(static fn (string $language): array => self::looked($point, $words[$language] ?? null, $language, $call), $languages));
        $why = array_find(array_merge(...array_values($looks)), static fn (Problem $problem): bool => $problem->stops());
        if ($why === null && count($languages) === 2 && TwoLanguages::differ(self::says($words[$languages[0]]), $languages[0], self::says($words[$languages[1]]), $languages[1]) !== []) {
            $why = Problem::Languages;
        }
        $fits = static fn (array $languages): bool => self::fitsAPage($point, array_intersect_key($words, array_flip($languages)), $languages, $lines);
        if ($why === null && $fits($languages)) {
            return self::line($point->with(asks: array_values(array_unique(array_merge(...array_values($looks)), SORT_REGULAR))), $words, $languages);
        }
        $byCode = self::byCode($point, $words, $call, $languages, $lines);
        if ($byCode !== null) {
            return $byCode;
        }
        // Somebody whom nobody named stands in the words: then the same can stand in the other language, and nobody can see it there.
        if (in_array(Problem::OtherMeaning, array_merge(...array_values($looks)), true)) {
            return Problem::OtherMeaning;
        }
        $level = static fn (array $problems): int => max([0, ...array_map(static fn (Problem $problem): int => match (true) {
            ! $problem->stops() => 0,
            $problem->isDoubt() => 1,
            default => 2,
        }, $problems)]);
        $best = min(array_map($level, $looks));
        $kept = $best === 2 ? [] : array_values(array_filter($languages, static fn (string $language): bool => $level($looks[$language]) === $best));
        // The owner reads their own language first. What the other one says beside it nobody would see.
        $kept = count($kept) === 2 && TwoLanguages::differ(self::says($words[$kept[0]]), $kept[0], self::says($words[$kept[1]]), $kept[1]) !== [] ? [$kept[0]] : $kept;
        if ($kept === [] || ! $fits($kept)) {
            return $why ?? Problem::NotWritten;
        }
        $asks = array_filter(array_merge(...array_map(static fn (string $language): array => $looks[$language], $kept)), static fn (Problem $problem): bool => ! $problem->stops());

        return self::line($point->with(asks: [...array_values($asks), Problem::Fits]), $words, $kept);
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
            $problems[] = self::printsADay($point) || in_array($point->kind, ['price', 'payment', 'date', 'promise'], true) ? Problem::NotWritten : Problem::Fits;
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
        try {
            $price = isset($point->value['of'], $lines[$point->value['of']]) ? [self::publicLine($lines[$point->value['of']])] : [];
            // A value that the owner still has to tap is checked as if it stood there: "on Thursday" in the words would not go with it.
            $filled = $point->value === [] && $point->options !== [] ? $point->with($point->options[0]) : $point;
            Body::checked(['people' => self::PEOPLE, 'points' => [...$price, self::publicLine(self::line($filled, $words, $languages))]]);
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
     * "Website" beside its price says what the price is for, and "Start" beside a day that the owner taps: no model is needed for
     * that. What the writer had there and may not stand ("until the opening", "for at least 20 photos") is never lost without a word.
     *
     * @param  array<string, array{label: string, text: string}>  $words  what was written
     * @param  Call  $call
     * @param  non-empty-list<string>  $languages
     * @param  array<string, Draft>  $lines
     * @return Draft|null null: code has no words for it
     */
    private static function byCode(Point $point, array $words, array $call, array $languages, array $lines): ?array
    {
        $names = array_filter(array_intersect_key($point->topic, array_flip($languages)), static fn (string $name): bool => trim($name) !== '');
        $isPrice = $point->kind === 'price';
        $hasDay = array_intersect(array_column([Problem::TwoDays, Problem::Time], 'value'), array_column($point->asks, 'value')) !== [];
        if (! in_array($point->kind, ['price', 'payment', 'date'], true) || count($names) < count($languages) || (! $isPrice && $point->value === [] && $point->options === [] && ! $hasDay)) {
            return null;
        }
        $written = array_map(static fn (string $name): array => ['label' => mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8').mb_substr($name, 1, null, 'UTF-8'), 'text' => ''], $names);
        $looks = array_merge(...array_map(static fn (string $language): array => self::looked($point, $written[$language], $language, $call), $languages));
        // A day or a part of a price with an "if" is asked about with all that was said beside it. A price with one stays out.
        $stops = array_filter($looks, static fn (Problem $problem): bool => $problem->stops() && ($isPrice || $problem !== Problem::LostIf));
        if ($stops !== [] || ! self::fitsAPage($point, $written, $languages, $lines)) {
            return null;
        }
        // The writer leaves a day or a payment empty when it says more than the thing and its value.
        $isMore = ! $isPrice || in_array(Problem::MoreSaid, $looks, true) || array_any($words, static fn (array $one): bool => trim($one['label'].$one['text']) !== '');
        $day = ! $isPrice && $point->value === [] && $point->options === [] ? [Problem::TwoDays] : [];

        return self::line($point->with(asks: [...$day, ...$isMore ? [Problem::MoreSaid] : []]), $written, $languages);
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
