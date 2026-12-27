<?php

declare(strict_types=1);

namespace App\Services\Madad\Voice;

use App\Services\Madad\Agreed\NotClear;
use App\Services\Madad\Agreed\PageChanges;
use App\Services\Madad\Agreed\PageFields;
use App\Services\Madad\Agreed\PageMarks;
use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\Facts\Answers;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Lists;
use App\Services\Madad\SaidDay;
use App\Stt\WordAlign;

/**
 * From a spoken message to a list of changes that its speaker checks (docs/MADAD_API.md, AG-08b). The model only points at a line
 * and at words; everything else is decided here, from the words of both ears. A change that is in no doubt goes into the list. In
 * doubt it is one question (Ask), and what is neither stands under "What Madad left out". Every change goes through the door for
 * typed ones (PageFields), so the same checks stand behind it, and only Send sends it.
 *
 * It is counted anew for each step from the message and the answers so far, and nothing of it is saved. The same message with the
 * same answers always gives the same.
 *
 * @phpstan-import-type Point from Heard
 * @phpstan-import-type Choice from Ask
 *
 * @phpstan-type Wish array{id: string, line: string, places: list<Span>, about: Span|null, do: string, why: string, needs: list<int>, hangs: bool, group: string, who: string}
 */
final class SaidChanges
{
    /** A line that shall go is no value: this stands for it among the typed fields. */
    public const OUT = 'out';

    /** The same for a line that he changed before he spoke and that shall stay as the page has it. */
    public const BACK = 'back';

    /** He pressed "Leave it as it is". */
    public const STAYS = [];

    /** @var list<Ask> what is asked, in the order he said it; empty: the list is ready to be sent */
    public array $asks = [];

    /** @var list<string> pieces of what he said that are in no change and in no question */
    public array $left = [];

    /** He only asked something: his words, for the page's own question to its owner. */
    public string $question = '';

    /** @var array<int, string> points that are in the list, with the id of their change (empty: an offered answer) */
    private array $done = [];

    /** @var array<int, true> points that are in no list */
    private array $gone = [];

    private readonly BothEars $ears;

    /** @var array<int, Wish> */
    private readonly array $wishes;

    /**
     * @param  array<string, array<string, string>>  $answers  by the id of the question: what he chose or wrote, or STAYS
     * @param  string  $reader  the id of the person who spoke
     */
    private function __construct(public PageChanges $list, private readonly Heard $heard, private readonly array $answers, private readonly string $reader, private readonly string $lang, private readonly string $today)
    {
        $this->ears = new BothEars($heard);
        $had = $list;
        $this->wishes = $wishes = $this->wishes();
        $free = $this->free($wishes);
        do {
            $before = count($this->done) + count($this->gone);
            foreach ($wishes as $n => $wish) {
                $isOpen = array_any($this->asks, static fn (Ask $ask): bool => $ask->id === $wish['id']);
                if (isset($this->done[$n]) || isset($this->gone[$n]) || $isOpen) {
                    continue;
                }
                if (array_any($wish['needs'], fn (int $need): bool => isset($this->gone[$need]) || ! isset($wishes[$need]) || $need === $n)) {
                    $this->leave($n, $wish); // nobody asks for a lower price without the later day it was for
                } elseif (array_all($wish['needs'], fn (int $need): bool => isset($this->done[$need]))) {
                    $this->take($n, $wish, $free);
                }
            }
        } while (count($this->done) + count($this->gone) > $before);
        foreach (array_keys($wishes) as $n) {
            if ($this->asks === [] && ! isset($this->done[$n]) && ! isset($this->gone[$n])) {
                $this->leave($n, $wishes[$n]); // two that wait for each other
            }
        }
        $this->restOf($wishes, $free, $this->asks === [] && $this->list->isSame($had));
    }

    /**
     * @param  PageChanges  $list  what he collected before he spoke
     * @param  array<string, array<string, string>>  $answers
     * @param  string  $today  the day where he is
     */
    public static function of(PageChanges $list, Heard $heard, array $answers, string $reader, string $lang, string $today): self
    {
        return new self($list, $heard, $answers, $reader, $lang, $today);
    }

