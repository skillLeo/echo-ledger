<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

/** Something of the call that does not stand on the page, with the reason. Only its owner sees it. The words are ours, cut out of the call. */
final readonly class LeftOut
{
    public function __construct(public string $ref, public string $words, public ?string $side, public int $startMs, public Problem $why, public ?string $factId = null) {}

    /** @return array{ref: string, words: string, side: string|null, start_ms: int, why: string, fact: string|null} */
    public function toArray(): array
    {
        return ['ref' => $this->ref, 'words' => $this->words, 'side' => $this->side, 'start_ms' => $this->startMs, 'why' => $this->why->value, 'fact' => $this->factId];
    }

    /**
     * In the order of the call, one line for the same words, and no more than somebody reads. What was only talked about gives way first:
     * the other reasons say that something can be wrong.
     *
     * @param  list<self>  $all
     * @return list<self>
     */
    public static function tidy(array $all, int $most): array
    {
        usort($all, static fn (self $a, self $b): int => $a->startMs <=> $b->startMs);
        $once = [];
        foreach ($all as $one) {
            $once[$one->ref.' '.Said::squeezed($one->words)] ??= $one;
        }

        $isTalk = static fn (self $one): bool => $one->why === Problem::NotAgreed;
        $room = $most - count(array_filter($once, static fn (self $one): bool => ! $isTalk($one)));

        return array_slice(array_values(array_filter($once, static function (self $one) use ($isTalk, &$room): bool {
            return ! $isTalk($one) || $room-- > 0;
        })), 0, $most);
    }
}
