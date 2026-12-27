<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

/**
 * What is new on a page for somebody who saw an earlier version of it (docs/MADAD_API.md, AG-09): the lines that read differently
 * now, against the last version this person really had on a screen or answered, and what became of each of their own wishes. Two
 * versions may have gone out since then, so it is never simply the one before. Whoever saw none reads the whole page.
 *
 * Lines are compared as they are read and not only as they are saved: "50% of the price" is the same line under a new price, and
 * another amount. "As you asked" stands only where the page now says exactly what they asked for: it is read from the page, never
 * from the button the owner pressed. What somebody else asked for, and what the owner wrote to them, is not in it.
 *
 * @phpstan-type Read array{about: string, value: string, says: string, offered: string, raw: array<string, mixed>}
 * @phpstan-type News array{id: string, about: string, old: string, new: string, stays: string, tag: ''|'as_asked'|'not_as_asked'|'your_pick'|'news_pick'|'new_line'}
 */
final readonly class PageNews
{
    /** So many letters of a fingerprint name one version. */
    private const ENOUGH = 16;

    /**
     * @param  list<News>  $lines
     * @param  bool  $isAnswer  the owner answered what this person asked for
     * @param  bool  $hasNew  a line reads differently; else only their wishes stand here
     * @param  string  $note  what the owner wrote to them with it
     */
    private function __construct(public array $lines, public bool $isAnswer, public bool $hasNew, public string $note) {}

    /**
     * The news of [$page] for [$person] in [$lang]; null when they never saw an earlier version.
     *
     * @param  string  $read  how the fingerprint of the text begins that this browser had open, when it was another one: they saw that too
     */
    public static function of(Page $page, string $person, string $lang, string $read = ''): ?self
    {
        $seen = strlen($read) < self::ENOUGH ? 0 : 1 + (int) (array_find_key(array_slice($page->versions(), 0, -1),
            static fn (array $body): bool => str_starts_with(Page::draft($body, $page->owner, $page->others, $page->kind)->fingerprint(), $read)) ?? -1);
        foreach ($page->events() as $event) {
            if ($event['who'] === $person && $event['version'] < $page->version()) {
                $seen = max($seen, $event['version']);
            }
        }
        if ($seen === 0) {
            return null;
        }
        $before = Page::draft($page->versions()[$seen - 1], $page->owner, $page->others, $page->kind);
        [$was, $now] = [self::read($before, $person, $lang), self::read($page, $person, $lang)];
        ['wishes' => $wishes, 'picks' => $picks, 'wished' => $wished, 'note' => $note, 'isAnswer' => $isAnswer] = self::answered($page, $before, $person, $seen, $lang);

        $lines = [];
        $hasNew = false;
        foreach ($now + $was + array_intersect_key($wished, $wishes) as $id => $line) {
            $id = (string) $id;
            [$old, $new] = [$was[$id] ?? null, $now[$id] ?? null];
            $isNew = self::isOther($old, $new);
            if (! $isNew && ! isset($wishes[$id])) {
                continue;
            }
            $hasNew = $hasNew || $isNew;
            // A question with answers to pick from has its answer now: nothing of it was taken away. It may be another one than this
            // person gave, or somebody else's, so it is called theirs only when it is.
            $isAnswered = $isNew && ($old['offered'] ?? '') !== '' && $new !== null && $new['offered'] === '';
            $isWished = ! self::isOther($wished[$id] ?? null, $new);
            // Their day was taken, and an amount beside it is counted from another price than theirs: then it is called neither.
            $isHalf = ! $isWished && $new !== null && Body::same($wished[$id]['raw'] ?? null, $new['raw']);
            $lines[] = [
                'id' => $id,
                // A wish that is on no page is known by its own words.
                'about' => $new === null && $old === null ? implode(' · ', array_filter([$line['about'], $line['says']])) : $line['about'],
                'old' => ! $isNew || $isAnswered ? '' : self::says($old),
                'new' => ! $isNew ? '' : ($isAnswered ? $new['value'] : self::says($new)),
                'stays' => $isNew ? '' : self::says($new),
                'tag' => match (true) {
                    isset($wishes[$id]) && ! $isHalf => $isWished ? 'as_asked' : 'not_as_asked',
                    isset($picks[$id]) && $isWished => 'your_pick',
                    $isAnswered => 'news_pick',
                    $old === null => 'new_line',
                    default => '',
                },
            ];
        }

        return new self($lines, $isAnswer, $hasNew, $note);
    }

    /**
     * What the owner answered to the wishes of [$person] since version [$seen], and the page as they had wished it.
     *
     * @return array{wishes: array<string, true>, picks: array<string, mixed>, wished: array<string, Read>, note: string, isAnswer: bool} wishes and picks by the id of their line
     */
    private static function answered(Page $page, Page $before, string $person, int $seen, string $lang): array
    {
        $none = ['wishes' => [], 'picks' => [], 'wished' => [], 'note' => '', 'isAnswer' => false];
        try {
            foreach ($page->events() as $event) {
                if ($event['what'] !== 'replied' || $event['version'] <= $seen) {
                    continue;
                }
                $answer = $page->said($event['n'])['data'] ?? [];
                $asked = isset($answer['to'][$person]) ? $page->said($answer['to'][$person])['data'] ?? [] : [];
                if ($asked === []) {
                    continue;
                }
                $list = PageChanges::of($before, $asked['changes'] ?? [], $asked['picks'] ?? []);
                $lines = array_map(static fn (array $change): string => is_string($change['line']) ? $change['line'] : $change['line']['id'], $list->changes);

                return ['wishes' => array_fill_keys($lines, true), 'picks' => $list->picks, 'wished' => self::read(Page::draft($list->body, $page->owner, $page->others, $page->kind), $person, $lang),
                    // It was written about the version it went with. Over a later one it could say what is not true any more.
                    'note' => $event['version'] === $page->version() ? (string) ($answer['note'] ?? '') : '', 'isAnswer' => true];
            }
        } catch (Refused) {
            // An old answer is not the one that was saved: nothing is said about it. The lines themselves are compared all the same.
        }

        return $none;
    }

    /**
     * @param  Read|null  $one
     * @param  Read|null  $other
     */
    private static function isOther(?array $one, ?array $other): bool
    {
        return $one === null || $other === null ? $one !== $other : array_diff_key($one, ['raw' => 0]) !== array_diff_key($other, ['raw' => 0]);
    }

    /** @param  Read|null  $line */
    private static function says(?array $line): string
    {
        return $line === null ? '' : implode(' · ', array_filter([$line['says'], $line['offered']]));
    }

    /** @return array<string, Read> each line as it is read, by its id, in the order of the page */
    private static function read(Page $page, string $person, string $lang): array
    {
        $raw = array_column($page->body()['points'], null, 'id');
        $lines = [];
        foreach ((new PageLook($page, $person, $lang))->groups() as $group) {
            foreach ($group['lines'] as $line) {
                $lines[$line['id']] = ['about' => implode(' · ', array_filter([$line['who'], $line['about']])),
                    'value' => $line['says'], 'says' => implode(' · ', array_filter([$line['says'], $line['more'], $line['note']])), 'offered' => implode(' · ', $line['offered']), 'raw' => $raw[$line['id']] ?? []];
            }
        }

        return $lines;
    }
}