    /** The open question [$id]; null when it is answered or never was one. */
    public function ask(string $id): ?Ask
    {
        return array_find($this->asks, static fn (Ask $ask): bool => $ask->id === $id);
    }

    /**
     * The points with their places in his words; those for one line together. A point at words he did not say is none.
     *
     * @return array<int, Wish>
     */
    private function wishes(): array
    {
        $wishes = $same = [];
        foreach ($this->heard->points as $n => $point) {
            $place = $this->ears->find($point['words']);
            $isThere = $point['do'] === 'add' ? in_array($point['group'], PageFields::GROUPS, true) : PageFields::line($this->list->page, $point['line']) !== null;
            if ($place === null || ! $isThere) {
                continue;
            }
            $first = $point['do'] === 'add' ? null : $same[$point['line']] ?? null;
            if ($first !== null && $wishes[$first]['do'] === $point['do']) {
                $wishes[$first]['places'][] = $place;
                $wishes[$first]['needs'] = array_values(array_diff(array_unique([...$wishes[$first]['needs'], ...$point['needs']]), [$first, $n]));
                $wishes[$n] = [...$wishes[$first], 'id' => $wishes[$first]['id'], 'places' => []];

                continue;
            }
            $same[$point['line']] ??= $n;
            $wishes[$n] = ['id' => 'p'.$n, 'line' => $point['line'], 'places' => [$place], 'about' => $this->ears->find($point['about']), 'do' => $point['do'], 'why' => $point['why'],
                'needs' => $point['needs'], 'group' => $point['group'], 'who' => $point['who']];
        }
        // What was laid together is one: whoever needs the second needs the first.
        $first = [];
        foreach ($wishes as $n => $wish) {
            $first[$n] = $wish['places'] === [] ? (int) substr($wish['id'], 1) : $n;
        }
        $wishes = array_filter($wishes, static fn (array $wish): bool => $wish['places'] !== []);

        $wishes = array_map(static fn (array $wish): array => [...$wish, 'needs' => array_values(array_unique(array_map(static fn (int $need): int => $first[$need] ?? -1, $wish['needs'])))], $wishes);
        $needed = array_merge(...array_column($wishes, 'needs'));

        foreach ($wishes as $n => $wish) {
            // "If you go live on Monday, I pay 5,500": the "if" is kept as what the one hangs on.
            $wishes[$n]['hangs'] = $wish['needs'] !== [] || in_array($n, $needed, true);
        }

        return $wishes;
    }

    /**
     * What he said and no point holds: an amount, a percent, a day or an hour that does not stand on the page.
     *
     * @param  array<int, Wish>  $wishes
     * @return list<Fact>
     */
    private function free(array $wishes): array
    {
        $claimed = [...array_merge(...array_column($wishes, 'places')), ...array_filter(array_column($wishes, 'about'))];
        $values = array_map(static fn (array $line): array => $line['value'] ?? [], $this->list->page->body()['points']);
        $numbers = array_merge(array_column($values, 'percent'), array_map(static fn (array $value): float|int => $value['money'] / 10 ** PageMoney::places($value['unit']), array_filter($values, static fn (array $value): bool => isset($value['money'], $value['unit']))));
        $days = array_column($values, 'date');

        return array_values(array_filter($this->ears->line->facts(), function (Fact $fact) use ($claimed, $numbers, $days): bool {
            if ($fact->weak || ! in_array($fact->kind, ['amount', 'number', 'percent', 'time', ...SaidValue::kinds('date')], true) || array_any($claimed, static fn (Span $place): bool => $place->touches($fact->start, $fact->end))) {
                return false;
            }
            if (in_array($fact->kind, ['amount', 'number', 'percent'], true)) {
                return ! array_any($numbers, static fn (float|int $number): bool => (float) $number === (float) $fact->value);
            }

            $day = SaidDay::when($fact->text, $this->ears->line->lang(), $this->today, null);

            return $fact->kind === 'time' || $day->kind() !== 'day' || ! in_array($day->days()[0][0], $days, true);
        }));
    }

