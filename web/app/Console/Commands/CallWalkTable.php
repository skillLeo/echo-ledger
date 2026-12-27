<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Madad\Costs\CacheCheck;
use App\Services\Madad\Costs\CallCosts;
use App\Services\Madad\Costs\CallWalk;
use App\Services\Madad\Costs\PretendCache;
use App\Services\Madad\Costs\Prompt;
use App\Services\Madad\Costs\TestCall;
use App\Services\Madad\Costs\TestFile;
use Illuminate\Console\Command;

/**
 * What an hour of a call would cost, before there is a key: it walks through made-up calls by their clock, builds every
 * request with a file of the person, plays the company's cache and prices what comes out like echoledger:call-costs.
 * Nothing is sent. All counts are estimated.
 *
 * It takes the ordinary calls of the quality team (one JSON object) and calls as the messages of the call record (one in
 * each line). It prints counts and dollars: no sentence, no name and no path.
 */
final class CallWalkTable extends Command
{
    protected $signature = 'echoledger:call-walk {call* : Made-up calls, one in each file}
        {--engines= : The list of the speech engines, as "madad-clip --list" prints it; resources/madad/engines.jsonl when left out}
        {--lines= : Writes one line for each request into this file (When needed, normal file, likely), for echoledger:call-costs}';

    protected $description = 'Walks through made-up calls and shows what an hour would cost: both levels, three sizes of the file, and the ways to keep the cache';

    private const CACHE = [
        'Five minutes, kept alive when nobody asks' => [],
        'Five minutes, not kept alive' => ['warm' => false],
        'An hour' => ['keep' => '1h'],
        'A mistake: values said in the call stand before the mark' => ['values_in_file' => true],
    ];

    /** @var array<int, TestCall> */
    private array $calls = [];

    /** @var array<string, TestFile> */
    private array $files = [];

    private string $engines = '';

    public function handle(): int
    {
        $list = $this->option('engines');
        $list = is_string($list) && $list !== '' ? $list : resource_path('madad/engines.jsonl');
        $this->engines = is_file($list) ? (string) file_get_contents($list) : '';
        if ($this->engines === '') {
            $this->warn('Without the list of the speech engines, the prices of the ears and the judges are missing.');
        }
        $whole = true;
        foreach (array_values((array) $this->argument('call')) as $i => $path) {
            $call = is_file($path) ? TestCall::read((string) file_get_contents($path)) : null;
            if ($call === null || $call->seconds <= 0) {
                $this->error('File '.($i + 1).' is no call that can be read. Left out.');
                $whole = false;

                continue;
            }
            $this->calls[$i + 1] = $call;
        }
        if ($this->calls === []) {
            return self::FAILURE;
        }
        $this->info('Estimated: made-up calls, guessed counts, real prices. Nothing was sent.');
        $this->eachCall();
        $this->oneHour();
        $this->cache();
        $whole = $this->mark() && $whole;

        return $this->write() && $whole ? self::SUCCESS : self::FAILURE;
    }

    private function eachCall(): void
    {
        $sums = array_map(fn (string $level): CallCosts => $this->costs('normal', ['level' => $level]), array_combine(array_keys(CallWalk::LEVELS), array_keys(CallWalk::LEVELS)));
        $rows = [];
        foreach (array_keys($this->calls) as $n => $file) {
            $call = $this->calls[$file];
            $answers = array_column($sums['needed']->rows($n + 1), 'answers', 'step');
            $row = ["Call {$file}", number_format($call->seconds / 60, 1), number_format(count($call->lines)),
                number_format($answers[CallCosts::STEPS['first_look']] ?? 0), number_format($answers[CallCosts::STEPS['sentence']] ?? 0)];
            foreach ($sums as $costs) {
                $sum = CallCosts::total($costs->rows($n + 1));
                array_push($row, CallCostsTable::dollars($sum['micros'], $sum['short'], 2), CallCostsTable::dollars($sum['micros'] * 3600 / $call->seconds, $sum['short'], 2));
            }
            $rows[] = $row;
        }
        $this->line('Each call, with a normal file');
        $this->table(['Call', 'Minutes', 'Lines', 'First looks', 'What to say', 'US$, When needed', 'An hour of it', 'US$, Every line', 'An hour of it'], $rows);
    }

