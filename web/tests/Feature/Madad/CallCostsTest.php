<?php

declare(strict_types=1);

use App\Services\Assist\Http\Pricing;
use App\Services\Madad\Costs\AnswerTokens;
use App\Services\Madad\Costs\CallCosts;
use App\Services\SettingsRepository;
use Illuminate\Support\Facades\Artisan;

/**
 * What the AI of test calls costs (echoledger:call-costs). Every answer here is made up; the prices are those of our
 * lists, and a test that needs an engine's price gives it a list of its own.
 */

/** @param  array<string, mixed>  $fields */
function costLine(string $step, mixed $answer, array $fields = []): string
{
    return (string) json_encode(['call' => 1, 'step' => $step, 'answer' => $answer, ...$fields]);
}

/** @param  array<string, mixed>  $usage */
function costAnswer(array $usage, string $model = 'claude-haiku-5-5'): array
{
    return ['type' => 'message', 'model' => $model, 'content' => [['type' => 'text', 'text' => 'Made up.']], 'usage' => $usage];
}

function engineList(): string
{
    $row = fn (string $id, array $models, array $rate): string => (string) json_encode(['id' => $id, 'models' => $models, 'price' => ['rate' => $rate]]);

    return implode("\n", [
        $row('mai-2.5', ['MAI-Transcribe-2'], ['sound' => ['per_hour' => 111_000, 'min_billed_ms' => 10_000, 'terms_per_hour' => 0, 'per_term' => 0]]),
        $row('scribe-v3', ['scribe_v3'], ['sound' => ['per_hour' => 200_000, 'min_billed_ms' => 0, 'terms_per_hour' => 50_000, 'per_term' => 14]]),
        $row('gpt-transcribe', ['gpt-transcribe'], ['steps' => ['per_hour' => 540_000, 'step_ms' => 1_000]]),
        $row('gemini-3.8-flash', ['gemini-3.8-flash'], ['tokens' => ['input_per_million' => 1_500_000, 'output_per_million' => 7_500_000, 'sound_per_second' => 32]]),
        $row('gpt-6.3-astra', ['gpt-6.3-astra'], ['tokens' => ['input_per_million' => 8_000_000, 'output_per_million' => 40_000_000, 'sound_per_second' => 20]]),
    ]);
}

/** @param  list<string>  $lines */
function callCosts(array $lines, bool $engines = true): CallCosts
{
    $costs = app(CallCosts::class);
    if ($engines) {
        $costs->engines(engineList());
    }
    foreach ($lines as $line) {
        expect($costs->add($line))->toBeNull();
    }

    return $costs;
}

/** @return list<string> */
function gapsOf(CallCosts $costs): array
{
    return array_column($costs->gaps(), 'gap');
}

/** What the command prints for a file of [$lines], and how it ended. */
function costTable(array $lines, ?string $engines = null): array
{
    $file = (string) tempnam(sys_get_temp_dir(), 'costs');
    $list = (string) tempnam(sys_get_temp_dir(), 'costs');
    file_put_contents($file, implode("\n", $lines));
    file_put_contents($list, $engines ?? engineList());
    $code = Artisan::call('echoledger:call-costs', ['file' => [$file], '--engines' => $list]);
    unlink($file);
    unlink($list);

    return [$code, Artisan::output()];
}

it('prices a model as the ledger does, also above the long-prompt limit', function (string $model, int $cached) {
    $tokens = ['input' => 1_003, 'cached' => $cached, 'written' => 77, 'output' => 251];
    $answer = costAnswer(['input_tokens' => 1_003, 'cache_read_input_tokens' => $cached, 'cache_creation_input_tokens' => 77, 'output_tokens' => 251], $model);
    $row = callCosts([costLine('first_look', $answer)])->rows()[0];
    expect($row['micros'])->toBe(Pricing::cost($model, $tokens))->toBeGreaterThan(0)
        ->and($row['tokens'])->toBe($tokens)->and($row['model'])->toBe($model)->and($row['short'])->toBeFalse();
})->with(['claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5'])->with([2_000, 150_000]);