    /**
     * @param  Wish  $wish
     * @param  list<Fact>  $free
     */
    private function take(int $n, array $wish, array $free): void
    {
        $here = $wish['places'][0];
        $line = $wish['do'] === 'add' ? null : PageFields::line($this->list->page, $wish['line']);
        if (array_any($wish['places'], $this->ears->isOrder(...)) || (($line === null || isset(PageFields::of($line, $this->lang)['text'])) && array_any($wish['places'], self::isAYes(...)))) {
            $this->leave($n, $wish);

            return;
        }
        if (array_any($wish['places'], $this->ears->isAsked(...))) {
            // "Can we do Tuesday?" is for the owner to answer.
            $this->question = $this->question === '' ? $here->sentence(PHP_INT_MAX)->text() : $this->question;
            $this->gone[$n] = true;

            return;
        }
        $answer = $this->answers[$wish['id']] ?? null;
        if ($answer === self::STAYS) {
            $this->gone[$n] = true;

            return;
        }
        [$about, $isSure, $typed, $fields] = match ($wish['do']) {
            'remove' => [self::OUT, false, [[self::OUT => '1']], []],
            'add' => $this->newLine($wish, $free),
            default => $this->change($wish, $free),
        };
        $around = array_map(fn (Span $place): PlainWords => $this->around($place, $wish, $line['value'] ?? []), $wish['places']);
        $isPlain = array_all($around, static fn (PlainWords $words): bool => $words->isPlain);
        $odd = array_map(static fn (PlainWords $words): string => $words->odd?->text() ?? '', $around);
        foreach ($wish['places'] as $place) {
            $if = $this->ears->ifBehind($place);
            if ($if !== null && $this->beside($if) === []) {
                $isPlain = false;
                $odd[] = $if->text();
            }
        }
        // In the words of a line a "not" can be all he wants, and it is asked about.
        $isValue = $line !== null && ! isset(PageFields::of($line, $this->lang)['text']);
        $isSure = $isSure && $isPlain && ! array_any($wish['places'], fn (Span $place): bool => $this->ears->isOpen($place, $wish['hangs'], $isValue));
        if ($about === 'now') {
            $had = $this->list->ofLine((string) $line['id']);
            $isSaid = ! array_any($wish['places'], fn (Span $place): bool => $this->ears->isOpen($place) || $this->ears->doubtsAt($place->sentence(PHP_INT_MAX)) !== []);
            $isNeeded = $had !== null && array_any($this->list->changes, static fn (array $change): bool => in_array($had['id'], $change['only_if'] ?? [], true));
            if ($isSaid && ($had === null || ($isPlain && ! $isNeeded))) {
                $this->list = $had === null ? $this->list : PageFields::dropped($this->list, $had['id']);
                $this->done[$n] = ''; // it says so already
                $this->show($odd);

                return;
            }
            $typed = $had === null ? [] : [[self::BACK => '1']];
        } elseif (array_any($around, static fn (PlainWords $words): bool => $words->isMove) && (isset($fields['money']) || isset($fields['percent']))) {
            // "3,000 less" is no price, and counting is for him.
            [$typed, $fields] = [[], $line === null ? [...$fields, 'money' => ''] : PageFields::of($line, $this->lang)];
        }
        $note = null;
        if ($answer !== null || ($isSure && count($typed) === 1)) {
            try {
                [$this->list, $this->done[$n]] = $this->put($wish, $answer ?? $typed[0]);
                $this->show($odd);

                return;
            } catch (NotClear $notClear) {
                $note = $answer === null ? null : $notClear->note;
            }
        }
        $choices = $this->choices($wish, $typed);
        if ($choices === [] && $fields === []) {
            $this->leave($n, $wish);

            return;
        }
        $this->asks[] = new Ask($wish['id'], $about === 'now' ? 'value' : $about, $wish['line'], $here->sentence(PHP_INT_MAX)->text(), $choices, $answer === null ? $fields : [...$fields, ...array_intersect_key($answer, $fields)], $note);
    }

