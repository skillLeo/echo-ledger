<?php

declare(strict_types=1);

use App\Services\Assist\Http\Pricing;
use App\Services\Madad\Costs\CacheCheck;
use App\Services\Madad\Costs\Prompt;
use Illuminate\Support\Facades\Artisan;

/**
 * Where two following requests of a call begin to differ (echoledger:cache-check). Every request here is made up.
 */

/** Long enough for the cache: 600 tokens. */
function longRules(): string
{
    return str_repeat('Rule. ', 400);
}

/**
 * A request as Madad sends it: rules, the file with the mark, then what was said.
 *
 * @param  array<string, mixed>  $with
 * @return array<string, mixed>
 */
function madadRequest(string $file = 'Website 5000 SAR', string $said = 'Hello', array $with = []): array
{
    return [
        'model' => 'claude-haiku-5-5', 'max_tokens' => 200,
        'system' => [['type' => 'text', 'text' => longRules()], ['type' => 'text', 'text' => $file, 'cache_control' => ['type' => 'ephemeral']]],
        'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => $said]]]],
        ...$with,
    ];
}

/**
 * @param  array<string, mixed>  $first
 * @param  array<string, mixed>  $second
 * @return array<string, mixed>
 */
function cacheCheck(array $first, array $second): array
{
    return CacheCheck::between(Prompt::of($first), Prompt::of($second));
}

/**
 * @param  list<array<string, mixed>|string>  $lines
 * @return array{0: int, 1: string}
 */
function cacheCheckTable(array $lines): array
{
    $file = (string) tempnam(sys_get_temp_dir(), 'cache');
    file_put_contents($file, implode("\n", array_map(static fn (array|string $line): string => is_string($line) ? $line : (string) json_encode($line, JSON_UNESCAPED_UNICODE), $lines)));
    $code = Artisan::call('echoledger:cache-check', ['file' => $file]);
    unlink($file);

    return [$code, Artisan::output()];
}

it('lets a clean pair pass: only what was said is new', function () {
    $found = cacheCheck(madadRequest(said: 'Hello'), madadRequest(said: 'Four thousand is fine.'));
    expect($found)->toMatchArray(['why' => null, 'place' => null, 'letter' => null, 'lost' => 0, 'short' => false])
        ->and($found['kept'])->toBe(Pricing::estimateTokens(longRules().'Website 5000 SAR'));
});

it('finds a time and a counter before the mark, with the letter', function (string $one, string $two, int $letter) {
    $found = cacheCheck(madadRequest($one), madadRequest($two));
    expect($found)->toMatchArray(['why' => 'text', 'place' => 'system[1].text', 'letter' => $letter, 'kept' => 0]);
})->with([
    'a time' => ['Made at 11:00:07. Website', 'Made at 11:00:41. Website', 15],
    'a counter' => ['{"version":41,"topics":[]}', '{"version":42,"topics":[]}', 13],
    'a counter that got longer' => ['line 9 of the call', 'line 10 of the call', 6],
    'something more at the end' => ['Website 5000', 'Website 5000, app 2000', 13],
    'something less' => ['Website 5000, app 2000', 'Website 5000', 13],
    'the very first letter' => ['A', 'B', 1],
    'Arabic: a letter has two bytes and counts once' => ['الموقع خمسة', 'الموقع خمسه', 11],
    'Urdu against Arabic: only the second byte differs' => ['قیمت', 'قيمت', 2],
]);

it('still reads the rules when they have a mark of their own', function () {
    $two = static function (string $file): array {
        $request = madadRequest($file);
        $request['system'][0]['cache_control'] = ['type' => 'ephemeral', 'ttl' => '1h'];

        return $request;
    };
    $found = cacheCheck($two('version 41'), $two('version 42'));
    expect($found)->toMatchArray(['why' => 'text', 'place' => 'system[1].text', 'letter' => 10, 'kept' => 600])
        ->and($found['lost'])->toBe(Pricing::estimateTokens(longRules().'version 41') - 600);
});

it('names a setting that starts the cache anew', function (array $first, array $second, string $place) {
    expect(cacheCheck(madadRequest(with: $first), madadRequest(with: $second)))->toMatchArray(['why' => 'setting', 'place' => $place, 'letter' => null, 'kept' => 0]);
})->with([
    'another model' => [[], ['model' => 'claude-opus-5-5'], 'model'],
    'fast mode' => [[], ['speed' => 'fast'], 'speed'],
    'fast mode ends' => [['speed' => 'fast'], [], 'speed'],
    'another effort' => [['output_config' => ['effort' => 'low']], ['output_config' => ['effort' => 'medium']], 'output_config.effort'],
    'a fixed answer form' => [['output_config' => ['effort' => 'low']], ['output_config' => ['effort' => 'low', 'format' => ['type' => 'json_schema']]], 'output_config.format'],
    'thinking' => [['thinking' => ['type' => 'disabled']], [], 'thinking'],
]);

it('does not mind what the cache does not mind', function (array $first, array $second) {
    expect(cacheCheck(madadRequest(with: $first), madadRequest(with: $second))['why'])->toBeNull();
})->with([
    'how much it may write' => [['max_tokens' => 200], ['max_tokens' => 1000]],
    'a stream' => [['stream' => true], []],
    'which tool it may use, when the mark stands before the messages' => [['tool_choice' => ['type' => 'auto']], ['tool_choice' => ['type' => 'none']]],
]);