it('gives the sums that were worked out by hand', function (string $model, int $input, int $cached, int $written, int $output, int $micros) {
    $line = json_encode(['call' => 1, 'kind' => 'first_look', 'model' => $model, 'input' => $input, 'cached' => $cached, 'written' => $written, 'output' => $output, 'how' => 'counted']);
    expect(callCosts([$line])->rows()[0])->toMatchArray(['micros' => $micros, 'how' => 'counted', 'short' => false]);
})->with([
    ['claude-haiku-5-5', 900, 2_400, 0, 80, 154],
    ['claude-haiku-5-5', 900, 0, 2_400, 80, 430],
    ['claude-haiku-5-5', 1_100, 20_000, 0, 260, 440],
    ['claude-haiku-5-5', 1, 0, 0, 1, 1],
    ['claude-haiku-5-5', 100_000, 0, 1, 7, 50_019],
    ['claude-sonnet-5-5', 900, 2_400, 0, 80, 2_840],
    ['claude-sonnet-5-5', 900, 0, 2_400, 80, 8_600],
    ['claude-sonnet-5-5', 1_100, 20_000, 0, 260, 6_800],
    ['claude-sonnet-5-5', 1, 0, 0, 1, 12],
    ['claude-sonnet-5-5', 99_999, 0, 1, 7, 200_071],
    ['claude-opus-5-5', 900, 2_400, 0, 80, 5_680],
    ['claude-opus-5-5', 900, 0, 2_400, 80, 17_200],
    ['claude-opus-5-5', 1_100, 20_000, 0, 260, 13_600],
    ['claude-opus-5-5', 1, 0, 0, 1, 24],
    ['claude-opus-5-5', 99_999, 0, 1, 7, 400_141],
    // 0.33 in and written, 0.17 read from the cache, 0.71 out (AssistCatalogRoundTripTest names Groq's page and its day).
    ['openai/gpt-oss-120b', 900, 2_400, 0, 80, 762],        // 297 + 408 + 56.8
    ['openai/gpt-oss-120b', 900, 0, 2_400, 80, 1_146],      // 297 + 792 + 56.8
    ['openai/gpt-oss-120b', 1_100, 20_000, 0, 260, 3_948],  // 363 + 3,400 + 184.6
    ['openai/gpt-oss-120b', 1, 0, 0, 1, 2],                 // 0.33 + 0.71, rounded up as the ledger does
    ['openai/gpt-oss-120b', 99_999, 0, 1, 7, 33_005],       // 32,999.67 + 0.33 + 4.97
]);

it('has no price of its own: a new price in a list is the new price here', function () {
    $lines = [costLine('first_look', costAnswer(['input_tokens' => 1_000_000, 'output_tokens' => 0])), json_encode(['call' => 1, 'step' => 'ear_1', 'model' => 'soniox', 'sound_s' => 3600])];
    config(['assist.models.claude-haiku-5-5' => ['price' => ['input' => 7.0, 'cache_write' => 0, 'cache_read' => 0, 'output' => 0]]]);
    app(SettingsRepository::class)->set('budget.prices', ['soniox' => ['game_translate' => 3.5, 'live_captions' => 1.25]]);
    expect(array_column(callCosts($lines)->rows(), 'micros'))->toBe([3_500_000, 7_000_000])
        ->and(callCosts([json_encode(['call' => 1, 'step' => 'ear_1', 'model' => 'soniox', 'sound_s' => 3600, 'translates' => false])])->rows()[0]['micros'])->toBe(1_250_000)
        ->and(file_get_contents(resource_path('madad/made-up-hour.jsonl')))->not->toMatch('/cost|price|usd/i')
        ->and(file_get_contents(app_path('Services/Madad/Costs/CallCosts.php')).file_get_contents(app_path('Services/Madad/Costs/AnswerTokens.php')))->not->toMatch('/\d\.\d*[1-9]/');
});

