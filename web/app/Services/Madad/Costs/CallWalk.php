<?php

declare(strict_types=1);

namespace App\Services\Madad\Costs;

/**
 * Walks through a made-up call by its clock and asks, on paper, every question that Madad would ask: it builds the text
 * of each request, sees what of it the company's cache still has, and gives one line for each, as every part of Madad
 * writes it for a real one. No request leaves the machine, and no word of the call stands in a line.
 *
 * What makes a request happen and what stands in it follows docs/MADAD_CHECKS.md (2) and docs/MADAD_PACK.md (4). How many
 * tokens a text has and how long an answer is are guesses, in three sizes. All of it is "estimated".
 *
 * @phpstan-import-type Letters from PretendCache
 * @phpstan-import-type Line from TestCall
 *
 * @phpstan-type How array{level: string, guess: string, keep: string, warm: bool, values_in_file: bool}
 * @phpstan-type Asked array{at: int, kind: string, request: array<string, mixed>|null, line: array<string, mixed>}
 */
final class CallWalk
{
    public const LEVELS = ['needed' => 'When needed', 'every' => 'Every line'];

    /**
     * Three guesses. `plain` and `other`: letters for one token, in English and in other writings. `written`: how much is
     * written, against WRITES. One line in so many is `heard_again` or `translated_again`. One of their questions in so many is
     * `answered`: in five ordinary calls 43 of 235 had their answer in the file or in the call, and half of them wanted nothing
     * from us. `web`: questions to the web in an hour.
     */
    public const GUESSES = [
        'low' => ['plain' => 4.0, 'other' => 2.0, 'written' => 0.6, 'heard_again' => 50, 'translated_again' => 20, 'answered' => 10, 'web' => 0],
        'likely' => ['plain' => 3.5, 'other' => 1.5, 'written' => 1.0, 'heard_again' => 25, 'translated_again' => 10, 'answered' => 5, 'web' => 2],
        'high' => ['plain' => 3.0, 'other' => 1.0, 'written' => 2.0, 'heard_again' => 10, 'translated_again' => 5, 'answered' => 2, 'web' => 4],
    ];

    /** The other ways: how long the cache is kept, and whether it is kept alive when nobody asks. */
    public const HOW = ['level' => 'needed', 'guess' => 'likely', 'keep' => '5m', 'warm' => true, 'values_in_file' => false];

    /** The model of each step, and what goes with it (the plan's table of AI calls). */
    private const ASKS = [
        'first_look' => ['model' => 'claude-haiku-5-5', 'max_tokens' => 200, 'thinking' => ['type' => 'disabled'], 'output_config' => ['format' => ['type' => 'json_schema']]],
        'sentence' => ['model' => 'claude-opus-5-5', 'max_tokens' => 1000, 'stream' => true, 'output_config' => ['effort' => 'low']],
        'short_reply' => ['model' => 'claude-sonnet-5-6', 'max_tokens' => 1000, 'stream' => true, 'output_config' => ['effort' => 'low']],
        'answer' => ['model' => 'claude-opus-5-5', 'max_tokens' => 1000, 'stream' => true, 'output_config' => ['effort' => 'low'], 'tools' => [['type' => 'web_search']]],
        'translation' => ['model' => 'claude-haiku-5-5', 'max_tokens' => 400, 'thinking' => ['type' => 'disabled']],
        'before_call' => ['model' => 'claude-opus-5-5', 'max_tokens' => 2000, 'output_config' => ['effort' => 'medium', 'format' => ['type' => 'json_schema']]],
        'after_call' => ['model' => 'claude-opus-5-5', 'max_tokens' => 32000, 'output_config' => ['effort' => 'high', 'format' => ['type' => 'json_schema']]],
    ];

    /** Letters of the rules that stand in front, with the form of the answer: as long as those of our plan. */
    private const RULES = ['first_look' => 2_600, 'sentence' => 1_100, 'short_reply' => 900, 'answer' => 900, 'translation' => 1_000, 'before_call' => 1_600, 'after_call' => 2_400];

    /** Tokens of a likely answer, thinking counted; `after_call` for each minute of the call. */
    private const WRITES = ['first_look' => 80, 'sentence' => 260, 'short_reply' => 160, 'answer' => 420, 'translation' => 45, 'before_call' => 900, 'after_call' => 100, 'keep_warm' => 0];

    /** Milliseconds to the first word and to the last one. */
    private const TAKES = ['first_look' => [350, 410], 'sentence' => [1_000, 1_900], 'short_reply' => [700, 1_300], 'answer' => [3_900, 5_200], 'translation' => [350, 480],
        'before_call' => [2_000, 9_000], 'after_call' => [4_000, 48_000], 'keep_warm' => [400, 400]];

    /** The steps that ask again and again about the same file. */
    private const KEPT = ['first_look', 'sentence', 'short_reply'];

