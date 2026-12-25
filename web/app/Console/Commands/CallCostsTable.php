<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Madad\Costs\CallCosts;
use Illuminate\Console\Command;

/**
 * What the AI of a call costs, from the answers of test calls: seconds, tokens, cache reads and dollars of one answer,
 * of each call and of an hour, for every step. Without a file it takes a made-up hour (resources/madad/made-up-hour.jsonl):
 * its counts are guesses, its prices are real.
 *
 * A file has one JSON object in each line:
 *
 *   {"call": 1, "length_s": 1800}
 *   {"call": 1, "step": "first_look", "model": "claude-haiku-5-5", "ms": 410, "answer": {...}}
 *   {"call": 1, "step": "sentence", "model": "claude-opus-5-5", "ms": 2100, "first_ms": 900, "answer": "event: ..."}
 *   {"call": 1, "step": "ear_2", "model": "mai-2.5", "sound_s": 6.2, "names": 3, "answer": {"ms": 640}}
 *   {"call": 1, "step": "ear_1", "model": "soniox", "sound_s": 1800}
 *
 * or the line that every part of Madad writes for a request, with `kind` for the step:
 *
 *   {"call": 1, "kind": "first_look", "model": "claude-haiku-5-5", "at_ms": 62400, "input": 900, "cached": 2400,
 *    "written": 0, "output": 80, "first_ms": 300, "total_ms": 410, "micro_usd": 154, "how": "estimated"}
 *
 * - `answer` is the company's whole answer, or its stream as text, or what `madad-clip` printed for a clip, or
 *   {"error": "timeout"} (the words of `madad-clip`) when none came. Only its counts are read.
 * - `length_s` is how long the call was. Without it, the call is not in the hour.
 * - `sound_s` is the length of a clip, with the count of `names` that went with it; the price `madad-clip` printed counts
 *   first. For `ear_1` it is the sound of one side; two sides are two lines. `"translates": false` is captions alone.
 * - `times`: the same line so many times. `how`: measured (when left out), counted or estimated.
 * - `micro_usd` counts only for a request without tokens (a clip, a judge); with tokens the price list decides.
 * - `speed` ("fast"), `cache` ("1h") and `searches` belong to a line without an answer; an answer says them itself.
 *
 * It prints no word of an answer, no name of a call, a model or a file that is not in our own lists.
 */
final class CallCostsTable extends Command
{
    protected $signature = 'echoledger:call-costs {file?* : The answers, one JSON object in each line; a made-up hour when left out}
        {--engines= : The list of the speech engines, as "madad-clip --list" prints it; resources/madad/engines.jsonl when left out}';

    protected $description = 'Shows what the AI of test calls takes and costs: seconds, tokens, cache reads and dollars for each step, call and hour';

    private const TOKENS = ['New tokens', 'From cache', 'Into cache', 'Written'];

    public function handle(CallCosts $costs): int
    {
        $list = $this->option('engines');
        $list = is_string($list) && $list !== '' ? $list : resource_path('madad/engines.jsonl');
        if (is_file($list)) {
            $costs->engines((string) file_get_contents($list));
        } else {
            $this->warn('Without the list of the speech engines: their names, and the prices of judges, are missing.');
        }

        /** @var list<string> $files */
        $files = (array) $this->argument('file');
        if ($files === []) {
            $this->info('A made-up hour. The counts are guesses, the prices are real.');
            $files = [resource_path('madad/made-up-hour.jsonl')];
        }
        $whole = $this->read($costs, $files);
        if ($costs->calls() === []) {
            $this->error('There is no answer to count.');

            return self::FAILURE;
        }
        $this->oneAnswer($costs);
        $this->eachCall($costs);
        $this->oneHour($costs);
        $this->notes($costs);

        return $whole ? self::SUCCESS : self::FAILURE;
    }

    /** @param  list<string>  $files */
    private function read(CallCosts $costs, array $files): bool
    {
        $whole = true;
        foreach ($files as $i => $path) {
            $file = is_file($path) ? @fopen($path, 'rb') : false;
            if ($file === false) {
                $this->error('File '.($i + 1).' cannot be read.');
                $whole = false;

                continue;
            }
            for ($number = 1; ($line = fgets($file)) !== false; $number++) {
                $problem = trim($line) === '' ? null : $costs->add($line);
                if ($problem !== null) {
                    $this->error('File '.($i + 1).", line {$number}: it ".CallCosts::PROBLEMS[$problem].'. Left out.');
                    $whole = false;
                }
            }
            fclose($file);
        }

        return $whole;
    }

