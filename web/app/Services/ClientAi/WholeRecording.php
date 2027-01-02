<?php

declare(strict_types=1);

namespace App\Services\ClientAi;

use App\Support\LikelyTokens;

/**
 * One recording, as Ask reads all of it: in one go while that is cheap, else in parts, of which only the lines that matter
 * are given on. Nothing here is asked or stored; the words are always the recording's own.
 *
 * @phpstan-import-type Passage from PassageSearch
 */
final class WholeRecording
{
    /**
     * The most one reading has. Claude Haiku 5.5 costs five times as much above 100,000 tokens (ClaudeClientAi::LONG_PRICES);
     * the rest is for the instructions, the notes and the question.
     */
    private const READ_TOKENS = 90_000;

    /** What a line takes more when an answer can name it as its source: measured. */
    private const SOURCE_TOKENS = 18;

    /** So many lines before and after one that matters go with it. */
    private const AROUND = 2;

    /** With the lines around them an answer has about so many lines of a recording that was read in parts, */
    private const WITH_NEIGHBOURS = 160;

    /** and the lines that matter may have so many tokens: about 8 cents at the answering model's price. */
    private const ANSWER_TOKENS = 40_000;

    /** @var list<float> about how many tokens each line has, with its number and who speaks */
    private array $tokens;

    /**
     * @param  list<array<string, mixed>>  $segments  the lines of its transcript
     * @param  string|null  $spoken  its language
     */
    public function __construct(private readonly string $id, private readonly string $label, private readonly array $segments, ?string $spoken)
    {
        $this->tokens = array_map(fn (int $i): float => LikelyTokens::of($this->row($i), $spoken), array_keys($segments));
    }

    /** Whether one reading has room for all of it. */
    public function isOneRead(): bool
    {
        return $this->tokens() <= self::READ_TOKENS;
    }

    /**
     * About how many tokens one reading of all of it has, or of some of its lines.
     *
     * @param  list<int>|null  $lines
     */
    public function tokens(?array $lines = null): float
    {
        $tokens = $lines === null ? $this->tokens : array_intersect_key($this->tokens, array_flip($lines));

        return array_sum($tokens) + count($tokens) * self::SOURCE_TOKENS;
    }

    /** @return Passage all of it */
    public function passage(): array
    {
        return $this->lines(range(0, count($this->segments) - 1));
    }

    /** @return list<array{0: int, 1: int}> the first and the last line of each part */
    public function parts(): array
    {
        $parts = [];
        $used = 0.0;
        foreach ($this->tokens as $i => $tokens) {
            if ($parts === [] || $used + $tokens > self::READ_TOKENS) {
                $parts[] = [$i, $i];
                $used = 0.0;
            }
            $parts[count($parts) - 1][1] = $i;
            $used += $tokens;
        }

        return $parts;
    }

    /** The lines [$from] to [$to], numbered from 1 over the whole recording, with the time once a minute. */
    public function numbered(int $from, int $to): string
    {
        $out = '';
        $last = -1;
        foreach (range($from, $to) as $i) {
            $minute = intdiv($this->time($i), 60_000);
            $out .= ($minute === $last ? '' : '-- '.ClientWorkspace::clock($minute * 60_000)." --\n").$this->row($i);
            $last = $minute;
        }

        return $out;
    }

    /**
     * The lines [$lines] with the ones around them, each run of them a passage of its own, in the order they were said. All of
     * [$lines] come first, then [$also]; the ones around [$lines] only take the room that is left.
     *
     * @param  list<int>  $lines  the most important first
     * @param  list<int>  $also  lines that stand in the passages as well: the best pieces of the word search
     * @return array{0: list<Passage>, 1: bool} the passages, and whether every one of [$lines] is in them
     */
    public function around(array $lines, array $also = []): array
    {
        $want = [];
        $room = (float) self::ANSWER_TOKENS;
        $take = function (int $i) use (&$want, &$room): bool {
            $tokens = $this->tokens[$i] + self::SOURCE_TOKENS;
            if (isset($want[$i]) || $tokens > $room) {
                return isset($want[$i]);
            }
            $want[$i] = $i;
            $room -= $tokens;

            return true;
        };
        $isAll = true;
        foreach ($lines as $line) {
            $isAll = $take($line) && $isAll;
        }
        array_map($take, $also);
        foreach (range(1, self::AROUND) as $away) {
            foreach ($lines as $line) {
                foreach ([$line - $away, $line + $away] as $i) {
                    if (isset($want[$line], $this->segments[$i]) && count($want) < self::WITH_NEIGHBOURS) {
                        $take($i);
                    }
                }
            }
        }
        ksort($want);
        $runs = [];
        foreach ($want as $i) {
            isset($want[$i - 1]) ? $runs[count($runs) - 1][] = $i : $runs[] = [$i];
        }

        return [array_map($this->lines(...), $runs), $isAll];
    }

    /** @return list<array{0: int, 1: int}> when each line begins and ends, in ms */
    public function times(): array
    {
        return array_map(fn (int $i): array => [$this->time($i), $this->end($i)], array_keys($this->segments));
    }

    /**
     * @param  non-empty-list<int>  $lines
     * @return Passage
     */
    private function lines(array $lines): array
    {
        return [
            'kind' => 'call', 'id' => $this->id, 'label' => $this->label, 'title' => $this->label.' · '.ClientWorkspace::clock($this->time($lines[0])),
            'blocks' => array_map(fn (int $i): string => PassageSearch::line($this->segments[$i]), $lines),
            'where' => array_map($this->time(...), $lines), 'lines' => $lines, 'score' => 0.0, 'order' => 0,
        ];
    }

    private function row(int $i): string
    {
        return ($i + 1).' '.PassageSearch::speaker($this->segments[$i]).': '.preg_replace('/\s+/u', ' ', (string) ($this->segments[$i]['text'] ?? ''))."\n";
    }

    private function time(int $i): int
    {
        return (int) ($this->segments[$i]['start_ms'] ?? 0);
    }

    private function end(int $i): int
    {
        return (int) ($this->segments[$i]['end_ms'] ?? $this->time($i));
    }
}