    /**
     * Another value for a line that has one, or other words for a line that has none.
     *
     * @param  Wish  $wish
     * @param  list<Fact>  $free
     * @return array{0: 'now'|'value'|'words', 1: bool, 2: list<array<string, string>>, 3: array<string, string>} what is asked (now: it says so already), whether it is sure, the readings, and the fields to write it
     */
    private function change(array $wish, array $free): array
    {
        $line = PageFields::line($this->list->page, $wish['line']) ?? [];
        $fields = PageFields::of($line, $this->lang);
        if ($fields === []) {
            return ['value', false, [], []];
        }
        if (isset($fields['text'])) {
            return ['words', $this->isSame($wish), array_map(static fn (string $text): array => ['text' => $text], $this->texts($wish['places'][0])), ['text' => $wish['places'][0]->text()]];
        }
        $now = $line['value'] ?? [];
        $read = [];
        $isSure = true;
        $isNow = false;
        foreach (array_keys($fields) as $part) {
            $value = SaidValue::read($part, $this->ears, $wish['places'], $free, $now, $this->today, isset($fields['money']));
            $isSure = $isSure && ! $value->isOther && ($value->readings === [] || $value->isSure);
            $isNow = $isNow || $value->isNow;
            $read += $value->readings === [] ? [] : [$part => $value->readings];
            $fields[$part] = $value->isSure ? $value->readings[0] ?? $fields[$part] : $fields[$part];
        }
        // An amount for a line that is a part of the price in percent: the page takes none there, so he is told.
        foreach (SaidValue::factsIn($this->ears, $wish['places'], isset($fields['money']) ? [] : ['amount']) as $fact) {
            $this->left[] = (new Span($this->ears->line, $fact->start, $fact->end))->sentence(PHP_INT_MAX)->text();
            $isSure = false;
        }
        if (isset($read['money'], $read['percent'])) {
            return ['value', false, [], $fields]; // "40 percent, 2,500": he says which
        }
        $readings = [[]];
        foreach ($read as $part => $values) {
            $readings = array_merge(...array_map(static fn (array $one): array => array_map(static fn (string $value): array => [...$one, $part => $value], $values), $readings));
        }

        return [$read === [] && $isNow ? 'now' : 'value', $isSure && $read !== [], $read === [] || count($readings) > 2 ? [] : $readings, $fields];
    }

    /**
     * A line that is not on the page yet. Its words are his own. Who does it is only somebody whom both ears heard by name.
     *
     * @param  Wish  $wish
     * @param  list<Fact>  $free
     * @return array{0: 'value'|'words'|'who', 1: bool, 2: list<array<string, string>>, 3: array<string, string>}
     */
    private function newLine(array $wish, array $free): array
    {
        $here = $wish['places'][0];
        $isPrice = $wish['group'] === 'price_dates';
        $values = SaidValue::factsIn($this->ears, [$here], ['amount', 'percent', 'time', ...SaidValue::kinds('date')]);
        // The page keeps a value beside the words and never in them (PageSays).
        $label = $isPrice || $values !== [] ? $wish['about'] : $here;
        $unit = $this->unit($here);
        $typed = ['group' => $wish['group'], 'text' => $label?->text() ?? ''];
        $isSure = $label !== null && $this->ears->isSame($label) && $this->ears->doubtsAt($here) === [];
        $readings = [];
        foreach (['money', 'date', 'time'] as $part) {
            $value = SaidValue::read($part, $this->ears, [$here], $free, $unit === null ? [] : ['unit' => $unit], $this->today, $isPrice);
            if ($part === 'money' && $value->readings !== [] && $unit === null) {
                return ['value', false, [], [...$typed, 'money' => $value->readings[0], 'unit' => '', 'date' => '']];
            }
            // A bare number in a task is a number of its words: "sends 3 designs".
            if ($value->readings !== [] && ($isPrice || $part !== 'money' || SaidValue::factsIn($this->ears, [$here], ['amount']) !== [])) {
                $isSure = $isSure && $value->isSure;
                $readings[$part] = $value->readings;
                $typed += $part === 'money' ? ['unit' => (string) $unit] : [];
            }
        }
        $fields = [...$typed, ...array_map(static fn (array $values): string => $values[0], $readings), ...($isPrice ? ['money' => $readings['money'][0] ?? '', 'unit' => (string) $unit, 'date' => $readings['date'][0] ?? ''] : [])];
        if ($label === null || ($isPrice && $readings === [])) {
            return ['value', false, [], [...$fields, 'text' => $label?->text() ?? $here->text(), ...($wish['group'] === 'tasks' ? ['who' => ''] : [])]];
        }
        $all = [$typed];
        foreach ($readings as $part => $values) {
            $all = array_merge(...array_map(static fn (array $one): array => array_map(static fn (string $value): array => [...$one, $part => $value], $values), $all));
        }
        if ($wish['group'] === 'tasks') {
            $who = $this->isNamed($wish['who'], $here) ? $wish['who'] : null;
            if ($who === null) {
                $people = array_column($this->list->page->body()['people'] ?? [], 'id');

                return ['who', false, count($all) === 1 && count($people) === 2 && $isSure ? array_map(static fn (string $id): array => [...$all[0], 'who' => $id], $people) : [], [...$fields, 'who' => '']];
            }
            $all = array_map(static fn (array $one): array => [...$one, 'who' => $who], $all);
            $fields['who'] = $who;
        }
        if (! $this->ears->isSame($label) && count($all) === 1 && $this->ears->doubtsAt($here) === []) {
            return ['words', false, array_map(static fn (string $text): array => [...$all[0], 'text' => $text], $this->texts($label)), $fields];
        }

        return [$isPrice ? 'value' : 'words', $isSure, count($all) > 2 ? [] : $all, $fields];
    }

