<?php

declare(strict_types=1);

namespace App\Services\Madad\Costs;

/**
 * Two requests of the same kind, one after the other in one call: does the second one read from the cache what the first
 * one put there? If not, it says at which letter they begin to differ. One changed letter before the mark, a time or a
 * counter, and the whole file of the person is paid anew with every request, without any error.
 *
 * @phpstan-type Difference array{why: string|null, place: string|null, letter: int|null, kept: int, lost: int, short: bool}
 */
final class CacheCheck
{
    /** Why the second one does not read all of it. */
    public const WHY = [
        'text' => 'something changes before the cache mark',
        'setting' => 'it asks in another way, and that starts the cache anew',
        'no_mark' => 'the first one has no cache mark, so nothing was kept',
        'mark_gone' => 'the second one has no cache mark at this place or in the 20 blocks from it, so it does not look there',
    ];

    /**
     * `kept` and `lost`: about how many tokens before the first one's last mark are read again, and how many are paid anew.
     * `short`: so little stands before the mark that Claude keeps nothing of it.
     *
     * @return Difference
     */
    public static function between(Prompt $first, Prompt $second): array
    {
        $marks = $first->marks();
        if ($marks === []) {
            return ['why' => 'no_mark', 'place' => null, 'letter' => null, 'kept' => 0, 'lost' => $first->tokens(count($first->parts)), 'short' => false];
        }
        $last = $marks[count($marks) - 1];
        $all = $first->tokens($last + 1);
        $short = $all < Prompt::SHORTEST;
        $other = array_key_first(array_diff_assoc($first->settingsFor($last), $second->settings));
        if ($other !== null) {
            return ['why' => 'setting', 'place' => $other, 'letter' => null, 'kept' => 0, 'lost' => $all, 'short' => $short];
        }
        [$part, $letter] = self::differ($first->parts, $second->parts, $last);
        // What stands up to a mark before the difference is still read, when the second one has a mark there too.
        $read = array_filter($marks, static fn (int $mark): bool => ($part === null || $mark < $part) && self::looksAt($second, $mark));
        $kept = $read === [] ? 0 : $first->tokens(max($read) + 1);
        $why = match (true) {
            $part !== null => 'text',
            ! in_array($last, $read, true) => 'mark_gone',
            default => null,
        };

        return ['why' => $why, 'place' => $why === null ? null : $first->parts[$part ?? $last]['place'], 'letter' => $why === 'text' ? $letter : null,
            'kept' => $kept, 'lost' => $all - $kept, 'short' => $short];
    }

    /**
     * The first part up to number [$last] that is not the same in both, and the letter in it, counted from 1.
     *
     * @param  list<array{place: string, text: string}>  $first
     * @param  list<array{place: string, text: string}>  $second
     * @return array{0: int|null, 1: int|null}
     */
    private static function differ(array $first, array $second, int $last): array
    {
        for ($i = 0; $i <= $last; $i++) {
            $a = $first[$i]['text'];
            $b = $second[$i]['text'] ?? '';
            if (! isset($second[$i]) || $first[$i]['place'] !== $second[$i]['place']) {
                return [$i, 1];
            }
            if ($a !== $b) {
                // Where two texts are the same, "or else" of their bytes is zero. A letter that differs in its second byte counts whole.
                return [$i, mb_strlen(mb_strcut($a, 0, strspn($a ^ $b, "\0"))) + 1];
            }
        }

        return [null, null];
    }

    /** A request looks back from each of its marks, 20 blocks far. */
    private static function looksAt(Prompt $prompt, int $part): bool
    {
        $block = $prompt->parts[$part]['block'];
        foreach ($prompt->marks() as $mark) {
            $ahead = $prompt->parts[$mark]['block'] - $block;
            if ($ahead >= 0 && $ahead < Prompt::LOOKS_BACK) {
                return true;
            }
        }

        return false;
    }
}