it('reads the counts of every company', function (mixed $answer, array $tokens) {
    $said = AnswerTokens::of($answer);
    expect($said?->attempts)->toHaveCount(1)->and(array_values($said->attempts[0]['tokens']))->toBe($tokens);
})->with([
    'Claude: the cache is beside the input' => [['usage' => ['input_tokens' => 40, 'cache_read_input_tokens' => 2000, 'cache_creation_input_tokens' => 300, 'output_tokens' => 12]], [40, 2000, 300, 12]],
    'the relay' => [['usage' => ['input_tokens' => 40, 'cached_input_tokens' => 2000, 'cache_write_tokens' => 300, 'output_tokens' => 12]], [40, 2000, 300, 12]],
    'OpenAI, responses: the cache is inside the input' => [['usage' => ['input_tokens' => 900, 'input_tokens_details' => ['cached_tokens' => 600], 'output_tokens' => 80]], [300, 600, 0, 80]],
    'OpenAI and Groq, chat' => [['usage' => ['prompt_tokens' => 900, 'prompt_tokens_details' => ['cached_tokens' => 600], 'completion_tokens' => 80]], [300, 600, 0, 80]],
    'Gemini: thinking is written too' => [['usageMetadata' => ['promptTokenCount' => 900, 'cachedContentTokenCount' => 100, 'candidatesTokenCount' => 14, 'thoughtsTokenCount' => 60]], [800, 100, 0, 74]],
    'a stream of Claude: the last count of the answer' => ["event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"model\":\"claude-opus-5-5\",\"usage\":{\"input_tokens\":40,\"cache_read_input_tokens\":2000,\"cache_creation_input_tokens\":0,\"output_tokens\":1}}}\n\nevent: message_delta\ndata: {\"type\":\"message_delta\",\"delta\":{\"stop_reason\":\"end_turn\"},\"usage\":{\"input_tokens\":null,\"output_tokens\":57}}\n\n", [40, 2000, 0, 57]],
]);

it('reads the counts of a stream that brings them in the same line as Arabic or Urdu words', function (string $stream, array $tokens) {
    // The second byte of the letter meem is also an old sign for the end of a line.
    expect(array_values(AnswerTokens::of($stream)?->attempts[0]['tokens'] ?? []))->toBe($tokens);
})->with([
    'Gemini' => ["data: {\"candidates\":[{\"content\":{\"parts\":[{\"text\":\"نعم، تمام\"}]}}],\"usageMetadata\":{\"promptTokenCount\":900,\"candidatesTokenCount\":14}}\n\n", [900, 0, 0, 14]],
    'OpenAI' => ["event: response.completed\r\ndata: {\"type\":\"response.completed\",\"response\":{\"output\":[{\"text\":\"معلوم ہے\"}],\"usage\":{\"input_tokens\":900,\"input_tokens_details\":{\"cached_tokens\":600},\"output_tokens\":80}}}\r\n\r\n", [300, 600, 0, 80]],
]);

it('takes nothing for a count that is none', function (mixed $answer) {
    expect(AnswerTokens::of($answer))->toBeNull();
})->with([[null], [7], ['data: nonsense'], [['usage' => []]], [['usage' => ['input_tokens' => '900', 'output_tokens' => 1]]], [['usage' => ['input_tokens' => -1, 'output_tokens' => 1]]],
    [['usage' => ['input_tokens' => 5e30, 'output_tokens' => 1]]], [['usage' => ['input_tokens' => 5, 'iterations' => [1, 2]]]]]);