it('minds the choice of a tool when the mark stands in the messages', function () {
    $request = static fn (string $choice): array => madadRequest(with: ['tool_choice' => ['type' => $choice], 'messages' => [
        ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Before', 'cache_control' => ['type' => 'ephemeral']], ['type' => 'text', 'text' => 'Now']]]]]);
    expect(cacheCheck($request('auto'), $request('none')))->toMatchArray(['why' => 'setting', 'place' => 'tool_choice'])
        ->and(cacheCheck($request('auto'), $request('auto'))['why'])->toBeNull();
});

it('says when there is no mark, or the second one has none in reach', function () {
    $bare = madadRequest();
    unset($bare['system'][1]['cache_control']);
    $far = madadRequest();
    unset($far['system'][1]['cache_control']);
    $far['messages'][0]['content'] = array_fill(0, 19, ['type' => 'text', 'text' => 'A line']);
    $near = $far;
    $far['messages'][0]['content'][] = ['type' => 'text', 'text' => 'The new line', 'cache_control' => ['type' => 'ephemeral']];
    $near['messages'][0]['content'][18]['cache_control'] = ['type' => 'ephemeral'];
    expect(cacheCheck($bare, madadRequest()))->toMatchArray(['why' => 'no_mark', 'kept' => 0])
        ->and(cacheCheck(madadRequest(), $bare))->toMatchArray(['why' => 'mark_gone', 'place' => 'system[1].text', 'kept' => 0])
        ->and(cacheCheck(madadRequest(), $far)['why'])->toBe('mark_gone')
        ->and(cacheCheck(madadRequest(), $near)['why'])->toBeNull();
});

it('finds a mark behind something that is new every time', function () {
    $marked = static fn (string $said): array => madadRequest(said: $said, with: ['cache_control' => ['type' => 'ephemeral']]);
    $found = cacheCheck($marked('Hello'), $marked('Good morning'));
    expect($found)->toMatchArray(['why' => 'text', 'place' => 'messages[0].content[0].text', 'letter' => 1])->and($found['kept'])->toBeGreaterThan(600);
});

it('sees the order of the fields of a tool, which nobody sees in the code', function () {
    $tool = ['name' => 'look_up', 'description' => 'Looks something up.'];
    $found = cacheCheck(madadRequest(with: ['tools' => [$tool]]), madadRequest(with: ['tools' => [array_reverse($tool)]]));
    expect($found)->toMatchArray(['why' => 'text', 'place' => 'tools[0]', 'letter' => 3, 'kept' => 0]);
});

it('says when too little stands before the mark', function () {
    $small = madadRequest();
    $small['system'][0]['text'] = 'Short rules.';
    expect(cacheCheck($small, $small))->toMatchArray(['why' => null, 'short' => true]);
});

it('takes no request for what is none', function (array $request) {
    expect(Prompt::of($request))->toBeNull();
})->with([[[]], [['model' => 'claude-haiku-5-5']], [['model' => 7, 'messages' => [['role' => 'user', 'content' => 'x']]]], [['model' => 'claude-haiku-5-5', 'messages' => []]]]);

it('compares each request with the one of the same call and kind before it', function () {
    $line = static fn (int $call, string $kind, array $request): array => ['call' => $call, 'kind' => $kind, 'request' => $request];
    $opus = ['model' => 'claude-opus-5-5'];
    [$code, $out] = cacheCheckTable([
        $line(1, 'first_look', madadRequest('File one', 'a')), $line(1, 'sentence', madadRequest('File one', 'b', $opus)), $line(2, 'first_look', madadRequest('File two', 'c')),
        $line(1, 'first_look', madadRequest('File one', 'd')), $line(2, 'first_look', madadRequest('File two', 'e')), $line(1, 'sentence', madadRequest('File one', 'f', $opus)),
    ]);
    expect($code)->toBe(0)->and($out)->toContain('First look: 2 of 2 read again')->toContain('What to say: 1 of 1 read again');
});

it('ends red with the place, the letter and the lines, and prints no word of a request', function () {
    $line = static fn (string $file, string $said): array => ['call' => 'CALLMARKER', 'kind' => 'first_look', 'request' => madadRequest($file, $said, ['metadata' => ['user_id' => 'USERMARKER']])];
    [$code, $out] = cacheCheckTable([$line('FILEMARKER 1', 'SAIDMARKER'), '', $line('FILEMARKER 1', 'SAIDMARKER two'), $line('FILEMARKER 2', 'SAIDMARKER three')]);
    expect($code)->toBe(1)
        ->and($out)->toContain('First look: 1 of 2 do not read what was kept: something changes before the cache mark')->toContain('First at letter 12 of system[1].text.')->toContain('line 4 after line 3')
        ->not->toContain('MARKER')->not->toContain('Rule.');
});

it('ends red when a line cannot be read or nothing can be compared, without a word of it', function (array $lines) {
    [$code, $out] = cacheCheckTable($lines);
    expect($code)->toBe(1)->and($out)->not->toContain('MARKER');
})->with([
    'no JSON' => [['MARKER']],
    'one request alone' => [[['call' => 1, 'kind' => 'first_look', 'request' => madadRequest('MARKER')]]],
    'a kind nobody knows' => [array_fill(0, 2, ['call' => 1, 'kind' => 'MARKER', 'request' => madadRequest()])],
    'no request in one of three' => [[['call' => 1, 'kind' => 'first_look', 'request' => madadRequest()], ['call' => 1, 'kind' => 'first_look', 'request' => madadRequest()], ['call' => 1, 'kind' => 'first_look', 'MARKER' => 1]]],
]);

it('says it when there is no such file, and not its path', function () {
    expect(Artisan::call('echoledger:cache-check', ['file' => '/tmp/MARKER-is-not-there']))->toBe(1)->and(Artisan::output())->not->toContain('MARKER');
});
