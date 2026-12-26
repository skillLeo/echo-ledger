<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

/**
 * What is new on a page for somebody who saw an earlier version of it (docs/MADAD_API.md, AG-09): only the lines that read
 * differently now, against the last version this person really had on a screen or answered. Two versions may have gone out since
 * then, so it is never simply the one before. Whoever saw none reads the whole page.
 *
 * Lines are compared as they are read and not only as they are saved: "50% of the price" is the same line under a new price, and
 * another amount.
 *
 * @phpstan-type News array{id: string, about: string, old: string, new: string}
 */
final readonly class PageNews
{
    /** @param  list<News>  $lines */
    private function __construct(public array $lines, public bool $isAnswer) {}

    /** The news of [$page] for [$person] in [$lang]; null when they never saw an earlier version. */
    public static function of(Page $page, string $person, string $lang): ?self
    {
        $seen = 0;
        $isAnswer = false;
        foreach ($page->events() as $event) {
            if ($event['who'] === $person && $event['version'] < $page->version()) {
                $seen = max($seen, $event['version']);
            }
            $isAnswer = $event['version'] === $page->version() && $event['what'] === 'replied' || $isAnswer;
        }
        if ($seen === 0) {
            return null;
        }
        $was = self::read(Page::draft($page->versions()[$seen - 1], $page->owner, $page->others, $page->kind), $person, $lang);
        $lines = [];
        foreach ($now = self::read($page, $person, $lang) as $id => [$about, $says]) {
            if (! isset($was[$id]) || $was[$id] !== [$about, $says]) {
                $lines[] = ['id' => (string) $id, 'about' => $about, 'old' => $was[$id][1] ?? '', 'new' => $says];
            }
        }
        foreach (array_diff_key($was, $now) as $id => [$about, $says]) {
            $lines[] = ['id' => (string) $id, 'about' => $about, 'old' => $says, 'new' => ''];
        }

        return new self($lines, $isAnswer);
    }

    /** @return array<string, array{string, string}> what each line is about and what it says, by its id, in the order of the page */
    private static function read(Page $page, string $person, string $lang): array
    {
        $lines = [];
        foreach ((new PageLook($page, $person, $lang))->groups() as $group) {
            foreach ($group['lines'] as $line) {
                $lines[$line['id']] = [implode(' · ', array_filter([$line['who'], $line['about']])), implode(' · ', array_filter([$line['says'], $line['more'], $line['note'], ...$line['offered']]))];
            }
        }

        return $lines;
    }
}