it('bills every attempt at its own model', function () {
    $one = ['input_tokens' => 1_000_000, 'output_tokens' => 0];
    $costs = callCosts([costLine('sentence', costAnswer([...$one, 'iterations' => [$one, [...$one, 'model' => 'claude-haiku-5-5']]], 'claude-haiku-5-5'), ['model' => 'claude-opus-5-5'])]);
    $none = ['cached' => 0, 'written' => 0, 'output' => 0];
    expect($costs->rows()[0]['micros'])->toBe(Pricing::cost('claude-opus-5-5', ['input' => 1_000_000, ...$none]) + Pricing::cost('claude-haiku-5-5', ['input' => 1_000_000, ...$none]))
        ->and($costs->rows()[0]['model'])->toBe('claude-opus-5-5')->and($costs->rows()[0]['tokens']['input'])->toBe(2_000_000);
});

it('prices a clip as its engine does, and what the engine counted goes first', function (array $fields, mixed $answer, int $micros) {
    $row = callCosts([costLine('ear_2', $answer, $fields)])->rows()[0];
    expect($row['micros'])->toBe($micros)->and($row['short'])->toBeFalse()->and($row['model'])->toBe($fields['model']);
})->with([
    'a short clip is billed longer' => [['model' => 'mai-2.5', 'sound_s' => 2], [], 309],
    'names cost more an hour, and each one' => [['model' => 'scribe-v3', 'sound_s' => 3600, 'names' => 2], [], 250_028],
    'without names' => [['model' => 'scribe-v3', 'sound_s' => 3600], [], 200_000],
    'whole seconds' => [['model' => 'gpt-transcribe', 'sound_s' => 2.4], [], 450],
    'counted by the driver' => [['model' => 'scribe-v3', 'sound_s' => 3600], ['text' => 'Made up.', 'ms' => 640, 'cost_usd' => 0.000417], 417],
]);

