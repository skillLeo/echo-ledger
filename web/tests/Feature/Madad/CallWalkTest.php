<?php

declare(strict_types=1);

use App\Services\Madad\Costs\CacheCheck;
use App\Services\Madad\Costs\CallWalk;
use App\Services\Madad\Costs\PretendCache;
use App\Services\Madad\Costs\Prompt;
use App\Services\Madad\Costs\TestCall;
use App\Services\Madad\Costs\TestFile;
use Illuminate\Support\Facades\Artisan;

/**
 * The walk through made-up calls (echoledger:call-walk): what would be asked, what the cache would still have, and what an
 * hour would cost. Every sentence here is invented.
 */

/** A request whose file is [$file], with 700 tokens of rules before it. */
function kept(string $file, string $said = 'x', array $with = [], string $keep = '5m'): Prompt
{
    return Prompt::of([
        'model' => 'claude-haiku-5-5',
        'system' => [['type' => 'text', 'text' => str_repeat('Rule', 700)], ['type' => 'text', 'text' => $file, 'cache_control' => ['type' => 'ephemeral', 'ttl' => $keep]]],
        'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => $said]]]], ...$with,
    ]);
}

/** @return array{0: int, 1: int, 2: int} new, read again and written, in tokens of four letters */
function asked(PretendCache $cache, Prompt $prompt, int $at): array
{
    return array_values(array_map(static fn (array $letters): int => intdiv($letters[0] + 3, 4) + $letters[1], $cache->ask($prompt, $at, 400, static fn (array $letters): int => intdiv($letters[0], 4) + $letters[1])));
}

/**
 * An ordinary call: [who, second, text]. The first point is agreed, the second one is not included.
 *
 * @param  list<array{0: string, 1: int, 2: string}>  $lines
 */
function ordinaryCall(array $lines, array $more = []): string
{
    $rows = [];
    foreach ($lines as $i => [$who, $second, $text]) {
        $rows[] = ['n' => $i + 1, 'at_ms' => $second * 1000, 'who' => $who, 'text' => $text];
    }

    return (string) json_encode(['id' => 'x', 'file' => ['points' => [
        ['id' => 'p1', 'topic' => 'website', 'text' => 'The website is five thousand.', 'value' => '5,000 SAR', 'state' => 'agreed'],
        ['id' => 'p2', 'topic' => 'photos', 'text' => 'Photos are not included.', 'value' => 'not included', 'state' => 'not_included'],
    ]], 'lines' => $rows, 'right_moments' => [], 'numbers' => [], ...$more], JSON_UNESCAPED_UNICODE);
}

/** Two people talk for [$minutes], ten seconds a line; every third line has a number, every fifth of theirs is a question. */
function talk(int $minutes): string
{
    $lines = [];
    for ($i = 0; $i < $minutes * 6; $i++) {
        $lines[] = [$i % 2 === 0 ? 'them' : 'me', $i * 10, $i % 3 === 0 ? "So it is {$i} thousand riyals SAIDMARKER." : ($i % 10 === 4 ? 'And how do we pay it SAIDMARKER?' : 'All right, good SAIDMARKER.')];
    }

    return ordinaryCall($lines, ['numbers' => [['n' => 1, 'said' => '4,000', 'for' => 'p1', 'act' => 'offer'], ['n' => 7, 'said' => '4,500', 'for' => 'p1', 'act' => 'offer']]]);
}

/** @return list<array<string, mixed>> */
function walk(string $call, array $how = [], string $size = 'normal'): array
{
    $call = TestCall::read($call);

    return CallWalk::lines(1, $call, TestFile::of($call->topics, $size, fourLetters(...)), [...CallWalk::HOW, ...$how]);
}

function fourLetters(string $text): int
{
    return CallWalk::tokens(PretendCache::letters($text));
}

/** @return list<array<string, mixed>> */
function ofKind(array $lines, string $kind): array
{
    return array_values(array_filter($lines, static fn (array $line): bool => ($line['kind'] ?? null) === $kind));
}

