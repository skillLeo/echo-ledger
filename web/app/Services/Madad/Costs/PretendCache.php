<?php

declare(strict_types=1);

namespace App\Services\Madad\Costs;

/**
 * The company's cache, played: what of a request is read from it, what is written into it, and what is new
 * (https://platform.claude.com/docs/en/build-with-claude/prompt-caching, read on 25 December 2026). An entry is there
 * from the first word of the answer that wrote it, and lives five minutes or an hour from the start of the last request
 * that used it. It is kept for the very same letters and settings only.
 *
 * @phpstan-type Letters array{0: int, 1: int}
 */
final class PretendCache
{
    private const LIVES_MS = ['5m' => 300_000, '1h' => 3_600_000];

    /** @var array<string, array{from: int, until: int, lives: int}> */
    private array $kept = [];

    /** @var array<string, Letters> */
    private static array $counted = [];

    /**
     * How many letters of a request, plain ones and others, are new, read again and written.
     *
     * @param  callable(Letters): int  $tokens  says whether something is long enough to be kept
     * @return array{input: Letters, cached: Letters, written: Letters}
     */
    public function ask(Prompt $prompt, int $atMs, int $firstMs, callable $tokens): array
    {
        $hash = '';
        $upTo = $names = $ends = [];
        $sum = [0, 0];
        foreach ($prompt->parts as $i => $part) {
            $sum = self::plus($sum, self::letters($part['text']));
            $hash = hash('xxh128', $hash.$part['place'].hash('xxh128', $part['text']));
            $upTo[$i] = $sum;
            $names[$i] = $hash.json_encode($prompt->settingsFor($i));
            $ends[$part['block']] = $i;
        }
        $marks = array_values(array_filter($prompt->marks(), static fn (int $mark): bool => $tokens($upTo[$mark]) >= Prompt::SHORTEST));
        $read = -1;
        foreach ($marks as $mark) {
            for ($block = $prompt->parts[$mark]['block'], $back = 0; $block > 0 && $back < Prompt::LOOKS_BACK; $block--, $back++) {
                $entry = $this->kept[$names[$ends[$block]]] ?? null;
                if ($entry !== null && $entry['from'] <= $atMs && $atMs < $entry['until']) {
                    $this->kept[$names[$ends[$block]]]['until'] = $atMs + $entry['lives'];
                    $read = max($read, $ends[$block]);
                    break;
                }
            }
        }
        foreach ($marks as $mark) {
            if ($mark > $read) {
                $lives = self::LIVES_MS[$prompt->parts[$mark]['mark'] ?? '5m'];
                $this->kept[$names[$mark]] = ['from' => $atMs + $firstMs, 'until' => $atMs + $lives, 'lives' => $lives];
            }
        }
        $cached = $read < 0 ? [0, 0] : $upTo[$read];
        $written = $marks === [] || max($marks) <= $read ? [0, 0] : self::plus($upTo[max($marks)], $cached, -1);

        return ['input' => self::plus(self::plus($sum, $cached, -1), $written, -1), 'cached' => $cached, 'written' => $written];
    }

    /**
     * Plain letters, and those of other writings: they cost a different number of tokens.
     *
     * @return Letters
     */
    public static function letters(string $text): array
    {
        return self::$counted[hash('xxh128', $text)] ??= (static function () use ($text): array {
            $all = mb_strlen($text);
            $plain = strlen((string) preg_replace('/[^\x00-\x7F]+/u', '', $text));

            return [$plain, $all - $plain];
        })();
    }

    /**
     * @param  Letters  $a
     * @param  Letters  $b
     * @return Letters
     */
    private static function plus(array $a, array $b, int $times = 1): array
    {
        return [$a[0] + $b[0] * $times, $a[1] + $b[1] * $times];
    }
}