it('prices a judge from the engines\' list, and never says that a model without a price is free', function () {
    $judge = costLine('judge', ['modelVersion' => 'gemini-3.8-flash', 'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 10]]);
    $dated = costLine('judge', ['model' => 'gpt-6.3-astra-2026-11-03', 'usage' => ['input_tokens' => 100, 'output_tokens' => 10]], ['model' => 'gpt-6.3-astra']);
    expect(callCosts([$judge])->rows()[0]['micros'])->toBe(225)->and(callCosts([$dated])->rows()[0]['micros'])->toBe(1_200)
        ->and(gapsOf(callCosts([$dated], false)))->toBe(['price']);
    config(['assist.models.claude-haiku-5-5.price' => ['input' => 0, 'cache_write' => 0, 'cache_read' => 0, 'output' => 0]]);
    expect(gapsOf(callCosts([costLine('first_look', costAnswer(['input_tokens' => 9, 'output_tokens' => 9]))])))->toBe(['price']);
});

/** Today's price list without what it did not always have: fast mode, the cache of an hour and the price of a search. */
function shortPriceList(): void
{
    config(['assist.web_search' => null]);
    foreach (config('assist.models') as $model => $row) {
        unset($row['fast'], $row['price']['cache_write_1h'], $row['long_context']['cache_write_1h']);
        config(["assist.models.{$model}" => $row]);
    }
}

it('says at least, and why, when the bill is higher than the sum', function (mixed $answer, array $fields, string $gap) {
    shortPriceList();
    $costs = callCosts([costLine('sentence', $answer, $fields)]);
    expect(gapsOf($costs))->toBe([$gap])->and($costs->rows()[0]['short'])->toBeTrue();
    [$code, $said] = costTable([costLine('sentence', $answer, $fields), '{"call":1,"length_s":60}']);
    expect($code)->toBe(0)->and($said)->toContain('at least ', CallCosts::GAPS[$gap]);
})->with([
    'a model no list has' => [costAnswer(['input_tokens' => 9, 'output_tokens' => 9], 'claude-made-up-9'), ['model' => 'claude-made-up-9'], 'price'],
    'another model answered' => [costAnswer(['input_tokens' => 9, 'output_tokens' => 9], 'claude-made-up-9'), ['model' => 'claude-opus-5-5'], 'price'],
    'no counts' => [['content' => []], ['model' => 'claude-opus-5-5'], 'counts'],
    'fast mode, which our list has no price for' => [costAnswer(['input_tokens' => 9, 'output_tokens' => 9, 'speed' => 'fast'], 'claude-opus-5-5'), [], 'fast'],
    'a cache for an hour' => [costAnswer(['input_tokens' => 9, 'cache_creation_input_tokens' => 600, 'cache_creation' => ['ephemeral_1h_input_tokens' => 600], 'output_tokens' => 9], 'claude-opus-5-5'), [], 'hour'],
    'a web search' => [costAnswer(['input_tokens' => 9, 'output_tokens' => 9, 'server_tool_use' => ['web_search_requests' => 1]], 'claude-opus-5-5'), [], 'search'],
    'no answer in time' => [['error' => 'timeout'], ['model' => 'claude-opus-5-5', 'ms' => 1200], 'lost'],
]);

it('takes the prices of fast mode, of the one-hour cache and of a search as soon as the list has them', function () {
    config(['assist.models.claude-opus-5-5' => ['price' => ['input' => 4, 'cache_write' => 5, 'cache_write_1h' => 8, 'cache_read' => 0.2, 'output' => 20],
        'fast' => ['input' => 8, 'cache_write' => 10, 'cache_write_1h' => 16, 'cache_read' => 0.4, 'output' => 40]], 'assist.web_search' => 10]);
    $usage = ['input_tokens' => 1_000, 'cache_read_input_tokens' => 20_000, 'cache_creation_input_tokens' => 1_000, 'output_tokens' => 100];
    $row = fn (string $step, array $more): array => callCosts([costLine($step, costAnswer([...$usage, ...$more], 'claude-opus-5-5'))])->rows()[0];
    $hour = ['cache_creation' => ['ephemeral_1h_input_tokens' => 1_000]];
    expect($row('sentence', []))->toMatchArray(['micros' => 15_000, 'fast' => 30_000, 'short' => false])
        ->and($row('sentence', ['speed' => 'fast']))->toMatchArray(['micros' => 30_000, 'fast' => 30_000, 'short' => false])
        ->and($row('sentence', $hour))->toMatchArray(['micros' => 18_000, 'fast' => 36_000, 'short' => false])
        ->and($row('answer', ['server_tool_use' => ['web_search_requests' => 2]]))->toMatchArray(['micros' => 35_000, 'fast' => null, 'short' => false]);
    config(['assist.models.claude-haiku-5-5.long_context.cache_write_1h' => 1.0]);
    expect(callCosts([costLine('first_look', costAnswer(['input_tokens' => 0, 'cache_creation_input_tokens' => 200_000, 'cache_creation' => ['ephemeral_1h_input_tokens' => 200_000], 'output_tokens' => 0]))])->rows()[0]['micros'])->toBe(200_000);
});

it('shows what fast mode would add, for What to say alone', function () {
    shortPriceList();
    $lines = ['{"call":1,"length_s":3600}', costLine('sentence', costAnswer(['input_tokens' => 1_000_000, 'output_tokens' => 0], 'claude-opus-5-5')), costLine('after_call', costAnswer(['input_tokens' => 1_000_000, 'output_tokens' => 0], 'claude-opus-5-5'))];
    expect(costTable($lines)[1])->toMatch('/What to say .*\| 4\.000 +\| no price in the list /')->toMatch('/Together .*\| 8\.000 +\| +\|/');
    config(['assist.models.claude-opus-5-5.fast' => ['input' => 8, 'cache_write' => 10, 'cache_read' => 0.4, 'output' => 40]]);
    expect(costTable($lines)[1])->toMatch('/What to say .*\| 4\.000 +\| 8\.000 /')->toMatch('/Reading a finished .*\| 4\.000 +\| +\|/')->toMatch('/Together .*\| 8\.000 +\| 12\.000 /');
});

it('reads the line every part of Madad writes for a request', function () {
    shortPriceList();
    $line = ['call' => 'a', 'kind' => 'sentence', 'model' => 'claude-opus-5-5', 'at_ms' => 62_400, 'input' => 1_000, 'cached' => 20_000, 'written' => 0, 'output' => 100, 'first_ms' => 900, 'total_ms' => 2_100, 'micro_usd' => 1, 'how' => 'estimated'];
    $row = callCosts([json_encode($line)])->rows()[0];
    expect($row)->toMatchArray(['step' => 'What to say', 'micros' => 10_000, 'half_ms' => 2_100, 'first_ms' => 900, 'how' => 'estimated'])
        ->and(gapsOf(callCosts([json_encode([...$line, 'speed' => 'fast', 'cache' => '1h', 'written' => 9, 'searches' => 1])])))->toBe(['fast', 'hour', 'search'])
        ->and(callCosts([json_encode(['call' => 'a', 'kind' => 'judge', 'model' => 'gemini-3.8-flash', 'total_ms' => 900, 'micro_usd' => 1_340, 'how' => 'measured'])])->rows()[0])->toMatchArray(['micros' => 1_340, 'half_ms' => 900, 'short' => false])
        ->and(callCosts([json_encode($line), json_encode([...$line, 'how' => 'measured'])])->rows()[0]['how'])->toBe('measured, estimated');
});

it('counts an answer that was refused as none, for nothing', function () {
    $costs = callCosts([costLine('ear_2', ['error' => 'busy', 'ms' => 90], ['model' => 'mai-2.5', 'sound_s' => 6])]);
    expect($costs->gaps())->toBe([])->and($costs->rows()[0])->toMatchArray(['answers' => 1, 'none' => 1, 'micros' => 0, 'half_ms' => 90]);
});

it('says when the cache is not read', function () {
    $ask = fn (int $cached, int $input = 900, int $call = 1): string => costLine('first_look', costAnswer(['input_tokens' => $input, 'cache_read_input_tokens' => $cached, 'output_tokens' => 9]), ['call' => $call]);
    expect(callCosts([$ask(0), $ask(700), $ask(0, 900, 2)])->cold())->toBe([])          // the first request of a call fills it
        ->and(callCosts([$ask(0, 300), $ask(0, 300)])->cold())->toBe([])                 // too short to be kept
        ->and(callCosts([$ask(0), $ask(0), $ask(700)])->cold())->toBe([['step' => 'First look', 'model' => 'claude-haiku-5-5', 'times' => 1, 'of' => 2]]);
    expect(costTable([$ask(0), $ask(0)])[1])->toContain('1 of 1 later requests read nothing from the cache');
    // A question to the web carries no file. When it writes one into the cache all the same, it counts.
    $web = fn (int $written): string => costLine('answer', costAnswer(['input_tokens' => 9_000, 'cache_creation_input_tokens' => $written, 'output_tokens' => 9]));
    expect(callCosts([$web(0), $web(0)])->cold())->toBe([])->and(callCosts([$web(700), $web(700)])->cold())->toHaveCount(1);
});

it('shows an hour from the calls whose length is known', function () {
    $ask = fn (int $call, int $times): string => costLine('translation', costAnswer(['input_tokens' => 1_000_000, 'output_tokens' => 0]), ['call' => $call, 'times' => $times]);
    config(['assist.models.claude-haiku-5-5' => ['price' => ['input' => 1.0, 'cache_write' => 0, 'cache_read' => 0, 'output' => 0]]]);
    $lines = ['{"call":1,"length_s":1800}', $ask(1, 2), $ask(2, 4), '{"call":2,"length_s":5400}', $ask(3, 100)];
    $costs = callCosts($lines);
    expect($costs->hours())->toBe(2.0)->and(CallCosts::total($costs->rows(timed: true))['micros'])->toBe(6_000_000)
        ->and(CallCosts::total($costs->rows())['micros'])->toBe(106_000_000)->and(CallCosts::total($costs->rows(2))['micros'])->toBe(4_000_000);
    [$code, $said] = costTable($lines);
    expect($code)->toBe(0)
        ->and($said)->toMatch('/Call 1 +\| 30\.0 +\| 2 +\|.*\| 2\.000 +\| 4\.000 /')->toMatch('/Call 2 +\| 90\.0 +\| 4 +\|.*\| 4\.000 +\| 2\.667 /')
        ->and($said)->toMatch('/Call 3 +\| not said +\| 100 +\|.*\| 100\.000 +\| +\|/')
        ->and($said)->toMatch('/Together +\| +\| 3 +\| 3,000,000 +\|.*\| 3\.000 /');
});

it('says in which time half and 95 of 100 were there', function () {
    $ask = fn (int $ms, int $times): string => costLine('sentence', costAnswer(['input_tokens' => 1, 'output_tokens' => 1]), ['ms' => $ms, 'first_ms' => intdiv($ms, 2), 'times' => $times]);
    expect(callCosts([$ask(3000, 5), $ask(400, 60), $ask(900, 35)])->rows()[0])->toMatchArray(['answers' => 100, 'half_ms' => 400, 'most_ms' => 900, 'first_ms' => 450])
        ->and(callCosts([$ask(3000, 6), $ask(400, 60), $ask(900, 34)])->rows()[0])->toMatchArray(['half_ms' => 400, 'most_ms' => 3000]);
});

it('says which line it left out, and does not end well', function (string $line, string $problem) {
    [$code, $said] = costTable(['{"call":1,"length_s":60}', $line, costLine('first_look', costAnswer(['input_tokens' => 1, 'output_tokens' => 1]))]);
    expect($code)->toBe(1)->and($said)->toContain('File 1, line 2: it '.CallCosts::PROBLEMS[$problem], 'First look');
})->with([
    ['{"call": 1, "step', 'json'], ['[1]', 'json'], ['{"step":"judge","answer":{}}', 'call'], ['{"call":1,"step":"tea","answer":{}}', 'step'], ['{"call":1}', 'step'],
    ['{"call":1,"step":"judge"}', 'answer'], ['{"call":1,"step":"ear_1","answer":{}}', 'answer'], ['{"call":1,"step":"judge","answer":{},"ms":-1}', 'number'],
    ['{"call":1,"step":"judge","answer":{},"how":"guessed"}', 'how'], ['{"call":1,"step":"judge","answer":{},"times":1.5}', 'number'], ['{"call":1,"step":"judge","answer":{},"times":9000000000}', 'number'], ['{"call":1,"length_s":"60"}', 'number'],
]);

it('does not end well without an answer to count', function () {
    expect(Artisan::call('echoledger:call-costs', ['file' => ['/nowhere/marker-khalid.jsonl']]))->toBe(1)
        ->and(Artisan::output())->toContain('File 1 cannot be read.', 'There is no answer to count.')->not->toContain('khalid');
});

it('prints nothing of what people said, no name and no key', function () {
    $marker = 'marker-khalid-4500';
    $answers = [
        costAnswer(['input_tokens' => 9, 'output_tokens' => 9, 'speed' => $marker, $marker => $marker], $marker),
        ['text' => $marker, 'words' => [['text' => $marker]], 'ms' => 5, 'cost_usd' => 0.001], ['error' => $marker], ['error' => ['message' => $marker]],
        "data: {\"model\":\"{$marker}\",\"usage\":{\"input_tokens\":\"{$marker}\"}}", $marker, [$marker], ['usage' => ['input_tokens' => 1, 'iterations' => [['model' => $marker], ['model' => $marker]]]],
    ];
    $lines = [$marker, "{\"call\":\"{$marker}\",\"length_s\":60}", "{\"call\":\"{$marker}\",\"step\":\"{$marker}\"}", "{\"call\":\"{$marker}\",\"step\":\"ear_1\",\"model\":\"{$marker}\",\"sound_s\":6}"];
    foreach ($answers as $answer) {
        $lines[] = costLine('ear_2', $answer, ['call' => $marker, 'model' => $marker, 'key' => $marker]);
        $lines[] = costLine('judge', $answer, ['call' => 2, $marker => $marker]);
    }
    foreach (['ms', 'first_ms', 'total_ms', 'at_ms', 'times', 'sound_s', 'length_s', 'names', 'micro_usd', 'how', 'kind', 'speed', 'cache', 'searches', 'input', 'output'] as $field) {
        $lines[] = costLine('judge', [], [$field => $marker]);
        $lines[] = json_encode(['call' => $marker, 'kind' => 'judge', 'model' => $marker, 'input' => 1, 'output' => 1, $field => $marker]);
    }
    [, $said] = costTable($lines, engineList()."\n{$marker}\n".json_encode(['id' => 'x', 'models' => [[$marker]], 'price' => $marker]));
    expect($said)->toContain('One answer, on average', 'Call 2', CallCosts::NOT_LISTED)->not->toContain('khalid')->not->toContain('4500')->not->toContain('4,500');
});

it('shows a made-up hour when no file is given, and says that it is made up', function () {
    $list = (string) tempnam(sys_get_temp_dir(), 'costs');
    file_put_contents($list, engineList());
    expect(Artisan::call('echoledger:call-costs', ['--engines' => $list]))->toBe(0);
    unlink($list);
    expect(Artisan::output())->toContain('A made-up hour', 'Second ear (ear 2)', 'First look', 'What to say', 'Together', 'estimated')->not->toContain(CallCosts::NOT_LISTED)->not->toContain('left out');
});

/**
 * What one call may cost is the owner's to decide. This sentence is true for it, and whoever changes a price, a model or a limit
 * reads here what it means for a call. The order is the relay's (Kind::leaves in services/assist-relay/src/checks/used.rs).
 */
it('says in plain words how long the money of one call lasts, and what ends first', function (int $kept, string $words) {
    $costs = app(CallCosts::class);
    $costs->engines((string) file_get_contents(resource_path('madad/engines.jsonl')));
    foreach (file(resource_path('madad/made-up-hour.jsonl'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $costs->add($line);
    }
    $rows = $costs->rows(timed: true);
    $anHour = static fn (string ...$steps): float => array_sum(array_column(array_filter($rows, static fn (array $row): bool => in_array($row['step'], $steps, true)), 'micros')) / 10_000 / $costs->hours();
    $kinds = ['answers' => [60, $anHour('Answer to a question')], 'sentences' => [75, $anHour('What to say')], 'first looks' => [90, $anHour('First look')],
        'the second ear, the judges and the translation' => [100, $anHour('Second ear (ear 2)', 'Listen again', 'Judge', 'Translation of a line')]];
    $call = (int) config('madad.MA-04d.ticket_cents') - $kept;
    $hour = array_sum(array_column($kinds, 1));
    [$minutes, $spent, $ends] = [0.0, 0.0, []];
    foreach ($kinds as $name => [$until, $cents]) {
        $minutes += 60 * ($call * $until / 100 - $spent) / $hour;
        $spent = $call * $until / 100;
        $hour -= $cents;
        $ends[] = "{$name} after ".round($minutes);
    }

    expect('An hour of everything costs '.round(array_sum(array_column($kinds, 1))).' cents, a call may spend '.$call.' while it runs. These end, in minutes: '.implode(', ', $ends).'.')->toBe($words);
})->with([
    'finished calls are not read' => [0, 'An hour of everything costs 203 cents, a call may spend 150 while it runs. These end, in minutes: answers after 27, sentences after 34, first looks after 43, the second ear, the judges and the translation after 63.'],
    'finished calls are read' => [fn (): int => (int) config('madad.MA-04d.after_call_cents'), 'An hour of everything costs 203 cents, a call may spend 65 while it runs. These end, in minutes: answers after 12, sentences after 15, first looks after 19, the second ear, the judges and the translation after 27.'],
]);