    private function oneHour(): void
    {
        $rows = [];
        foreach (CallWalk::LEVELS as $level => $name) {
            foreach (array_keys(TestFile::SIZES) as $size) {
                $row = [$name, $size, number_format($this->tokens($size))];
                foreach (array_keys(CallWalk::GUESSES) as $guess) {
                    $row[] = $this->hour($this->costs($size, ['level' => $level, 'guess' => $guess]));
                }
                $rows[] = $row;
            }
        }
        $this->line('One hour, from '.number_format(array_sum(array_map(static fn (TestCall $call): float => $call->seconds, $this->calls)) / 3600, 1).' hours of '.count($this->calls).' calls: US$');
        $this->table(['Level', 'File', 'Its tokens', 'Low', 'Likely', 'High'], $rows);
    }

    private function cache(): void
    {
        $rows = [];
        foreach (self::CACHE as $name => $how) {
            $rows[] = [$name, ...array_map(fn (string $level): string => $this->hour($this->costs('normal', ['level' => $level, ...$how])), array_keys(CallWalk::LEVELS))];
        }
        $this->line('One hour, by how the cache is kept: US$');
        $this->table(['The cache', ...array_values(CallWalk::LEVELS)], $rows);
    }

    /** Do the requests of the walk itself use the cache? */
    private function mark(): bool
    {
        $pairs = $bad = 0;
        foreach ($this->calls as $n => $call) {
            $before = [];
            foreach (CallWalk::requests($n, $call, $this->file($call, 'normal'), [...CallWalk::HOW, 'level' => 'every']) as $one) {
                $prompt = Prompt::of($one['request']);
                if ($prompt !== null && isset($before[$one['kind']])) {
                    $pairs++;
                    $bad += CacheCheck::between($before[$one['kind']], $prompt)['why'] === null ? 0 : 1;
                }
                $before[$one['kind']] = $prompt;
            }
        }
        $text = number_format($pairs - $bad).' of '.number_format($pairs).' requests begin with the same letters as the one before them, up to the cache mark.';
        $bad === 0 ? $this->info($text) : $this->error($text);

        return $bad === 0;
    }

    private function write(): bool
    {
        $path = $this->option('lines');
        if (! is_string($path) || $path === '') {
            return true;
        }
        $lines = [];
        foreach ($this->calls as $n => $call) {
            array_push($lines, ...array_map(TestFile::json(...), CallWalk::lines($n, $call, $this->file($call, 'normal'), CallWalk::HOW)));
        }
        if (@file_put_contents($path, implode("\n", $lines)."\n") === false) {
            $this->error('The lines cannot be written there.');

            return false;
        }

        return true;
    }

    /** @param  array<string, string|bool>  $how */
    private function costs(string $size, array $how): CallCosts
    {
        $costs = app(CallCosts::class);
        $costs->engines($this->engines);
        foreach ($this->calls as $n => $call) {
            foreach (CallWalk::lines($n, $call, $this->file($call, $size), [...CallWalk::HOW, ...$how]) as $line) {
                $problem = $costs->add(TestFile::json($line));
                if ($problem !== null) {
                    throw new \LogicException('A line of the walk '.CallCosts::PROBLEMS[$problem].'.');
                }
            }
        }

        return $costs;
    }

    private function hour(CallCosts $costs): string
    {
        $sum = CallCosts::total($costs->rows());

        return CallCostsTable::dollars($sum['micros'] / $costs->hours(), $sum['short'], 2);
    }

    private function tokens(string $size): int
    {
        $all = array_map(fn (TestCall $call): int => CallWalk::tokens(PretendCache::letters($this->file($call, $size)->whole)), $this->calls);

        return intdiv(array_sum($all), count($all));
    }

    private function file(TestCall $call, string $size): TestFile
    {
        return $this->files[spl_object_id($call).$size] ??= TestFile::of($call->topics, $size, static fn (string $text): int => CallWalk::tokens(PretendCache::letters($text)));
    }
}