    /**
     * The words at [$here], as each of the two heard them.
     *
     * @return list<string>
     */
    private function texts(Span $here): array
    {
        $texts = array_map(static fn (string $text): string => mb_trim($text, " \t\n,.;:،؛۔", 'UTF-8'), [$here->text(), $this->ears->across($here)]);

        return array_values(array_unique(array_filter($texts, static fn (string $text): bool => $text !== '')));
    }

    /** @param  Wish  $wish */
    private function isSame(array $wish): bool
    {
        return count($wish['places']) === 1 && $this->ears->isSame($wish['places'][0]);
    }

    /** The coin of the page that he means at [$here]: the one he names, or the only one there is; null: nobody can tell. */
    private function unit(Span $here): ?string
    {
        $named = array_unique(array_filter(array_map(static fn (Fact $fact): ?string => $fact->unit, SaidValue::factsIn($this->ears, [$here], ['amount']))));
        $units = array_values(array_unique(array_filter(array_map(static fn (array $line): string => $line['value']['unit'] ?? '', $this->list->page->body()['points']))));
        $fits = array_values(array_filter($units, static fn (string $unit): bool => $named === [] || array_all($named, static fn (string $name): bool => Lists::all()->sameMoney($name, $unit))));

        return count($fits) === 1 ? $fits[0] : null;
    }

    /** Whether both ears heard a name of the person [$id] in the sentence of [$here]. */
    private function isNamed(string $id, Span $here): bool
    {
        $names = array_values(array_find($this->list->page->body()['people'] ?? [], static fn (array $one): bool => $one['id'] === $id)['name'] ?? []);
        $keys = array_map(WordAlign::key(...), array_merge(...array_map(WordAlign::tokens(...), $names)));
        $has = static fn (string $text): bool => array_intersect(array_map(WordAlign::key(...), WordAlign::tokens($text)), $keys) !== [];
        $sentence = $here->sentence(PHP_INT_MAX);

        return $has($sentence->text()) && $has($this->ears->across($sentence));
    }

    /** "Tell him I said yes" is no line of a page: a yes is only the button. */
    private static function isAYes(Span $here): bool
    {
        $lang = $here->line->lang();
        $sentence = $here->sentence(PHP_INT_MAX)->text();

        return Answers::yes($sentence, $lang) !== [] || Answers::seals($sentence, $lang) !== [];
    }