    private function oneAnswer(CallCosts $costs): void
    {
        $rows = [];
        foreach ($costs->rows() as $row) {
            $each = max(1, $row['answers']);
            $rows[] = [$row['step'], $row['model'], number_format($row['answers']), $row['none'] > 0 ? number_format($row['none']) : '',
                self::seconds($row['half_ms']), self::seconds($row['most_ms']), self::seconds($row['first_ms']),
                ...array_map(static fn (int $n): string => self::count($n / $each), array_values($row['tokens'])),
                self::dollars($row['micros'] / $each, $row['short'], 5), $row['how']];
        }
        $this->line('One answer, on average');
        $this->table(['Step', 'Model', 'Answers', 'None came', 'Half within', '95 of 100 within', 'First words, 95 of 100', ...self::TOKENS, 'US$', 'Counts are'], $rows);
    }

    private function eachCall(CallCosts $costs): void
    {
        $rows = [];
        foreach ($costs->calls() as $call) {
            $sum = CallCosts::total($costs->rows($call));
            $length = $costs->length($call);
            $rows[] = ["Call {$call}", $length === null ? 'not said' : number_format($length / 60, 1), number_format($sum['answers']),
                ...array_map(self::count(...), array_values($sum['tokens'])),
                self::dollars($sum['micros'], $sum['short'], 3),
                $length === null ? '' : self::dollars($sum['micros'] * 3600 / $length, $sum['short'], 3)];
        }
        $this->line('Each call');
        $this->table(['Call', 'Minutes', 'Answers', ...self::TOKENS, 'US$', 'US$ an hour'], $rows);
    }

    private function oneHour(CallCosts $costs): void
    {
        $hours = $costs->hours();
        if ($hours <= 0.0) {
            $this->warn('No call says how long it was, so there is no hour to show.');

            return;
        }
        $rows = [];
        $all = $costs->rows(timed: true);
        foreach ([...$all, ['step' => 'Together', 'model' => '', ...CallCosts::total($all)]] as $row) {
            $rows[] = [$row['step'], $row['model'], self::count($row['answers'] / $hours),
                ...array_map(static fn (int $n): string => self::count($n / $hours), array_values($row['tokens'])),
                self::dollars($row['micros'] / $hours, $row['short'], 3),
                match (true) {
                    $row['fast'] !== null => self::dollars($row['fast'] / $hours, $row['short'], 3),
                    $row['step'] === CallCosts::STEPS[CallCosts::FAST_STEP] => 'no price in the list',
                    default => '',
                }, $row['how']];
        }
        $this->line('One hour of a call, from '.number_format($hours, 1).' hours');
        $this->table(['Step', 'Model', 'Answers', ...self::TOKENS, 'US$', 'US$ with What to say in fast mode', 'Counts are'], $rows);
    }

    private function notes(CallCosts $costs): void
    {
        foreach ($costs->cold() as $one) {
            $this->warn("{$one['step']} ({$one['model']}): {$one['times']} of {$one['of']} later requests read nothing from the cache."
                .' Something that changes stands too early in the request, or more than five minutes passed between two of them.');
        }
        foreach ($costs->gaps() as $one) {
            $this->warn("At least: {$one['step']} ({$one['model']}), {$one['times']} times: ".CallCosts::GAPS[$one['gap']].'.');
        }
    }

    private static function seconds(?int $ms): string
    {
        return $ms === null ? '' : number_format($ms / 1000, 2).' s';
    }

    private static function count(int|float $number): string
    {
        return $number > 0 ? number_format($number) : '0';
    }

    /** Rounded up: never less than the companies take. */
    private static function dollars(int|float $micros, bool $short, int $places): string
    {
        $step = 10 ** (6 - $places);

        return ($short ? 'at least ' : '').number_format(ceil(round($micros / $step, 6)) * $step / 1_000_000, $places);
    }
}
