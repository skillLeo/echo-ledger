<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

/**
 * A list of changes as its writer sees it before and after sending: for each line what it says now and what it would say. Both are
 * written by PageLook from the page as it is and from the page they would say yes to, so what stands here is what their yes is for,
 * with every part that is counted again ("With your changes: 2,250 SAR").
 *
 * @phpstan-import-type Shown from PageLook
 * @phpstan-import-type Typed from PageFields
 *
 * @phpstan-type Mark array{id: string, kind: 'add'|'change'|'remove'|'pick', which: string, about: string, old: string, new: string, why: string, needs: list<string>}
 * @phpstan-type Row array{line: Shown, group: string, which: string, about: string, old: string, new: string, kind: 'same'|'counted'|'add'|'change'|'remove'|'pick'}
 */
final class PageMarks
{
    /** @var array<string, array{line: Shown, group: string, title: string}> the lines of the page as it is, by id */
    private readonly array $was;

    /** @var array<string, array{line: Shown, group: string, title: string}> and as they ask for it */
    private readonly array $is;

    /** @var array<string, string> the number of each line of the page */
    private readonly array $numbers;

    /** @var array<string, string> the kind of what is asked for a line, by its id */
    private readonly array $asked;

    public function __construct(private readonly PageChanges $changes, private readonly string $reader, private readonly string $lang)
    {
        $page = $changes->page;
        $this->was = self::rows(new PageLook($page, $reader, $lang));
        // The question stands before its answer. Behind it, it would look open.
        $this->is = array_map(fn (array $row): array => ($this->was[$row['line']['id']]['group'] ?? '') === 'open' && $row['line']['about'] !== '' && $row['line']['more'] !== ''
            ? [...$row, 'line' => [...$row['line'], 'about' => $row['line']['about'].' · '.$row['line']['more'], 'more' => '']] : $row,
            self::rows(new PageLook(Page::saved([$changes->body], [], $page->owner, $page->others, $page->kind), $reader, $lang)));
        $this->numbers = array_map(strval(...), array_flip(array_column($page->body()['points'], 'id')));
        $asked = array_fill_keys(array_keys($changes->picks), 'pick');
        foreach ($changes->changes as $change) {
            $asked[self::lineOf($change)] = $change['kind'];
        }
        $this->asked = $asked;
    }

    /** @return list<Mark> what they ask for, in the order they asked, and then what they picked */
    public function all(): array
    {
        $marks = array_map(fn (array $change): array => [
            'id' => $change['id'], 'kind' => $change['kind'], 'which' => $this->numbers[self::lineOf($change)] ?? $change['id'], ...$this->pair(self::lineOf($change)), 'why' => $change['why'],
            'needs' => array_map(fn (string $id): string => $this->named($this->changes->find($id) ?? []), $change['only_if'] ?? []),
        ], $this->changes->changes);
        $picks = array_map(fn (string $line): array => ['id' => $line, 'kind' => 'pick', 'which' => $this->numbers[$line] ?? '', ...$this->pair($line), 'why' => '', 'needs' => []], array_keys($this->changes->picks));

        return [...$marks, ...$picks];
    }

    /**
     * What a change can depend on: every other one of the list, as "Go live: Monday 18 January 2027".
     *
     * @return array<string, string> by the id of the change
     */
    public function conditions(string $except): array
    {
        $others = array_filter($this->changes->changes, static fn (array $change): bool => $change['id'] !== $except);

        return array_combine(array_column($others, 'id'), array_map($this->named(...), array_values($others)));
    }

    /**
     * The whole page with their changes in it: what is new stands where it would stand, and a line they take out where it was.
     *
     * @return list<array{group: string, title: string, lines: list<Row>}>
     */
    public function groups(): array
    {
        $groups = [];
        $place = static function (array $row) use (&$groups): int {
            $at = array_find_key($groups, static fn (array $group): bool => $group['title'] === $row['title']);
            if ($at === null) {
                $groups[] = ['group' => $row['group'], 'title' => $row['title'], 'lines' => []];
            }

            return $at ?? count($groups) - 1;
        };
        foreach ($this->is as $id => $row) {
            $groups[$place($row)]['lines'][] = $this->row((string) $id, $row);
        }
        foreach (array_diff_key($this->was, $this->is) as $id => $row) {
            $groups[$place($row)]['lines'][] = $this->row((string) $id, $row);
        }

        return $groups;
    }

