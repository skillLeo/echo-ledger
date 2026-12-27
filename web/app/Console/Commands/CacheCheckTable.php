<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Madad\Costs\CacheCheck;
use App\Services\Madad\Costs\CallCosts;
use App\Services\Madad\Costs\Prompt;
use Illuminate\Console\Command;

/**
 * Says where two following requests of a call begin to differ, when that is before the cache mark. The company gives no
 * error for it: the only sign is a bill several times as high and an answer that comes later.
 *
 * The file has one request in each line, in the order they were sent, exactly as they go to /v1/messages:
 *
 *   {"call": 1, "kind": "first_look", "request": {"model": "claude-haiku-5-5", "system": [...], "messages": [...]}}
 *
 * `kind` is one of the steps of echoledger:call-costs. Each request is compared with the one of the same call and kind
 * before it. It ends with 1 when one of them does not read what the one before it had put into the cache.
 *
 * A request holds what people said, so only made-up calls belong in such a file. Nothing of a request is printed: only
 * the line in the file, the place ("system[1].text"), the number of the letter and counts.
 */
final class CacheCheckTable extends Command
{
    protected $signature = 'echoledger:cache-check {file : The requests of made-up calls, one JSON object in each line}';

    protected $description = 'Shows where two following requests of a call begin to differ before the cache mark, so that the company\'s cache does not work';

    public function handle(): int
    {
        $path = $this->argument('file');
        $file = is_file($path) ? @fopen($path, 'rb') : false;
        if ($file === false) {
            $this->error('The file cannot be read.');

            return self::FAILURE;
        }
        $before = $pairs = $found = [];
        $whole = true;
        for ($number = 1; ($line = fgets($file)) !== false; $number++) {
            if (trim($line) === '') {
                continue;
            }
            $row = json_decode($line, true);
            $kind = $row['kind'] ?? null;
            $call = $row['call'] ?? null;
            $prompt = is_array($row) && is_array($row['request'] ?? null) ? Prompt::of($row['request']) : null;
            if ($prompt === null || ! is_string($kind) || ! isset(CallCosts::STEPS[$kind]) || (! is_int($call) && ! is_string($call))) {
                $this->error("Line {$number}: it has no call, no kind that we know, or no request. Left out.");
                $whole = false;

                continue;
            }
            $key = $kind."\0".$call;
            if (isset($before[$key])) {
                $pairs[$kind] = ($pairs[$kind] ?? 0) + 1;
                $found[$kind][] = [$before[$key][0], $number, CacheCheck::between($before[$key][1], $prompt)];
            }
            $before[$key] = [$number, $prompt];
        }
        fclose($file);
        if ($pairs === []) {
            $this->error('There are no two requests of the same call and kind to compare.');

            return self::FAILURE;
        }
        $clean = true;
        foreach ($found as $kind => $all) {
            $clean = $this->show($kind, $all) && $clean;
        }

        return $whole && $clean ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  non-empty-list<array{0: int, 1: int, 2: array{why: string|null, place: string|null, letter: int|null, kept: int, lost: int, short: bool}}>  $all
     */
    private function show(string $kind, array $all): bool
    {
        $step = CallCosts::STEPS[$kind];
        $places = [];
        foreach ($all as $one) {
            if ($one[2]['why'] !== null) {
                $places[$one[2]['why'].' '.$one[2]['place']][] = $one;
            }
        }
        if ($places === []) {
            $this->info("{$step}: ".count($all).' of '.count($all).' read again what the one before them had put into the cache.');
        }
        foreach ($places as $these) {
            // The earliest letter costs the most.
            usort($these, static fn (array $a, array $b): int => $a[2]['letter'] <=> $b[2]['letter']);
            [$one, $two, $how] = $these[0];
            $where = $how['place'] === null ? '' : ($how['letter'] === null ? " At {$how['place']}." : " First at letter {$how['letter']} of {$how['place']}.");
            $this->error("{$step}: ".count($these).' of '.count($all).' do not read what was kept: '.CacheCheck::WHY[$how['why']].".{$where}"
                ." For example line {$two} after line {$one}: about ".number_format($how['kept']).' tokens are read again, '.number_format($how['lost']).' are paid anew.');
        }
        if (array_filter($all, static fn (array $one): bool => $one[2]['short']) !== []) {
            $this->warn("{$step}: less than ".Prompt::SHORTEST.' tokens stand before the mark in some of them. Claude keeps nothing so short.');
        }

        return $places === [];
    }
}