/** @return array{0: int, 1: string} */
function walkTable(array $calls, array $options = []): array
{
    $files = array_map(static function (string $call): string {
        $file = (string) tempnam(sys_get_temp_dir(), 'PATHMARKER');
        file_put_contents($file, $call);

        return $file;
    }, $calls);
    $code = Artisan::call('echoledger:call-walk', ['call' => $files, '--engines' => '/none', ...$options]);
    array_map(unlink(...), $files);

    return [$code, Artisan::output()];
}

it('writes the file once and reads it again for five minutes from the start of the last use', function () {
    $cache = new PretendCache;
    expect(asked($cache, kept('File'), 0))->toBe([2, 0, 701])
        ->and(asked($cache, kept('File'), 200_000))->toBe([2, 701, 0])
        ->and(asked($cache, kept('File'), 499_999))->toBe([2, 701, 0])
        ->and(asked($cache, kept('File'), 799_999))->toBe([2, 0, 701]);
});

it('keeps it for an hour when that is asked', function () {
    $cache = new PretendCache;
    asked($cache, kept('File', keep: '1h'), 0);
    expect(asked($cache, kept('File', keep: '1h'), 3_599_999))->toBe([2, 701, 0])->and(asked($cache, kept('File', keep: '1h'), 3_599_999 + 3_600_000))->toBe([2, 0, 701]);
});

it('has nothing yet for a question at the same moment', function () {
    $cache = new PretendCache;
    asked($cache, kept('File'), 0);
    expect(asked($cache, kept('File', 'y'), 399))->toBe([2, 0, 701]);
});

it('reads nothing for another file, model, speed or form of the answer', function (Prompt $other) {
    $cache = new PretendCache;
    asked($cache, kept('File'), 0);
    expect(asked($cache, $other, 1_000)[1])->toBe(0);
})->with([
    'another file' => fn () => kept('Filf'),
    'another model' => fn () => kept('File', with: ['model' => 'claude-opus-5-5']),
    'fast mode' => fn () => kept('File', with: ['speed' => 'fast']),
    'a fixed form' => fn () => kept('File', with: ['output_config' => ['format' => ['type' => 'json_schema']]]),
]);

it('still reads what stands before an earlier mark', function () {
    $two = static fn (string $file): Prompt => Prompt::of(['model' => 'claude-haiku-5-5', 'messages' => [['role' => 'user', 'content' => 'x']], 'system' => [
        ['type' => 'text', 'text' => str_repeat('Rule', 700), 'cache_control' => ['type' => 'ephemeral']], ['type' => 'text', 'text' => $file, 'cache_control' => ['type' => 'ephemeral']]]]);
    $cache = new PretendCache;
    asked($cache, $two('One.'), 0);
    expect(asked($cache, $two('Two.'), 1_000))->toBe([2, 700, 1]);
});

it('keeps nothing that is too short', function () {
    $short = Prompt::of(['model' => 'claude-haiku-5-5', 'system' => [['type' => 'text', 'text' => str_repeat('Rule', 511), 'cache_control' => ['type' => 'ephemeral']]], 'messages' => [['role' => 'user', 'content' => 'x']]]);
    $cache = new PretendCache;
    expect(asked($cache, $short, 0))->toBe([513, 0, 0])->and(asked($cache, $short, 1_000))->toBe([513, 0, 0]);
});

it('asks the first look only about a line that can matter', function (string $who, string $text, bool $asks) {
    expect(TestCall::read(ordinaryCall([[$who, 5, $text]]))->lines[0]['matters'])->toBe($asks);
})->with([
    'a number' => ['me', 'It is four thousand riyals.', true],
    'a topic beside an "included" word' => ['me', 'The website is included.', true],
    'their side names what is not included' => ['them', 'You do the photos too, right?', true],
    'our side names it' => ['me', 'We talked about the photos.', false],
    'a topic alone' => ['them', 'The website looks good.', false],
    'small talk' => ['them', 'How are you today?', false],
]);