    private const LINES_BEFORE = 40;

    /** Tokens of the pages that a web search brings. */
    private const PAGES = 9_000;

    /** Nobody asked for so long: a small request keeps the cache alive. */
    private const KEEP_ALIVE_MS = 240_000;

    /** When the user opens the file, before the call. */
    private const OPENS_MS = -120_000;

    /** @param  Letters  $letters */
    public static function tokens(array $letters, string $guess = 'likely'): int
    {
        return (int) ceil($letters[0] / self::GUESSES[$guess]['plain'] + $letters[1] / self::GUESSES[$guess]['other']);
    }

    /**
     * One line for each request of a call, in the order of time.
     *
     * @param  How  $how
     * @return list<array<string, mixed>>
     */
    public static function lines(int|string $name, TestCall $call, TestFile $file, array $how): array
    {
        $asked = [...self::ears($call, $how), ...self::asks($call, $file, $how)];
        usort($asked, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
        $cache = new PretendCache;
        $lines = [['call' => $name, 'length_s' => round($call->seconds, 3)]];
        foreach (self::kept($asked, $file, $how, (int) ($call->seconds * 1000)) as $one) {
            $line = ['call' => $name, 'kind' => $one['kind'], ...$one['line'], 'at_ms' => $one['at'], 'how' => 'estimated'];
            $prompt = $one['request'] === null ? null : Prompt::of($one['request']);
            if ($prompt !== null) {
                [$first, $total] = self::TAKES[$one['kind']];
                $counts = $cache->ask($prompt, $one['at'], $first, self::tokens(...));
                $line = [...$line, 'model' => $one['request']['model'], ...array_map(static fn (array $letters): int => self::tokens($letters, $how['guess']), $counts),
                    'output' => $one['line']['output'] ?? self::writes($one['kind'], $how['guess']), 'first_ms' => $first, 'total_ms' => $total,
                    ...$how['keep'] === '1h' && $counts['written'] !== [0, 0] ? ['cache' => '1h'] : []];
                $line['input'] += $one['line']['input'] ?? 0;
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * The requests as they would go out, for echoledger:cache-check.
     *
     * @param  How  $how
     * @return list<array{call: int|string, kind: string, request: array<string, mixed>}>
     */
    public static function requests(int|string $name, TestCall $call, TestFile $file, array $how): array
    {
        $asked = array_filter(self::asks($call, $file, $how), static fn (array $one): bool => in_array($one['kind'], self::KEPT, true));

        return array_map(static fn (array $one): array => ['call' => $name, 'kind' => $one['kind'], 'request' => (array) $one['request']], array_values($asked));
    }

    /**
     * What is asked of a model that reads and writes.
     *
     * @param  How  $how
     * @return list<Asked>
     */
    private static function asks(TestCall $call, TestFile $file, array $how): array
    {
        $guess = self::GUESSES[$how['guess']];
        $end = (int) ($call->seconds * 1000);
        $asked = [self::ask('before_call', self::OPENS_MS, $how, $file->whole, 'Three sentences.')];
        $values = $said = [];
        $questions = 0;
        foreach ($call->lines as $n => $line) {
            $values = [...$values, ...$line['values']];
            $before = implode("\n", array_slice($said, -self::LINES_BEFORE));
            $said[] = ($line['me'] ? 'me: ' : 'them: ').$line['text'];
            $now = TestFile::json($how['values_in_file'] ? [] : $values);
            if ($line['matters']) {
                $topics = $file->forTheFirstLook($how['values_in_file'] ? $values : []);
                $asked[] = self::ask('first_look', $line['end'], $how, $topics, $now."\n".$before, $said[$n]);
            }
            $answers = ($line['asks'] && ++$questions % $guess['answered'] === 0) || $line['card'];
            $kind = $answers ? 'sentence' : ($how['level'] === 'every' && ! $line['me'] ? 'short_reply' : null);
            if ($kind !== null) {
                // It waits for the first look when there is one.
                $asked[] = self::ask($kind, $line['end'] + ($line['matters'] ? self::TAKES['first_look'][1] : 0), $how, $file->whole, $now."\n".$before, $said[$n], 'Why: '.str_repeat('reason ', 30));
            }
            if ($n % $guess['translated_again'] === $guess['translated_again'] - 1) {
                $asked[] = self::ask('translation', $line['end'], $how, null, $before === '' ? '-' : implode("\n", array_slice($said, -4)));
            }
        }
        $web = (int) round($guess['web'] * $end / 3_600_000);
        for ($i = 1; $i <= $web; $i++) {
            // Only our words, the question and the pages found: no file and no line of the call.
            $asked[] = self::ask('answer', intdiv($end * $i, $web + 1), $how, null, 'A question about a public fact.', more: ['input' => self::PAGES, 'searches' => 1]);
        }
        $asked[] = self::ask('after_call', $end + 5_000, $how, null, $file->forTheFirstLook()."\n".implode("\n", $said),
            more: ['output' => (int) ceil(self::writes('after_call', $how['guess']) * $call->seconds / 60)]);

        return $asked;
    }

    /**
     * Rules, then the file, then the mark, then what changes.
     *
     * @param  How  $how
     * @param  array<string, int>  $more
     * @return Asked
     */
    private static function ask(string $kind, int $at, array $how, ?string $file, string $said, string $new = '', string $why = '', array $more = []): array
    {
        $system = [['type' => 'text', 'text' => str_repeat('Rule. ', intdiv(self::RULES[$kind], 6))]];
        if ($file !== null) {
            $mark = ['type' => 'ephemeral', ...$how['keep'] === '1h' ? ['ttl' => '1h'] : []];
            // What is asked only once for a call is not kept: writing it would cost more.
            $system[] = ['type' => 'text', 'text' => $file, ...in_array($kind, self::KEPT, true) ? ['cache_control' => $mark] : []];
        }
        $content = array_map(static fn (string $text): array => ['type' => 'text', 'text' => $text], array_values(array_filter([$said, $new, $why], static fn (string $text): bool => $text !== '')));

        return ['at' => $at, 'kind' => $kind, 'request' => [...self::ASKS[$kind], 'system' => $system, 'messages' => [['role' => 'user', 'content' => $content]]], 'line' => $more];
    }

    /**
     * The same with the small requests that keep the cache alive: the first one when the user opens the file, then one when
     * nobody asked for four minutes. An hour's cache needs only the first.
     *
     * @param  list<Asked>  $asked
     * @param  How  $how
     * @return list<Asked>
     */
    private static function kept(array $asked, TestFile $file, array $how, int $end): array
    {
        if (! $how['warm']) {
            return $asked;
        }
        $more = [];
        foreach (self::KEPT as $kind) {
            $times = array_column(array_filter($asked, static fn (array $one): bool => $one['kind'] === $kind), 'at');
            if ($times === []) {
                continue;
            }
            $last = self::OPENS_MS;
            $more[] = self::small($kind, $last, $file, $how);
            foreach ([...$times, $end] as $at) {
                while ($how['keep'] === '5m' && $at - $last > self::KEEP_ALIVE_MS) {
                    $last += self::KEEP_ALIVE_MS;
                    $more[] = self::small($kind, $last, $file, $how);
                }
                $last = max($last, $at);
            }
        }
        $all = [...$more, ...$asked];
        usort($all, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return $all;
    }

    /**
     * Reads the file and answers nothing (`max_tokens: 0`). That is refused together with a fixed form of the answer: there
     * it is a real question with a short answer.
     *
     * @param  How  $how
     * @return Asked
     */
    private static function small(string $kind, int $at, TestFile $file, array $how): array
    {
        $one = self::ask($kind, $at, $how, $kind === 'first_look' ? $file->forTheFirstLook() : $file->whole, 'Small talk.');
        $answers = isset(self::ASKS[$kind]['output_config']['format']);

        return [...$one, 'kind' => 'keep_warm', 'line' => ['output' => $answers ? self::writes($kind, $how['guess']) : 0]];
    }

    /**
     * What is heard: both sides live, every line of the other person and ours with a number in the second ear, and a few
     * again by two more ears, with a judge.
     *
     * @param  How  $how
     * @return list<Asked>
     */
    private static function ears(TestCall $call, array $how): array
    {
        $put = static fn (int $at, string $step, string $model, array $line): array => ['at' => $at, 'kind' => $step, 'request' => null, 'line' => ['model' => $model, ...$line]];
        $asked = [$put(0, 'ear_1', 'soniox', ['sound_s' => round($call->seconds, 3), 'times' => 2])];
        $judged = (int) ceil(75 * self::GUESSES[$how['guess']]['written']);
        $numbers = 0;
        foreach ($call->lines as $line) {
            $sound = ['sound_s' => ($line['end'] - $line['at']) / 1000, 'names' => 4, 'answer' => []];
            if (! $line['me'] || $line['number']) {
                $asked[] = $put($line['end'], 'ear_2', 'mai-2.5', $sound);
            }
            if ($line['number'] && ++$numbers % self::GUESSES[$how['guess']]['heard_again'] === 0) {
                array_push($asked, $put($line['end'], 'listen_again', 'scribe-v3', $sound), $put($line['end'], 'listen_again', 'gpt-transcribe', $sound),
                    $put($line['end'], 'judge', 'gemini-3.8-flash', ['input' => 560, 'output' => $judged]), $put($line['end'], 'judge', 'gpt-6.3-astra', ['input' => 520, 'output' => $judged]));
            }
        }

        return $asked;
    }

    private static function writes(string $kind, string $guess): int
    {
        return (int) ceil(self::WRITES[$kind] * self::GUESSES[$guess]['written']);
    }
}
