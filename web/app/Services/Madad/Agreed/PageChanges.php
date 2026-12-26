<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

/**
 * What the other person wants to change, while they still collect it: a list of changes and the offered answers they picked. It
 * travels inside the page and nothing of it is saved before they send it (Page::ask), so every step reads and checks it again.
 *
 * There is no list that could not be sent: each one gives a page that Body takes. A line of the page has at most one change, and
 * a change that is taken out of the list takes those along that were only for it: nobody asks for a lower price without the
 * later day it was for.
 *
 * @phpstan-import-type Change from Body
 * @phpstan-import-type Value from Body
 */
final readonly class PageChanges
{
    /** So many changes one answer takes (Body). */
    public const MOST = 20;

    /** A longer list is refused before anything reads it. Twenty changes of 500 letters each are less. */
    private const BYTES = 64 * 1024;

    /** @var array<string, mixed> the page as they ask for it: their yes is for exactly this one */
    public array $body;

    /**
     * @param  list<Change>  $changes
     * @param  array<string, Value>  $picks  by the id of the question
     */
    private function __construct(public Page $page, public array $changes, public array $picks)
    {
        $ids = array_column($changes, 'id');
        if (count(array_unique($ids)) !== count($ids) || array_any($changes, static fn (array $change): bool => in_array($change['id'], $change['only_if'] ?? [], true) || array_diff($change['only_if'] ?? [], $ids) !== [])) {
            throw new Refused(Reason::BadCondition);
        }
        $this->body = Body::withChanges(Body::withPicks($page->body(), $picks), $changes);
    }

    /** @param  array<mixed>  $picks */
    public static function none(Page $page, array $picks = []): self
    {
        return new self($page, [], Body::picks($picks));
    }

    /**
     * The list as the page carried it; an empty text is an empty list.
     *
     * @param  array<mixed>  $picks
     */
    public static function read(Page $page, string $json, array $picks): self
    {
        if (strlen($json) > self::BYTES) {
            throw new Refused(Reason::TooMuch);
        }
        $changes = $json === '' ? [] : PageText::read($json);

        return self::of($page, is_array($changes) && array_is_list($changes) ? $changes : throw new Refused(Reason::UnknownChange), $picks);
    }

    /**
     * @param  list<mixed>  $changes
     * @param  array<mixed>  $picks
     */
    public static function of(Page $page, array $changes, array $picks): self
    {
        $changes = Body::changes($changes);
        $lines = array_filter(array_column($changes, 'line'), is_string(...));

        // Two wishes for one line: nobody could say which of them the owner accepts.
        return count(array_unique($lines)) === count($lines) ? new self($page, $changes, Body::picks($picks)) : throw new Refused(Reason::UnknownChange);
    }

    /** What [$person] asked for and what still stands there, to go on from it: a new list replaces the old one whole. */
    public static function sent(Page $page, string $person): self
    {
        $answer = $page->answerOf($person);

        return ($answer['what'] ?? null) === 'changes' ? new self($page, $answer['data']['changes'], $answer['data']['picks'] ?? []) : self::none($page);
    }

    public function json(): string
    {
        return $this->changes === [] ? '' : PageText::of($this->changes);
    }

    public function isSame(self $other): bool
    {
        return Body::same([$this->changes, array_values($this->picks), array_keys($this->picks)], [$other->changes, array_values($other->picks), array_keys($other->picks)]);
    }

    /** @return Change|null what is asked for the line [$line] of the page */
    public function ofLine(string $line): ?array
    {
        return array_find($this->changes, static fn (array $change): bool => $change['line'] === $line);
    }

    /** @return Change|null */
    public function find(string $id): ?array
    {
        return array_find($this->changes, static fn (array $change): bool => $change['id'] === $id);
    }

    /**
     * With one more change, or with [$change] in the place of the one it replaces: the change of the same line, or [$id].
     *
     * @param  array<string, mixed>  $change  without an id
     *
     * @throws NotClear when there are as many as one answer takes
     */
    public function with(array $change, ?string $id = null): self
    {
        $old = $id !== null ? $this->find($id) : (is_string($change['line'] ?? null) ? $this->ofLine($change['line']) : null);
        if ($old === null && count($this->changes) >= self::MOST) {
            throw new NotClear('too_many');
        }
        $change['id'] = $old['id'] ?? $this->free('c', array_column($this->changes, 'id'));
        if (is_array($change['line'] ?? null)) {
            $lines = [...array_column($this->page->body()['points'], 'id'), ...array_column(array_filter(array_column($this->changes, 'line'), is_array(...)), 'id')];
            $change['line']['id'] = is_array($old['line'] ?? null) ? $old['line']['id'] : $this->free('n', $lines);
        }
        $changes = $old === null ? [...$this->changes, $change] : array_map(static fn (array $one): array => $one['id'] === $old['id'] ? $change : $one, $this->changes);

        // Whoever changes the line of a question answers it so, and not with one of the offered days any more.
        return new self($this->page, Body::changes($changes), is_string($change['line'] ?? null) ? array_diff_key($this->picks, [$change['line'] => 0]) : $this->picks);
    }

    /** Without the change [$id] and those that were only for it. */
    public function without(string $id): self
    {
        $gone = [$id];
        do {
            $before = count($gone);
            foreach ($this->changes as $change) {
                if (! in_array($change['id'], $gone, true) && array_intersect($change['only_if'] ?? [], $gone) !== []) {
                    $gone[] = $change['id'];
                }
            }
        } while (count($gone) > $before);

        return new self($this->page, array_values(array_filter($this->changes, static fn (array $change): bool => ! in_array($change['id'], $gone, true))), $this->picks);
    }

    /** @param  Value|null  $value  one of the offered answers to the question [$line]; null: it stays open */
    public function withPick(string $line, ?array $value): self
    {
        $change = $this->ofLine($line);
        $list = $change === null ? $this : $this->without($change['id']);

        return new self($this->page, $list->changes, Body::picks([...array_diff_key($this->picks, [$line => 0]), ...($value === null ? [] : [$line => $value])]));
    }

    /** @param  list<string>  $taken */
    private function free(string $letter, array $taken): string
    {
        for ($n = 1; in_array($letter.$n, $taken, true); $n++);

        return $letter.$n;
    }
}