it('reads a call that is written as messages, also with letters that hold the sign for a line end', function () {
    $line = static fn (int $n, string $side, string $text): array => ['type' => 'line.settled', 'at_ms' => $n * 10_000, 'data' => ['line' => ['id' => "l{$n}", 'side' => $side, 'start_ms' => $n * 10_000 - 3_000, 'end_ms' => $n * 10_000, 'shown' => ['text' => $text]]]];
    $rows = [
        ['madad_call' => '1.1.0', 'duration_ms' => 60_000],
        ['type' => 'agreed.changed', 'at_ms' => 0, 'data' => ['items' => [['topic' => ['id' => 't1', 'names' => ['en' => 'Website']], 'deal' => ['value' => ['kind' => 'amount', 'value' => 5000]]]]]],
        $line(1, 'them', 'نعم، تمام'), $line(2, 'me', 'الموقع بخمسة آلاف'),
        ['type' => 'check.card', 'at_ms' => 21_000, 'data' => ['card' => ['why' => ['line_id' => 'l2']]]],
        ['type' => 'call.state', 'at_ms' => 60_000, 'data' => []],
    ];
    $call = TestCall::read(implode("\n", array_map(static fn (array $row): string => (string) json_encode($row, JSON_UNESCAPED_UNICODE), $rows)));
    expect($call->seconds)->toBe(60.0)->and(array_column($call->lines, 'me'))->toBe([false, true])->and(array_column($call->lines, 'card'))->toBe([false, true])->and($call->topics)->toHaveCount(1);
});

it('writes the line that every part of Madad writes, without a word of the call', function () {
    $lines = walk(talk(12), ['level' => 'every']);
    $asked = array_filter($lines, static fn (array $line): bool => isset($line['input']) && ($line['kind'] !== 'judge'));
    expect($lines[0])->toHaveKeys(['call', 'length_s'])->and(count($asked))->toBeGreaterThan(30);
    foreach ($asked as $line) {
        expect($line)->toHaveKeys(['call', 'kind', 'model', 'at_ms', 'input', 'cached', 'written', 'output', 'first_ms', 'total_ms', 'how'])->and($line['how'])->toBe('estimated');
    }
    expect((string) json_encode($lines))->not->toContain('SAIDMARKER')->not->toContain('website');
});

it('writes the file into the cache once before the call and reads it with every later question', function () {
    $lines = walk(talk(20));
    $looks = ofKind($lines, 'first_look');
    $warm = ofKind($lines, 'keep_warm');
    expect(count($looks))->toBeGreaterThan(20)->and(array_sum(array_column($looks, 'written')))->toBe(0)->and(min(array_column($looks, 'cached')))->toBeGreaterThan(5_000)
        ->and(array_values(array_unique(array_column($looks, 'cached'))))->toHaveCount(1)
        // One for each of the two models when the file is opened; those after it only read.
        ->and(count(array_filter($warm, static fn (array $line): bool => $line['written'] > 0)))->toBe(2)
        ->and(max(array_column(array_filter($warm, static fn (array $line): bool => $line['written'] > 0), 'at_ms')))->toBeLessThan(0);
});

it('keeps the cache alive in a pause, and pays for the file anew when it does not', function () {
    $call = ordinaryCall([['them', 5, 'It is four thousand riyals.'], ['them', 1_500, 'So it is four thousand riyals.']]);
    $written = static fn (array $how): int => (int) array_sum(array_column(ofKind(walk($call, $how), 'first_look'), 'written'));
    expect($written([]))->toBe(0)->and($written(['keep' => '1h']))->toBe(0)->and($written(['warm' => false]))->toBeGreaterThan(10_000);
    $times = array_column(array_filter(ofKind(walk($call), 'keep_warm'), static fn (array $line): bool => $line['model'] === 'claude-sonnet-5-6'), 'at_ms');
    $all = [...$times, ...array_column(ofKind(walk($call), 'first_look'), 'at_ms')];
    sort($all);
    expect(max(array_map(static fn (int $a, int $b): int => $b - $a, array_slice($all, 0, -1), array_slice($all, 1))))->toBeLessThanOrEqual(240_000)
        ->and(ofKind(walk($call, ['keep' => '1h']), 'keep_warm'))->toHaveCount(1);
});

it('answers with nothing when it only keeps the cache alive, but not where the form of the answer is fixed', function () {
    foreach (ofKind(walk(talk(20)), 'keep_warm') as $line) {
        expect($line['output'] > 0)->toBe($line['model'] === 'claude-sonnet-5-6');
    }
});