    /**
     * @param  Wish  $wish
     * @param  array<string, string>  $typed
     * @return array{0: PageChanges, 1: string} the list, and the id of the change in it
     *
     * @throws NotClear
     */
    private function put(array $wish, array $typed): array
    {
        $base = ['why' => $wish['why'], 'only_if' => array_values(array_filter(array_map(fn (int $need): string => $this->done[$need] ?? '', $wish['needs'])))];
        try {
            if ($wish['do'] === 'add') {
                $list = PageFields::put($this->list, '', [...$typed, ...$base], $this->lang);

                return [$list, array_last($list->changes)['id'] ?? ''];
            }
            $line = PageFields::line($this->list->page, $wish['line']) ?? [];
            if (isset($typed[self::BACK])) {
                $had = $this->list->ofLine((string) ($line['id'] ?? ''));

                return [$had === null ? $this->list : PageFields::dropped($this->list, $had['id']), ''];
            }
            if (isset($typed[self::OUT])) {
                $list = PageFields::out($this->list, $wish['line'], $base);
            } else {
                $now = array_filter(PageFields::typed($this->list, $wish['line'], $this->lang), is_string(...));
                // Of a percent and an amount only the one he said: beside "40%" the old amount would be wrong.
                $other = array_intersect_key(['money' => ['percent' => ''], 'percent' => ['money' => '']], array_filter($typed, static fn (string $text): bool => $text !== ''));
                $list = PageFields::put($this->list, $wish['line'], [...$now, ...(count($other) === 1 ? array_first($other) : []), ...$typed, ...$base, ...(isset($line['offered']) ? ['offer' => 'other'] : [])], $this->lang);
            }

            return [$list, $list->ofLine((string) ($line['id'] ?? ''))['id'] ?? ''];
        } catch (Refused) {
            throw new NotClear('again');
        }
    }

    /**
     * The two buttons at most, for the readings that the page takes.
     *
     * @param  Wish  $wish
     * @param  list<array<string, string>>  $readings
     * @return array<string, Choice>
     */
    private function choices(array $wish, array $readings): array
    {
        $choices = [];
        foreach ($readings as $typed) {
            $says = $this->says($wish, $typed);
            $key = array_find(['a', 'b'], static fn (string $key): bool => ! isset($choices[$key]));
            if ($says !== null && $key !== null) {
                $choices[$key] = ['typed' => $typed, 'says' => $says];
            }
        }

        return $choices;
    }

    /**
     * What the button for [$typed] says: the line as it would read then. Null when the page does not take it.
     *
     * @param  Wish  $wish
     * @param  array<string, string>  $typed
     */
    private function says(array $wish, array $typed): ?string
    {
        if (isset($typed[self::BACK])) {
            return (new PageMarks($this->list, $this->reader, $this->lang))->sheet($wish['line'], null)['says'] ?? null;
        }
        try {
            [$list, $id] = $this->put($wish, $typed);
        } catch (NotClear) {
            return null;
        }
        $line = PageFields::line($this->list->page, $wish['line'])['id'] ?? '';
        $mark = array_find((new PageMarks($list, $this->reader, $this->lang))->all(), static fn (array $mark): bool => $mark['id'] === $id || ($id === '' && $mark['id'] === $line));

        return $mark === null ? null : ($wish['do'] === 'add' ? implode(' · ', array_filter([$mark['about'], $mark['new']])) : $mark['new']);
    }

    /** @return array<int, Wish> those with words in [$sentence] */
    private function beside(Span $sentence): array
    {
        return array_filter($this->wishes, static fn (array $wish): bool => array_any($wish['places'], static fn (Span $place): bool => $place->touches($sentence->from, $sentence->to)));
    }

