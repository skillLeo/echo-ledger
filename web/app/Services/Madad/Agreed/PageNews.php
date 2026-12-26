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
 * @phpstan-type News array{id: string, about: string, old: string, new: string, isAnswered: bool}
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
        foreach ($now = self::read($page, $person, $lang) as $id => $line) {
            if (! isset($was[$id]) || $was[$id] !== $line) {
                // A question with answers to pick from has its answer now: nothing of it was taken away. It may be another one than this
                // person gave, or somebody else's, so it is never called theirs.
                $isAnswered = ($was[$id]['offered'] ?? '') !== '' && $line['offered'] === '';
                $lines[] = ['id' => (string) $id, 'about' => $line['about'], 'old' => $isAnswered ? '' : self::says($was[$id] ?? null), 'new' => $isAnswered ? $line['value'] : self::says($line), 'isAnswered' => $isAnswered];
            }
        }
        foreach (array_diff_key($was, $now) as $id => $line) {
            $lines[] = ['id' => (string) $id, 'about' => $line['about'], 'old' => self::says($line), 'new' => '', 'isAnswered' => false];
        }

        return new self($lines, $isAnswer);
    }

    /** @param  array{about: string, value: string, says: string, offered: string}|null  $line */
    private static function says(?array $line): string
    {
        return $line === null ? '' : implode(' · ', array_filter([$line['says'], $line['offered']]));
    }

    /** @return array<string, array{about: string, value: string, says: string, offered: string}> each line as it is read, by its id, in the order of the page */
    private static function read(Page $page, string $person, string $lang): array
    {
        $lines = [];
        foreach ((new PageLook($page, $person, $lang))->groups() as $group) {
            foreach ($group['lines'] as $line) {
                $lines[$line['id']] = ['about' => implode(' · ', array_filter([$line['who'], $line['about']])),
                    'value' => $line['says'], 'says' => implode(' · ', array_filter([$line['says'], $line['more'], $line['note']])), 'offered' => implode(' · ', $line['offered'])];
            }
        }

        return $lines;
    }
}
