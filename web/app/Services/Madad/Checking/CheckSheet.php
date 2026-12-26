<?php

declare(strict_types=1);

namespace App\Services\Madad\Checking;

use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageDay;
use App\Services\Madad\Agreed\PageLook;
use App\Services\Madad\Agreed\PageMoney;

/**
 * The white page of "Check" in one language: each line as the other person will read it (PageLook, the class of their own page), and
 * at their places the lines that wait for an answer. What only the owner may see stands beside it, never in the words of a line.
 *
 * @phpstan-import-type Checked from CheckPage
 * @phpstan-import-type Shown from PageLook
 * @phpstan-import-type Value from \App\Services\Madad\Agreed\Draft\Point
 *
 * @phpstan-type Row array{line: Checked, shown: Shown, isReady: bool}
 */
final class CheckSheet
{
    /** @var array<string, string> the page's own words */
    public readonly array $words;

    public function __construct(private readonly CheckPage $check, private readonly string $language)
    {
        $all = require resource_path('views/agreement/words.php');
        $this->words = $all[$language] ?? $all['en'];
    }

    /** @return list<array{group: string, title: string, rows: non-empty-list<Row>}> */
    public function groups(): array
    {
        $page = $this->check->page();
        $shown = $page === null ? [] : $this->shown($page);
        $groups = [];
        foreach (CheckPage::ORDER as $group) {
            $rows = [];
            foreach ($this->check->lines() as $line) {
                if ($line['group'] === $group && ! $line['out']) {
                    $rows[] = ['line' => $line, 'shown' => $shown[$line['id']] ?? $this->alone($line), 'isReady' => CheckPage::isReady($line)];
                }
            }
            if ($rows !== []) {
                $groups[] = ['group' => $group, 'title' => $this->words[$group === 'terms' ? 'more_points' : 'group_'.$group], 'rows' => $rows];
            }
        }

        return $groups;
    }

    /** "Our call on Tuesday 5 January 2027, 10:00 AM in Riyadh" as the page says it; empty while there is no page. */
    public function call(): string
    {
        $page = $this->check->page() ?? array_find(array_map($this->check->alone(...), $this->check->lines()), static fn (?Page $one): bool => $one !== null);

        return $page === null ? '' : str_replace(':when', new PageLook($page, 'them', $this->language)->call(), $this->words['our_call']);
    }

    /** @param  Checked  $line */
    public function name(array $line, string $language): string
    {
        $in = static fn (array $words): string => $words[$language] ?? $words['en'] ?? array_values($words)[0] ?? '';

        return $in($line['label']) ?: $in($line['text']);
    }

    /**
     * An answer to tap, as its owner reads it: "5,000 SAR", "Thursday 7 January 2027", "50%, Website".
     *
     * @param  Value  $value
     */
    public function answer(array $value, string $language): string
    {
        $of = isset($value['of']) ? array_find($this->check->lines(), static fn (array $line): bool => $line['id'] === $value['of']) : null;
        $parts = [
            isset($value['money'], $value['unit']) ? PageMoney::write($value['money'], $value['unit'], $language) : '',
            isset($value['percent']) ? $value['percent'].'%' : '',
            $of === null ? '' : implode(' · ', array_filter([$this->name($of, $language), isset($of['value']['money'], $of['value']['unit']) ? PageMoney::write($of['value']['money'], $of['value']['unit'], $language) : ''])),
            isset($value['date']) ? PageDay::write($value['date'], $language) : '',
            $value['time'] ?? '',
        ];

        return implode($language === 'en' ? ', ' : '، ', array_map(static fn (string $part): string => $language === 'en' ? $part : "\u{2068}{$part}\u{2069}", array_filter($parts, static fn (string $part): bool => $part !== '')));
    }

    /** @return array<string, Shown> by id */
    private function shown(Page $page): array
    {
        return array_column(array_merge(...array_column(new PageLook($page, 'them', $this->language)->groups(), 'lines')), null, 'id');
    }

    /**
     * @param  Checked  $line
     * @return Shown
     */
    private function alone(array $line): array
    {
        $page = $this->check->alone($line);

        return $page === null ? ['id' => $line['id'], 'who' => '', 'about' => '', 'says' => $this->name($line, $this->language), 'more' => '', 'note' => '', 'added' => $line['tag'], 'offered' => [], 'days' => false]
            : $this->shown($page)[$line['id']];
    }
}