    /**
     * What the sheet for one line shows: a line of the page by its number, a line they add by the id of its change, or a new one.
     *
     * @param  Typed|null  $typed  what they typed, when it comes back; null: what stands there now
     * @return array<string, mixed>|null null when there is no such line
     */
    public function sheet(string $which, ?array $typed): ?array
    {
        $line = PageFields::line($this->changes->page, $which);
        $change = $line === null ? $this->changes->find($which) : $this->changes->ofLine($line['id']);
        if ($line === null && $which !== '' && ! is_array($change['line'] ?? null)) {
            return null;
        }
        $was = $line === null ? null : $this->was[$line['id']]['line'];
        $offered = $line['offered'] ?? [];
        $names = array_column($this->changes->page->body()['people'] ?? [], 'name', 'id');

        return [
            'which' => $which,
            'isNew' => $line === null,
            'isAsked' => $change !== null,
            'about' => $was === null ? '' : implode(' · ', array_filter([$was['who'], $was['about']])),
            'says' => $was === null ? '' : implode(' · ', array_filter([$was['says'], $was['more']])),
            'fields' => $line === null ? [] : PageFields::of($line, $this->lang),
            'unit' => $line['value']['unit'] ?? '',
            'offered' => $was['offered'] ?? [],
            'days' => $was['days'] ?? false,
            'typed' => $typed ?? PageFields::typed($this->changes, $which, $this->lang),
            'conditions' => $this->conditions($change['id'] ?? ''),
            'people' => array_map(fn (array $name): string => $name[$this->lang] ?? $name['en'] ?? array_values($name)[0], $names),
            'units' => PageFields::units($this->changes->page, $this->lang),
            'canGo' => $line !== null && ($change['kind'] ?? '') !== 'remove',
            'hasOffer' => $offered !== [],
        ];
    }

    /**
     * @param  array{line: Shown, group: string, title: string}  $row
     * @return Row
     */
    private function row(string $id, array $row): array
    {
        $pair = $this->pair($id);
        $kind = $this->asked[$id] ?? ($pair['old'] === $pair['new'] ? 'same' : 'counted');
        $change = $kind === 'add' ? array_find($this->changes->changes, static fn (array $change): bool => self::lineOf($change) === $id) : null;

        return ['line' => $row['line'], 'group' => $row['group'], 'which' => $this->numbers[$id] ?? $change['id'] ?? '', ...$pair, 'kind' => $kind];
    }

    /**
     * What a line is about, and only once when that stays the same; then what it says and what it would say. Empty: it is not there.
     *
     * @return array{about: string, old: string, new: string}
     */
    private function pair(string $id): array
    {
        [$old, $new] = [$this->was[$id]['line'] ?? null, $this->is[$id]['line'] ?? null];
        $about = static fn (array $line): string => implode(' · ', array_filter([$line['who'], $line['about']]));
        $says = static fn (?array $line): string => $line === null ? '' : implode(' · ', array_filter([$line['says'], $line['more'], $line['note']]));
        if ($new !== null && ($this->asked[$id] ?? '') === 'pick') {
            return ['about' => $about($new), 'old' => '', 'new' => $says($new)]; // a question had no answer before
        }
        if ($old !== null && $new !== null && $about($old) !== $about($new)) {
            // "First payment, 50%" and "First payment, 40%": the name holds a part of the value.
            $whole = static fn (array $line): string => implode(' · ', array_filter([$about($line), $says($line)]));

            return ['about' => '', 'old' => $whole($old), 'new' => $whole($new)];
        }

        return ['about' => $about($new ?? $old ?? ['who' => '', 'about' => '']), 'old' => $says($old), 'new' => $says($new)];
    }

    /** @param  array<string, mixed>  $change */
    private function named(array $change): string
    {
        $pair = $this->pair(self::lineOf($change));

        return implode(': ', array_filter([$pair['about'], ($change['kind'] ?? '') === 'remove' ? "\u{2212} ".$pair['old'] : $pair['new']]));
    }

    /** @param  array<string, mixed>  $change */
    private static function lineOf(array $change): string
    {
        $line = $change['line'] ?? '';

        return is_array($line) ? $line['id'] : $line;
    }

    /** @return array<string, array{line: Shown, group: string, title: string}> */
    private static function rows(PageLook $look): array
    {
        $rows = [];
        foreach ($look->groups() as $group) {
            foreach ($group['lines'] as $line) {
                $rows[$line['id']] = ['line' => $line, 'group' => $group['group'], 'title' => $group['title']];
            }
        }

        return $rows;
    }
}
