<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

/** A place in a line, `[from, to)` in characters, where one or more topics are named. */
final readonly class Named
{
    /** @param  non-empty-list<NamedTopic>  $topics */
    public function __construct(public int $from, public int $to, public array $topics) {}

    /** The topic itself, or one that shares a name with it. */
    public function is(NamedTopic $topic): bool
    {
        return array_any($this->topics, static fn (NamedTopic $one): bool => $one === $topic || $topic->hasAny($one->all()));
    }

    /** All topics it can mean are of these kinds. */
    public function isOf(string ...$kinds): bool
    {
        return array_all($this->topics, static fn (NamedTopic $one): bool => in_array($one->kind, $kinds, true));
    }
}