it('gives a short reply after every line of theirs only at the level "Every line"', function () {
    $needed = walk(talk(12));
    $every = walk(talk(12), ['level' => 'every']);
    expect(ofKind($needed, 'short_reply'))->toBe([])->and(count(ofKind($every, 'short_reply')) + count(ofKind($every, 'sentence')))->toBe(36)
        ->and(ofKind($every, 'sentence'))->toHaveCount(count(ofKind($needed, 'sentence')));
});

it('sends no line and no file with a question to the web', function () {
    $answers = ofKind(walk(talk(60)), 'answer');
    expect($answers)->toHaveCount(2)->and(max(array_column($answers, 'cached')))->toBe(0)->and(max(array_column($answers, 'input')))->toBeLessThan(9_500)->and($answers[0]['searches'])->toBe(1);
});

it('begins every question with the same letters, and finds it when a value of the call stands before the mark', function () {
    $call = TestCall::read(talk(12));
    $file = TestFile::of($call->topics, 'normal', fourLetters(...));
    $wrong = static function (array $how) use ($call, $file): array {
        $looks = array_values(array_filter(CallWalk::requests(1, $call, $file, [...CallWalk::HOW, ...$how]), static fn (array $one): bool => $one['kind'] === 'first_look'));
        $places = [];
        foreach (array_slice($looks, 1) as $i => $one) {
            $places[] = CacheCheck::between(Prompt::of($looks[$i]['request']), Prompt::of($one['request']))['place'];
        }

        return array_values(array_filter($places));
    };
    expect($wrong([]))->toBe([])->and(array_unique($wrong(['values_in_file' => true])))->toBe(['system[1].text']);
});

it('makes the file as large as it is wanted, and never larger than a pack may be', function () {
    $topics = TestCall::read(talk(1))->topics;
    $size = static fn (string $size): TestFile => TestFile::of($topics, $size, fourLetters(...));
    // The normal file ends at 20,000 tokens, before it has all the topics that it may have.
    expect($size('small')->topics)->toHaveCount(5)->and(count($size('normal')->topics))->toBeGreaterThan(150)->toBeLessThanOrEqual(200)
        ->and(fourLetters($size('normal')->whole))->toBeGreaterThan(19_500)->toBeLessThan(21_000)
        ->and(strlen($size('largest')->whole))->toBeGreaterThan(250 * 1024)->toBeLessThanOrEqual(256 * 1024)
        ->and(array_unique(array_column($size('normal')->topics, 'id')))->toHaveCount(count($size('normal')->topics))
        ->and(array_unique(array_column($size('largest')->topics, 'id')))->toHaveCount(200)
        ->and(TestFile::of([], 'small', fourLetters(...))->topics)->toHaveCount(5);
});

it('shows both levels, three sizes and the ways to keep the cache, and prints no word of a call', function () {
    [$code, $out] = walkTable([talk(12), talk(6)]);
    expect($code)->toBe(0)->and($out)->toContain('Estimated', 'Call 1', 'Call 2', 'When needed', 'Every line', 'small', 'normal', 'largest', 'Five minutes, not kept alive', 'An hour')
        ->toMatch('/(\d+) of \1 requests begin with the same letters/')->not->toContain('MARKER')->not->toContain('website');
});

it('leaves out what is no call, says so, and names no file', function () {
    [$code, $out] = walkTable([talk(3), 'SAIDMARKER', '{"lines":[]}']);
    expect($code)->toBe(1)->and($out)->toContain('File 2 is no call', 'File 3 is no call', 'Call 1')->not->toContain('MARKER');
});

it('writes lines that echoledger:call-costs reads to the same sum', function () {
    $path = (string) tempnam(sys_get_temp_dir(), 'walk');
    [$code, $out] = walkTable([talk(12)], ['--lines' => $path]);
    expect($code)->toBe(0)->and(Artisan::call('echoledger:call-costs', ['file' => [$path], '--engines' => '/none']))->toBe(0);
    preg_match('/\| Together[^\n]*?\| (at least [\d.]+) /', Artisan::output(), $hour);
    unlink($path);
    preg_match('/\| When needed \| normal[^|]*\|[^|]*\|[^|]*\| ([^|]+?) +\|/', $out, $likely);
    expect((float) str_replace('at least ', '', $likely[1]))->toEqualWithDelta((float) str_replace('at least ', '', $hour[1]), 0.02);
});
