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
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\Lists;
use App\Services\Madad\SaidDay;
use App\Stt\WordAlign;

/**
 * From a spoken message to a list of changes that its speaker checks (docs/MADAD_API.md, AG-08b). The model only points at a line
 * and at words; everything else is decided here, from the words of both ears. Nothing he says goes into the list by
 * itself: each change is one question (Ask) with what was heard on a button, for no rule about words knows everything that takes a
 * price back. What is in no change stands under "What Madad left out". Every change goes through the door for
 * typed ones (PageFields), so the same checks stand behind it, and only Send sends it.
 *
 * It is counted anew for each step from the message and the answers so far, and nothing of it is saved. The same message with the
 * same answers always gives the same.
 *
 * @phpstan-import-type Point from Heard
 * @phpstan-import-type Choice from Ask
 *
 * @phpstan-type Wish array{id: string, line: string, places: list<Span>, about: Span|null, do: string, why: string, needs: list<int>, mixed: bool, hangs: bool, group: string, who: string}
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

    /** @var list<string> every question of his */
    private array $questions = [];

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
                $wishes[$first]['mixed'] = $wishes[$first]['mixed'] || array_diff($point['needs'], $wishes[$first]['needs']) !== [] || array_diff($wishes[$first]['needs'], $point['needs']) !== [];
                $wishes[$first]['needs'] = array_values(array_diff(array_unique([...$wishes[$first]['needs'], ...$point['needs']]), [$first, $n]));
                $wishes[$n] = [...$wishes[$first], 'id' => $wishes[$first]['id'], 'places' => []];

                continue;
            }
            $same[$point['line']] ??= $n;
            $wishes[$n] = ['id' => 'p'.$n, 'line' => $point['line'], 'places' => [$place], 'about' => $this->ears->find($point['about']), 'do' => $point['do'], 'why' => $point['why'],
                'needs' => $point['needs'], 'mixed' => false, 'group' => $point['group'], 'who' => $point['who']];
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
     * What he said and no point holds, as each of the two heard it: an amount, a percent, a day or an hour.
     *
     * @param  array<int, Wish>  $wishes
     * @return array{0: list<Fact>, 1: list<Fact>}
     */
    private function free(array $wishes): array
    {
        $claimed = [...array_merge(...array_column($wishes, 'places')), ...array_filter(array_column($wishes, 'about'))];
        $free = static fn (Line $line, array $claimed): array => array_values(array_filter($line->facts(), static fn (Fact $fact): bool => ! $fact->weak
            && in_array($fact->kind, ['amount', 'number', 'percent', 'time', ...SaidValue::kinds('date')], true) && ! array_any($claimed, static fn (Span $place): bool => $place->touches($fact->start, $fact->end))));

        return [$free($this->ears->line, $claimed), $free($this->ears->other, $this->ears->besideAll($claimed))];
    }

    /** Whether some line of the page says [$fact] already. */
    private function isOnPage(Fact $fact, Line $line): bool
    {
        $values = array_map(static fn (array $line): array => $line['value'] ?? [], $this->list->page->body()['points']);
        if (in_array($fact->kind, ['amount', 'number', 'percent'], true)) {
            $numbers = array_merge(array_column($values, 'percent'), array_map(static fn (array $value): float|int => $value['money'] / 10 ** PageMoney::places($value['unit']), array_filter($values, static fn (array $value): bool => isset($value['money'], $value['unit']))));

            return array_any($numbers, static fn (float|int $number): bool => (float) $number === (float) $fact->value);
        }
        $day = $fact->kind === 'time' ? null : SaidDay::when($fact->text, $line->lang(), $this->today, null);

        return $day !== null && $day->kind() === 'day' && in_array($day->days()[0][0], array_column($values, 'date'), true);
    }

    /**
     * What of [$free] can be meant for [$wish]: all that no line of the page says, and of the rest what stands in the same sentence.
     *
     * @param  Wish  $wish
     * @param  array{0: list<Fact>, 1: list<Fact>}  $free
     * @return array{0: list<Fact>, 1: list<Fact>}
     */
    private function near(array $wish, array $free): array
    {
        $near = fn (Line $line, array $places, array $facts): array => array_values(array_filter($facts, fn (Fact $fact): bool => ! $this->isOnPage($fact, $line)
            || array_any($places, static fn (Span $place): bool => $place->sentence(PHP_INT_MAX)->holds($fact->start, $fact->end))));

        return [$near($this->ears->line, $wish['places'], $free[0]), $near($this->ears->other, $this->ears->besideAll($wish['places']), $free[1])];
    }

    /**
     * @param  Wish  $wish
     * @param  array{0: list<Fact>, 1: list<Fact>}  $free
     */
    private function take(int $n, array $wish, array $free): void
    {
        $here = $wish['places'][0];
        $line = $wish['do'] === 'add' ? null : PageFields::line($this->list->page, $wish['line']);
        if (array_any($wish['places'], $this->ears->isOrder(...)) || (($line === null || isset(PageFields::of($line, $this->lang)['text'])) && array_any($wish['places'], self::isAYes(...)))) {
            $this->leave($n, $wish);

            return;
        }
        // "Can we do Tuesday?" is for the owner to answer. What he says beside it for the same line is still a change.
        foreach (array_filter($wish['places'], $this->ears->isAsked(...)) as $at => $place) {
            $this->questions[] = $place->sentence(PHP_INT_MAX)->text();
            unset($wish['places'][$at]);
        }
        if ($wish['places'] === []) {
            $this->gone[$n] = true;

            return;
        }
        $wish['places'] = array_values($wish['places']);
        $here = $wish['places'][0];
        if ($wish['hangs'] && ! $this->isPlainlyBound($n, $wish)) {
            $this->leave($n, $wish); // "unless you go live on Monday": a button with "only if" would say the opposite

            return;
        }
        $answer = $this->answers[$wish['id']] ?? null;
        [$about, $typed, $fields] = match ($wish['do']) {
            'remove' => [self::OUT, [[self::OUT => '1']], []],
            'add' => $this->newLine($wish, $this->near($wish, $free)),
            default => $this->change($wish, $this->near($wish, $free)),
        };
        $around = array_map(fn (Span $place): PlainWords => $this->around($place, $wish, $line['value'] ?? []), $wish['places']);
        $odd = array_merge(...array_map(static fn (PlainWords $words): array => $words->odd, $around));
        $only = $this->only($wish);
        if ($about === 'value' && $line !== null && ($had = $this->list->ofLine((string) $line['id'])) !== null) {
            // One of the two is what the page says: this button takes his earlier change back.
            [$page, $mine] = [PageFields::of($line, $this->lang), PageFields::typed($this->list, $wish['line'], $this->lang)];
            $plain = static fn (string $text): string => str_replace(',', '', $text);
            $typed = array_map(static fn (array $one): array => array_all($page, static fn (string $text, string $part): bool => $plain([...$had['kind'] === 'change' ? $mine : $page, ...$one][$part] ?? '') === $plain($text)) ? [self::BACK => '1'] : $one, $typed);
        }
        if ($about === 'now') {
            $isSaid = ! array_any($wish['places'], fn (Span $place): bool => $this->ears->isOpen($place, $wish['hangs']) || $this->ears->doubtsAt($place->sentence(PHP_INT_MAX)) !== []);
            $had = $this->list->ofLine((string) $line['id']);
            $mine = PageFields::typed($this->list, $wish['line'], $this->lang);
            $isAsPage = static fn (array $parts, array $mine): bool => array_all($parts, static fn (string $text, string $part): bool => ($mine[$part] ?? '') === $text);
            if ($isSaid && ($had === null || ($had['kind'] === 'change' && $isAsPage($typed[0], $mine)))) {
                $this->done[$n] = ''; // it says so already
                $this->show($odd);

                return;
            }
            // Only what he said goes back: a day that he typed for the same line stays.
            if ($had === null) {
                $typed = [];
            } elseif ($had['kind'] !== 'change' || $isAsPage(PageFields::of($line, $this->lang), [...$mine, ...$typed[0]])) {
                [$typed, $only] = [[[self::BACK => '1']], []];
            }
        } elseif (array_any($around, static fn (PlainWords $words): bool => $words->isMove) && (isset($fields['money']) || isset($fields['percent']))) {
            // "3,000 less" is no price, and counting is for him.
            [$typed, $fields] = [[], $line === null ? [...$fields, 'money' => ''] : $this->fieldsOf($line, $wish['line'])];
        }
        $choices = $this->choices($wish, $typed);
        // What the second one heard otherwise, he sees before he presses and after it.
        $page = $line === null ? [] : PageFields::of($line, $this->lang);
        $whole = static fn (array $one): array => isset($one[self::BACK]) ? $page : $one;
        $others = $this->others($n, array_merge(...array_map(static fn (PlainWords $words): array => $words->old, $around)));
        $buttons = array_map($whole, array_column($choices, 'typed'));
        $this->show([...$this->unheard($wish, $others, $buttons), ...array_map(static fn (PlainWords $words): string => $words->second, $around)]);
        if ($answer === self::STAYS) {
            $this->gone[$n] = true;

            return;
        }
        $note = null;
        if ($answer !== null) {
            $was = $this->list;
            try {
                [$this->list, $this->done[$n]] = $this->put($wish, $answer);
                // What he wrote himself he wrote with his words before him, and of two buttons he chose one.
                $isPressed = in_array($answer, array_column($choices, 'typed'), false);
                $this->show([...$odd, ...($isPressed ? $this->missing($wish['places'], $others, $buttons) : []), ...$this->lost($was, $wish['line'])]);

                return;
            } catch (NotClear $notClear) {
                $note = $notClear->note;
            }
        }
        if ($choices === [] && $fields === []) {
            $this->leave($n, $wish);

            return;
        }
        // Without a button he sees why: "3,000 less", or a day that only one of the two heard.
        $this->show($choices === [] ? $odd : []);
        $this->asks[] = new Ask($wish['id'], $about === 'now' ? 'value' : $about, $wish['line'], $here->sentence(PHP_INT_MAX)->text(), $choices, $answer === null ? $fields : [...$fields, ...array_intersect_key($answer, $fields)],
            array_values(array_intersect_key((new PageMarks($this->list, $this->reader, $this->lang))->conditions(''), array_flip($only))), $note);
    }

    /**
     * Another value for a line that has one, or other words for a line that has none.
     *
     * @param  Wish  $wish
     * @param  array{0: list<Fact>, 1: list<Fact>}  $free
     * @return array{0: 'now'|'value'|'words', 1: list<array<string, string>>, 2: array<string, string>} what is asked (now: it says so already, with what), the readings, and the fields to write it
     */
    private function change(array $wish, array $free): array
    {
        $line = PageFields::line($this->list->page, $wish['line']) ?? [];
        $fields = PageFields::of($line, $this->lang);
        if ($fields === []) {
            return ['value', [], []];
        }
        if (isset($fields['text'])) {
            // A line has one text. What else he said for it is his to add.
            $this->show(array_map(static fn (Span $place): string => $wish['places'][0]->sentence(PHP_INT_MAX)->holds($place->from, $place->to) ? $place->text() : $place->sentence(PHP_INT_MAX)->text(),
                array_filter($wish['places'], static fn (Span $place): bool => ! $wish['places'][0]->holds($place->from, $place->to))));

            return ['words', array_map(static fn (string $text): array => ['text' => $text], $this->texts($wish['places'][0])), ['text' => $wish['places'][0]->text()]];
        }
        [$now, $page, $fields] = [$line['value'] ?? [], $fields, $this->fieldsOf($line, $wish['line'])];
        $all = [];
        foreach (array_keys($fields) as $part) {
            $all[$part] = SaidValue::read($part, $this->ears, $wish['places'], $free, $now, $this->today, isset($fields['money']));
        }
        foreach ($all as $part => $value) {
            $fields[$part] = $value->isNow ? $page[$part] : ($value->isSure ? $value->readings[0] ?? $fields[$part] : $fields[$part]);
        }
        // An amount for a line that is a part of the price in percent: the page takes none there, so he is told.
        foreach (SaidValue::factsIn($this->ears, $wish['places'], isset($fields['money']) ? [] : ['amount']) as $fact) {
            $this->left[] = (new Span($this->ears->line, $fact->start, $fact->end))->sentence(PHP_INT_MAX)->text();
        }
        $inside = array_filter($all, static fn (SaidValue $value): bool => ! $value->isBeside && ($value->isNow || $value->readings !== []));
        $isBeside = array_any($all, static fn (SaidValue $value): bool => $value->isBeside && $value->readings !== []);
        $isMoved = array_any($all, static fn (SaidValue $value): bool => $value->isMoved);
        if ($inside !== [] && ! $isMoved && array_all($inside, static fn (SaidValue $value): bool => $value->isNow) && (! $isBeside || ! $this->isInSentence($free, $wish['places']))) {
            return ['now', [array_intersect_key($page, $inside)], $fields];
        }

        return ['value', $this->readings($all), $fields];
    }

    /**
     * What the two heard for one line: the whole of the first, and the whole of the second if it is another one. A value of the one
     * never stands beside a value of the other. None when that is more than two, or when the first heard what nobody can read and
     * the second did not: then he writes it, with both beside it.
     *
     * @param  array<string, SaidValue>  $all  by the part of the line
     * @param  bool  $isTask  a new task: its words are a line without any value
     * @param  array{0: string, 1: string}|null  $texts  the words of a new line, as each of the two heard them
     * @return list<array<string, string>>
     */
    private function readings(array $all, bool $isTask = false, ?array $texts = null): array
    {
        [$first, $second] = [self::whole($all, 0, $isTask), self::whole($all, 1, $isTask)];
        // "Thursday the 12th" is no day when the 12th is a Tuesday. Whoever heard it has no button; his words are shown (unheard).
        $isUnread = static fn (int $ear): bool => array_any($all, static fn (SaidValue $value): bool => $value->isUnread[$ear] && ! $value->isUnread[1 - $ear]);
        // Nor has what he heard of it when a part of it is shown only: "30%" of a "30% on 18 January".
        $second = $isUnread(1) || array_any($all, static fn (SaidValue $value): bool => $value->onlySecond !== []) ? ($second === null ? null : []) : $second;
        // One of them heard an amount where the other heard a percent.
        $isCrossed = array_any(['money' => 'percent', 'percent' => 'money'], static fn (string $other, string $part): bool => ($all[$part] ?? null)?->each[0] !== [] && isset($all[$part], $all[$other]) && $all[$other]->onlySecond !== []);
        if ($first === null || $second === null || $isUnread(0) || $isCrossed || array_any($all, static fn (SaidValue $value): bool => $value->isMoved)) {
            return [];
        }
        $both = [];
        foreach ([$first, $second] as $ear => $whole) {
            foreach ($whole as $one) {
                $one = $one === [] && ! $isTask ? [] : [...($texts === null ? [] : ['text' => $texts[$ear]]), ...$one];
                if ($one !== [] && ! in_array($one, $both, true)) {
                    $both[] = $one;
                }
            }
        }

        return count($both) > 2 ? [] : $both;
    }

    /**
     * What one of the two heard for a line, with every way to read it. What stands beside the words is offered with it and without it.
     *
     * @param  array<string, SaidValue>  $all
     * @param  0|1  $ear
     * @return list<array<string, string>>|null null: nobody can lay it together
     */
    private static function whole(array $all, int $ear, bool $isTask): ?array
    {
        $said = array_filter($all, static fn (SaidValue $value): bool => $value->each[$ear] !== []);
        $inside = array_filter($said, static fn (SaidValue $value): bool => $value->isInside[$ear]);
        $whole = [[]];
        $isInside = $inside !== [] || $isTask;
        foreach ($isInside ? $inside : $said as $part => $value) {
            $whole = array_merge(...array_map(static fn (array $one): array => array_map(static fn (string $text): array => [...$one, $part => $text], $value->each[$ear]), $whole));
        }
        $beside = ! $isInside ? [] : array_map(static fn (SaidValue $value): array => $value->each[$ear], array_diff_key($said, $inside));
        if (array_any($beside, static fn (array $values): bool => count($values) > 1) || isset($said['money'], $said['percent'])) {
            return null; // "40 percent, 2,500": he says which
        }
        $more = array_map(static fn (array $values): string => $values[0], $beside);

        return $more === [] ? $whole : [...$whole, ...array_map(static fn (array $one): array => [...$one, ...$more], $whole)];
    }

    /**
     * Whether a day of [$free] stands in a sentence of [$places].
     *
     * @param  array{0: list<Fact>, 1: list<Fact>}  $free
     * @param  list<Span>  $places
     */
    private function isInSentence(array $free, array $places): bool
    {
        return array_any($free[0], static fn (Fact $fact): bool => in_array($fact->kind, SaidValue::kinds('date'), true) && array_any($places, static fn (Span $place): bool => $place->sentence(PHP_INT_MAX)->holds($fact->start, $fact->end)));
    }

    /**
     * What "I write it" shows for a line: what he typed before he spoke, else what the page has.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, string>
     */
    private function fieldsOf(array $line, string $which): array
    {
        $page = PageFields::of($line, $this->lang);

        return [...$page, ...array_intersect_key(array_filter(PageFields::typed($this->list, $which, $this->lang), is_string(...)), $page)];
    }

    /**
     * Whether [$wish] and all that is bound with it are bound as he said it: with no "if" at all, or by one plain "if" in one
     * sentence, with what it asks for right behind it. Of everything else nobody knows which way round it is.
     *
     * @param  Wish  $wish
     */
    private function isPlainlyBound(int $n, array $wish): bool
    {
        $bound = [$n => $wish];
        do {
            $before = count($bound);
            foreach ($this->wishes as $at => $one) {
                if (array_any($bound, static fn (array $other, int $by): bool => in_array($at, $other['needs'], true) || in_array($by, $one['needs'], true))) {
                    $bound[$at] = $one;
                }
            }
        } while (count($bound) > $before);
        $needed = array_unique(array_merge(...array_column($bound, 'needs')));
        $places = array_merge(...array_column($bound, 'places'));
        // "I pay 5,000 if you go live on Monday", and the page has 5,000: then the Monday would stand there without its price.
        if (array_any($bound, fn (array $one): bool => $one['mixed'] || ($one['needs'] !== [] && $this->isNow($one))) || ! array_all($places, fn (Span $place): bool => $this->ears->isPlainIf($place, $places))) {
            return false;
        }
        $sentence = $places[0]->sentence(PHP_INT_MAX);
        if (! array_any($places, fn (Span $place): bool => $this->ears->hasIf($place))) {
            return true;
        }

        return count($needed) === 1 && array_all($places, static fn (Span $place): bool => $sentence->holds($place->from, $place->to))
            && $this->ears->isIfFor($sentence, $places, $this->wishes[array_first($needed)]['places'] ?? []);
    }

    /**
     * Whether [$wish] says only what the page has, or can be read so.
     *
     * @param  Wish  $wish
     */
    private function isNow(array $wish): bool
    {
        $line = $wish['do'] === 'change' ? PageFields::line($this->list->page, $wish['line']) : null;
        $fields = $line === null ? [] : PageFields::of($line, $this->lang);
        $parts = array_intersect(['money', 'percent', 'date', 'time'], array_keys($fields));
        $all = array_map(fn (string $part): SaidValue => SaidValue::read($part, $this->ears, $wish['places'], [[], []], $line['value'] ?? [], $this->today, isset($fields['money'])), $parts);

        $said = array_filter($all, static fn (SaidValue $value): bool => $value->isNow || $value->readings !== []);

        return $said !== [] && array_all($said, static fn (SaidValue $value): bool => $value->canBeNow);
    }

    /**
     * A line that is not on the page yet. Its words are his own. Who does it is only somebody whom both ears heard by name.
     *
     * @param  Wish  $wish
     * @param  array{0: list<Fact>, 1: list<Fact>}  $free
     * @return array{0: 'value'|'words'|'who', 1: list<array<string, string>>, 2: array<string, string>}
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
        $all = [];
        foreach (['money', 'date', 'time'] as $part) {
            $value = SaidValue::read($part, $this->ears, [$here], $free, $unit === null ? [] : ['unit' => $unit], $this->today, $isPrice);
            if ($part === 'money' && $value->readings !== [] && $unit === null) {
                return ['value', [], [...$typed, 'money' => $value->readings[0], 'unit' => '', 'date' => '']];
            }
            // A bare number in a task is a number of its words: "sends 3 designs".
            if ($isPrice || $part !== 'money' || SaidValue::factsIn($this->ears, [$here], ['amount']) !== []) {
                $all[$part] = $value;
            }
        }
        $readings = array_map(static fn (SaidValue $value): array => $value->readings, array_filter($all, static fn (SaidValue $value): bool => ! $value->isBeside && $value->readings !== []));
        $isSure = $isSure && array_all(array_intersect_key($all, $readings), static fn (SaidValue $value): bool => $value->isSure);
        $fields = [...$typed, ...(isset($readings['money']) ? ['unit' => (string) $unit] : []), ...array_map(static fn (array $values): string => $values[0], $readings),
            ...($isPrice ? ['money' => $readings['money'][0] ?? '', 'unit' => (string) $unit, 'date' => $readings['date'][0] ?? ''] : [])];
        if ($label === null || ($isPrice && $readings === [])) {
            return ['value', [], [...$fields, 'text' => $label?->text() ?? $here->text(), ...($wish['group'] === 'tasks' ? ['who' => ''] : [])]];
        }
        $texts = $this->texts($label);
        $all = array_map(static fn (array $one): array => [...$typed, ...(isset($one['money']) ? ['unit' => (string) $unit] : []), ...$one], $this->readings($all, ! $isPrice, [$texts[0], $this->ears->isSame($label) ? $texts[0] : $texts[1] ?? $texts[0]]));
        if ($wish['group'] === 'tasks') {
            $who = $this->isNamed($wish['who'], $here) ? $wish['who'] : null;
            if ($who === null) {
                $people = array_column($this->list->page->body()['people'] ?? [], 'id');

                return ['who', count($all) === 1 && count($people) === 2 && $isSure ? array_map(static fn (string $id): array => [...$all[0], 'who' => $id], $people) : [], [...$fields, 'who' => '']];
            }
            $all = array_map(static fn (array $one): array => [...$one, 'who' => $who], $all);
            $fields['who'] = $who;
        }

        return [$isPrice ? 'value' : 'words', $all, $fields];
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

    /** The coin of the page that he means at [$here]: the one he names, or the only one there is; null: nobody can tell. */
    private function unit(Span $here): ?string
    {
        $named = array_unique(array_filter(array_map(static fn (Fact $fact): ?string => $fact->unit, [...SaidValue::factsIn($this->ears, [$here], ['amount']), ...$this->ears->factsBeside([$here], ['amount'])])));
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
        $base = ['why' => $wish['why'], 'only_if' => $this->only($wish)];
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
     * What the change hangs on: what he says now, and what he had bound it to before.
     *
     * @param  Wish  $wish
     * @return list<string> the ids of changes
     */
    private function only(array $wish): array
    {
        $had = $wish['do'] === 'add' ? null : $this->list->ofLine((string) (PageFields::line($this->list->page, $wish['line'])['id'] ?? ''));

        return array_values(array_unique(array_filter([...($had['only_if'] ?? []), ...array_map(fn (int $need): string => $this->done[$need] ?? '', $wish['needs'])])));
    }

    /**
     * What went away with a change of the line [$which], because it was only for that one.
     *
     * @return list<string>
     */
    private function lost(PageChanges $was, string $which): array
    {
        $gone = array_filter((new PageMarks($was, $this->reader, $this->lang))->all(), fn (array $mark): bool => $mark['kind'] !== 'pick' && $mark['which'] !== $which && $this->list->find($mark['id']) === null);

        return array_values(array_map(static fn (array $mark): string => implode(': ', array_filter([$mark['about'], $mark['new']])), $gone));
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
            if ($says !== null && $key !== null && ! in_array($says, array_column($choices, 'says'), true)) {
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
            $kinds = $this->kindsOf($one, $line);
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
            static fn (Fact $fact): bool => ($old !== null && $fact->kind !== 'percent' && (float) $fact->value === (float) $old) || ($fact->kind !== 'amount' && isset($now['percent']) && (float) $fact->value === (float) $now['percent']),
            $wish['hangs'] && ($wish['needs'] === [] || $this->only($wish) !== []));
    }

    /**
     * The facts that the values of [$one] were read from. "4,500 on Monday" for a line without a day, or "40% in February": the day
     * is in no change.
     *
     * @param  Wish  $one
     * @param  array<string, mixed>|null  $line
     * @return list<string>
     */
    private function kindsOf(array $one, ?array $line): array
    {
        $isMoney = $line === null ? $one['group'] === 'price_dates' : isset(PageFields::of($line, $this->lang)['money']);
        $parts = array_values(array_intersect(['money', 'percent', 'date', 'time'], $line === null ? ['money', 'date', 'time'] : array_keys(PageFields::of($line, $this->lang))));
        $isRead = function (string $part) use ($one, $line, $isMoney): bool {
            $value = SaidValue::read($part, $this->ears, $one['places'], [[], []], $line['value'] ?? array_filter(['unit' => $this->unit($one['places'][0])]), $this->today, $isMoney);

            return $value->isUnread === [false, false] && ($value->isNow || $value->readings !== []);
        };

        return array_merge(...array_map(SaidValue::kinds(...), array_values(array_filter($parts, $isRead))));
    }

    /**
     * What he does not see on a button: each sentence of the second one that says another number, day or "not" than the first, when
     * no single button has all of it; and the first one's own further sentences.
     *
     * @param  Wish  $wish
     * @param  list<Span>  $others
     * @param  list<array<string, string>>  $buttons
     * @return list<string>
     */
    private function unheard(array $wish, array $others, array $buttons): array
    {
        $sentences = array_map(static fn (Span $place): Span => $place->sentence(PHP_INT_MAX), $wish['places']);
        $pieces = $all = [];
        foreach ($sentences as $sentence) {
            foreach ($this->ears->doubtsAt($sentence) as $doubt) {
                if ($doubt->first !== null && $doubt->second !== null) {
                    $all[] = $doubt->second;
                    $pieces[] = $this->ears->sentenceOfSecond($doubt->second);
                }
            }
        }
        $isOn = fn (array $button): bool => array_all($pieces, fn (Span $piece): bool => SaidValue::isIn($piece, $button, $others, $this->today))
            && array_all($all, static fn (Fact $fact): bool => in_array($fact->kind, ['amount', 'number', 'percent', 'time', ...SaidValue::kinds('date')], true));
        $isTold = array_any($buttons, $isOn);
        $own = match ($wish['do']) {
            'add' => $wish['about'] ?? $wish['places'][0],
            default => null,
        };
        if ($own !== null && ! $this->ears->isSame($own) && ! in_array($this->texts($own)[1] ?? '', array_column($buttons, 'text'), true)) {
            $isTold = false;
            $pieces = [...$pieces, ...array_filter([$this->ears->sentenceBeside($own->sentence(PHP_INT_MAX))])];
        }
        $here = $sentences[0];
        $more = array_filter(array_slice($wish['places'], 1), static fn (Span $place): bool => ! $here->holds($place->from, $place->to));

        return [...($isTold ? [] : array_map(static fn (Span $piece): string => $piece->text(), $pieces)),
            ...$this->missing(array_values($more), $others, $buttons)];
    }

    /**
     * The sentences of the first one, around [$places], with a number, a day or an hour that none of [$buttons] has.
     *
     * @param  list<Span>  $places
     * @param  list<Span>  $others
     * @param  list<array<string, string>>  $buttons
     * @return list<string>
     */
    private function missing(array $places, array $others, array $buttons): array
    {
        $sentences = array_map(static fn (Span $place): Span => $place->sentence(PHP_INT_MAX), $places);

        return array_values(array_map(static fn (Span $sentence): string => $sentence->text(), array_filter($sentences, fn (Span $sentence): bool => ! array_any($buttons, fn (array $button): bool => SaidValue::isIn($sentence, $button, $others, $this->today)))));
    }

    /**
     * The words of all wishes but [$n], as each of the two heard them, and what he only takes back.
     *
     * @param  list<Span>  $old
     * @return list<Span>
     */
    private function others(int $n, array $old): array
    {
        $others = array_diff_key($this->wishes, [$n => true]);

        $places = [...array_merge([], ...array_column($others, 'places')), ...array_values(array_filter(array_column($others, 'about')))];

        return [...$places, ...$this->ears->besideAll($places), ...$old];
    }

    /** @param  array<string>  $pieces  words of his that stand beside a value and are in no change */
    private function show(array $pieces): void
    {
        $this->left = [...$this->left, ...array_values(array_filter($pieces, static fn (string $piece): bool => $piece !== ''))];
    }

    /**
     * Nobody asks about this one: his sentence is shown, and what the second one heard there with another number, day or "not".
     *
     * @param  Wish  $wish
     */
    private function leave(int $n, array $wish): void
    {
        $this->gone[$n] = true;
        foreach ($wish['places'] as $place) {
            $this->show([$place->sentence(PHP_INT_MAX)->text()]);
        }
        foreach (array_filter([...$wish['places'], $wish['about']]) as $place) {
            $this->show([$this->ears->doubtsAt($place) === [] ? '' : (string) $this->ears->sentenceBeside($place->sentence(PHP_INT_MAX))?->text()]);
        }
    }

    /**
     * What he said and nobody has asked him about: his question, and every number and day that is in no change.
     *
     * @param  array<int, Wish>  $wishes
     * @param  array{0: list<Fact>, 1: list<Fact>}  $free
     * @param  bool  $isOnlyAsked  he changes nothing, so his question goes to the owner as one
     */
    private function restOf(array $wishes, array $free, bool $isOnlyAsked): void
    {
        $asked = array_map(static fn (Ask $ask): string => $ask->said, $this->asks);
        $questions = array_values(array_unique(array_filter([...$this->questions, $this->ears->find($this->heard->question)?->sentence(PHP_INT_MAX)->text() ?? ''])));
        if ($this->done !== [] || $this->asks !== [] || $questions !== []) {
            // "Per month.", "I did not say that.": every sentence that is in no change stands there, whatever it says.
            $claimed = [...array_merge(...array_column($wishes, 'places')), ...array_filter(array_column($wishes, 'about'))];
            foreach (BothEars::sentences($this->ears->line) as $sentence) {
                if (! in_array($sentence->text(), $questions, true) && ! array_any($claimed, static fn (Span $place): bool => $place->touches($sentence->from, $sentence->to))) {
                    $this->left[] = $sentence->text();
                }
            }
            $this->show($this->ears->sentencesOfSecond());
        }
        foreach (array_filter($free[0], fn (Fact $fact): bool => ! $this->isOnPage($fact, $this->ears->line)) as $fact) {
            $sentence = (new Span($this->ears->line, $fact->start, $fact->end))->sentence(PHP_INT_MAX)->text();
            if (! in_array($sentence, [...$questions, ...$asked], true)) {
                $this->left[] = $sentence;
            }
        }
        $isAnswered = fn (array $wish, int $n): bool => ! isset($this->gone[$n]) || isset($this->answers[$wish['id']]);
        $asks = array_merge([], ...array_column(array_filter($wishes, $isAnswered, ARRAY_FILTER_USE_BOTH), 'places'));
        foreach ($this->ears->doubts as $doubt) {
            [$mine, $fact] = [$doubt->first, $doubt->second];
            // Another number, day or "not" of the second one stands on a button or beside its question (unheard). Here is what is left.
            if ($mine !== null && array_any($asks, fn (Span $place): bool => $place->sentence(PHP_INT_MAX)->touches(...$this->ears->placeOf($doubt)))) {
                continue;
            }
            if ($fact === null) {
                $this->show([(string) $this->ears->sentenceBeside((new Span($this->ears->line, $mine->start ?? 0, $mine->end ?? 0))->sentence(PHP_INT_MAX))?->text()]);
            } elseif ($mine !== null || (! $fact->weak && ! $fact->soft && ($this->asks !== [] || $this->done !== [] || ! in_array($fact->kind, ['not', 'per'], true)))) {
                $this->left[] = $this->ears->sentenceOfSecond($fact)->text();
            }
        }
        $this->show(array_map(fn (Fact $month): string => $this->ears->sentenceOfSecond($month)->text(), $this->ears->monthsOfSecond()));
        $this->question = $isOnlyAsked ? implode(' ', $questions) : '';
        $this->show($isOnlyAsked ? [] : $questions);
        // In the order he said it. What only the second one heard stands at the end.
        $at = fn (string $text): int => ($place = mb_strpos($this->ears->line->text, $text, 0, 'UTF-8')) === false ? PHP_INT_MAX : $place;
        $left = array_values(array_unique($this->left));
        usort($left, static fn (string $one, string $other): int => $at($one) <=> $at($other));
        $this->left = $left;
    }
}