    /**
     * What stands around the words [$here] of [$wish] in their sentence.
     *
     * @param  Wish  $wish
     * @param  array<string, int|string>  $now  the value of the line
     */
    private function around(Span $here, array $wish, array $now): PlainWords
    {
        $beside = $this->beside($here->sentence(PHP_INT_MAX));
        $wordsOf = static fn (array $line): array => [...array_values($line['label'] ?? []), ...array_values($line['text'] ?? [])];
        $names = array_merge(...array_map(static fn (array $one): array => array_values($one['name'] ?? []), $this->list->page->body()['people'] ?? []));
        $meant = $own = $values = [];
        foreach ($beside as $one) {
            $line = $one['do'] === 'add' ? null : PageFields::line($this->list->page, $one['line']);
            $meant[] = $line['id'] ?? '';
            $names = [...$names, ...($line === null ? [] : $wordsOf($line))];
            // "4,500 on Monday" for a line without a day: the day is in no change.
            $kinds = array_merge(...array_map(SaidValue::kinds(...), array_values(array_intersect(['money', 'percent', 'date', 'time'], $line === null ? ['money', 'percent', 'date', 'time'] : array_keys(PageFields::of($line, $this->lang))))));
            $values = [...$values, ...array_map(static fn (Span $place): array => [$place, $kinds], $one['places'])];
            // What becomes the words of a line is shown to him as it is.
            $own = [...$own, ...match (true) {
                $one['do'] === 'add' => [$one['about'] ?? $one['places'][0]],
                $one['do'] === 'change' && $line !== null && isset(PageFields::of($line, $this->lang)['text']) => $one['places'],
                default => [],
            }];
        }
        $others = array_merge([], ...array_map(static fn (array $line): array => in_array($line['id'], $meant, true) ? [] : array_values($line['label'] ?? []), $this->list->page->body()['points']));
        $old = isset($now['money'], $now['unit']) ? $now['money'] / 10 ** PageMoney::places((string) $now['unit']) : null;

        return new PlainWords($this->ears, $here, $values, $own, $names, $others,
            static fn (Fact $fact): bool => ($old !== null && $fact->kind !== 'percent' && (float) $fact->value === (float) $old) || ($fact->kind !== 'amount' && isset($now['percent']) && (float) $fact->value === (float) $now['percent']), $wish['hangs']);
    }

    /** @param  array<string>  $pieces  words of his that stand beside a value and are in no change */
    private function show(array $pieces): void
    {
        $this->left = [...$this->left, ...array_values(array_filter($pieces, static fn (string $piece): bool => $piece !== ''))];
    }

    /** @param  Wish  $wish */
    private function leave(int $n, array $wish): void
    {
        $this->gone[$n] = true;
        foreach ($wish['places'] as $place) {
            $this->left[] = $place->sentence(PHP_INT_MAX)->text();
        }
    }

    /**
     * What he said and nobody has asked him about: his question, and every number and day that is in no change.
     *
     * @param  array<int, Wish>  $wishes
     * @param  list<Fact>  $free
     * @param  bool  $isOnlyAsked  he changes nothing, so his question goes to the owner as one
     */
    private function restOf(array $wishes, array $free, bool $isOnlyAsked): void
    {
        $asked = array_map(static fn (Ask $ask): string => $ask->said, $this->asks);
        $used = array_map(static fn (int $n): string => $wishes[$n]['places'][0]->sentence(PHP_INT_MAX)->text(), array_keys(array_intersect_key($wishes, $this->done)));
        $question = $this->question !== '' ? $this->question : ($this->ears->find($this->heard->question)?->sentence(PHP_INT_MAX)->text() ?? '');
        foreach ($free as $fact) {
            $sentence = (new Span($this->ears->line, $fact->start, $fact->end))->sentence(PHP_INT_MAX)->text();
            if ($sentence !== $question && ! in_array($sentence, $asked, true)) {
                $this->left[] = $sentence;
            }
        }
        foreach ($this->ears->onlySecond() as $fact) {
            // Only the second one heard a number there: in no change, but he shall know.
            if (! in_array($fact->kind, ['not', 'per'], true) && ! $fact->weak && ! $fact->soft && $asked === [] && $used === []) {
                $this->left[] = $this->ears->sentenceOfSecond($fact);
            }
        }
        $this->question = $isOnlyAsked ? $question : '';
        if (! $isOnlyAsked && $question !== '') {
            $this->left[] = $question;
        }
        $this->left = array_values(array_unique($this->left));
    }
}
