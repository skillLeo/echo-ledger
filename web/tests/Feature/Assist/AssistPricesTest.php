<?php

declare(strict_types=1);

use App\Models\AssistUsage;
use App\Services\Assist\AssistModels;
use App\Services\Assist\AssistReport;
use App\Services\Assist\AssistRoutes;
use App\Services\Assist\AssistTransport;
use App\Services\Assist\Http\Ai\AnthropicModels;
use App\Services\Assist\Http\Ai\ModelEvent;
use App\Services\Assist\Http\Ai\ModelRequest;
use App\Services\Assist\Http\Origin;
use App\Services\Assist\Http\Pricing;
use App\Services\Assist\Http\Prompt\PromptBuilder;
use App\Services\Assist\Http\Prompt\Transcript;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\Feature\Security\Support\ApiClient;

require_once __DIR__.'/Support/assist_helpers.php';

uses(ApiClient::class);

/*
 * No call counts as free, and none as cheaper than it is: every model is found by its exact name, dots and all; one the
 * list doesn't know costs the dearest price; and a cache kept for an hour costs what the provider asks for an hour.
 */

beforeEach(function () {
    assistRelaySetUp();
    app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
    config(['assist.http.hold_max_ms' => 300, 'assist.http.hold_poll_ms' => 10, 'assist.http.card_check_ms' => 0]);
});

/** @return array<string, array{string}> every model of the list */
dataset('listed models', fn (): array => array_map(fn (string $m): array => [$m], array_combine($names = array_keys((require dirname(__DIR__, 3).'/config/assist.php')['models']), $names)));

/** The counts of the last event of a stream that starts with [$start] and ends with [$end], asked with [$options]. */
function pricedStream(array $start, array $end, array $options): ModelEvent
{
    $events = [
        ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => $start]],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => $end],
        ['type' => 'message_stop'],
    ];
    $body = implode('', array_map(fn (array $e): string => 'event: '.$e['type']."\ndata: ".json_encode($e)."\n\n", $events));
    $transport = new class($body) implements ClientInterface
    {
        public function __construct(private readonly string $body) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response(200, ['Content-Type' => 'text/event-stream'], $this->body);
        }
    };
    app(CredentialVault::class)->put('anthropic', 'api_key', 'test-only-not-a-key');
    $transcript = Transcript::fromConfig();
    $transcript->push(['id' => 'o-1', 'channel' => 'other', 'text' => 'What is your notice period?', 'start_ms' => 1000]);
    $prompt = PromptBuilder::shipped()->build([], $transcript, Origin::answer('o-1', 'What is your notice period?'), 'full');
    $seen = iterator_to_array((new AnthropicModels(app(CredentialVault::class), $transport))->stream(new ModelRequest('claude-sonnet-5-5', 'anthropic', $prompt, 300, $options, 6.0, 10.0)), false);

    return end($seen);
}

it('finds every model of the list by its name, with a price above nothing', function (string $model) {
    $tokens = ['input' => 1000, 'cached' => 0, 'written' => 0, 'output' => 100];
    $spec = config('assist.models')[$model];
    $right = 1000 * $spec['price']['input'] + 100 * $spec['price']['output'];

    expect($right)->toBeGreaterThan(0)
        ->and(Pricing::cost($model, $tokens))->toBe((int) ceil($right))
        ->and(AssistReport::costUsd($model, $tokens))->toEqualWithDelta($right / 1_000_000, 1e-12)
        ->and(Pricing::bound($model, 1000, 0, 100))->toBe((int) ceil($right))
        ->and(AssistReport::worstCaseCentsOf($model, 1_000_000, 'Hello'))->toBeGreaterThanOrEqual((int) floor($spec['price']['output'] * 100))
        ->and(ModelRequest::firstTokenMs($model))->toBe($spec['first_token_timeout_ms'])
        ->and(AssistRoutes::lane('answer', $model)['options'])->toBe($spec['options'] ?? []);
})->with('listed models');

it('answers on a model with a dot in its name once it is switched on, and books its price', function () {
    $models = config('assist.models');
    $models['gemini-3.8-flash']['enabled'] = true;
    config(['assist.models' => $models, 'assist.routes.answer.models' => array_fill_keys(AssistRoutes::TIERS, 'gemini-3.8-flash')]);
    $fake = fakeAssistModels()->on('gemini-3.8-flash', ['One queue.', ['usage' => [1000, 0, 0, 100]]]);
    [$api, $id] = httpSession($this);

    assistLive($api, $id, ['type' => 'turn_final', 'turn_id' => 'o-1', 'channel' => 'other', 'text' => 'How would you design the payments queue?', 'start_ms' => 1000, 'end_ms' => 4000]);

    $usage = AssistUsage::query()->where('assist_session_id', $id)->where('kind', 'answer')->sole();
    // 1,000 x $1.50 + 100 x $7.50 per million.
    expect($fake->asked())->toBe(['gemini-3.8-flash'])
        ->and([$usage->provider, $usage->model, (float) $usage->cost_usd])->toBe(['gemini', 'gemini-3.8-flash', 0.00225]);
});

it('counts a model the list does not know at the dearest price it knows, never as free', function () {
    $tokens = ['input' => 1000, 'cached' => 0, 'written' => 0, 'output' => 100];

    expect(AssistModels::spec('claude-unknown-9'))->toBeNull()
        ->and(Pricing::cost('claude-unknown-9', $tokens))->toBe(Pricing::cost('claude-opus-4-8', $tokens))->toBe(7500)
        ->and(AssistReport::costUsd('claude-unknown-9', $tokens))->toBe(0.0075)
        // Before the call: more than any budget, so a report or an Ask never starts on it.
        ->and(AssistReport::worstCaseCentsOf('claude-unknown-9', 100, 'Hello'))->toBeGreaterThan(100_000_000);
});

it('knows the price of every model a declined question can be handed to', function () {
    // The provider's own lists, read on 25 December 2026 (platform.claude.com/docs/en/build-with-claude/
    // refusals-and-fallback/reference/fallback-models). A model that comes onto such a route needs a look at that page.
    $handedTo = [
        'claude-haiku-5-5' => [],
        'claude-sonnet-5-5' => ['claude-sonnet-5'],
        'claude-sonnet-5-6' => ['claude-sonnet-5-5', 'claude-sonnet-5'],
        'claude-opus-5-5' => ['claude-opus-5', 'claude-opus-4-8'],
    ];
    $asked = array_unique(array_merge(...array_map(
        fn (array $route): array => ($route['options']['fallbacks'] ?? 'none') === 'none' ? [] : array_values($route['models']), array_values(config('assist.routes')))));
    $tokens = ['input' => 1000, 'cached' => 1000, 'written' => 1000, 'output' => 1000, 'written_hour' => 1000];

    expect($asked)->toContain('claude-sonnet-5-5', 'claude-opus-5-5');
    foreach ($asked as $model) {
        expect($handedTo)->toHaveKey($model);
        foreach ($handedTo[$model] as $other) {
            expect(AssistModels::spec($other))->not->toBeNull($other)
                ->and(Pricing::cost($other, $tokens))->toBeGreaterThan(0)->toBeLessThanOrEqual(Pricing::dearest($tokens))
                ->and(Pricing::bound($other, 4000, 4000, 2948, true))->toBeLessThanOrEqual(Pricing::boundWithFallback($model, 4000, 4000, 2948, true));
        }
    }
});

it('prices a cache kept for an hour as the provider does: twice the input', function () {
    $written = fn (string $model, int $all, int $hour): int => Pricing::cost($model, ['input' => 0, 'cached' => 0, 'written' => $all, 'output' => 0, 'written_hour' => $hour]);

    // 20,000 tokens: Sonnet at $2.50 for five minutes and $4 for an hour, Opus at $5 and $8.
    expect([$written('claude-sonnet-5-5', 20000, 0), $written('claude-sonnet-5-5', 20000, 20000), $written('claude-sonnet-5-5', 20000, 15000)])->toBe([50000, 80000, 72500])
        ->and([$written('claude-opus-5-5', 20000, 0), $written('claude-opus-5-5', 20000, 20000)])->toBe([100000, 160000])
        // Haiku above its 100,000 tokens: $1.
        ->and($written('claude-haiku-5-5', 200000, 200000))->toBe(200000);
    foreach (config('assist.models') as $name => $spec) {
        foreach (array_filter([$spec['price'], $spec['long_context'] ?? null, $spec['fast'] ?? null]) as $card) {
            if ($spec['provider'] === 'anthropic') {
                expect($card['cache_write_1h'])->toEqualWithDelta($card['input'] * Pricing::HOUR_WRITE_TIMES_INPUT, 1e-9, $name);
            }
        }
    }
    // What is held back before the call covers an hour's cache, and only Go deeper's lanes hold for one.
    expect(Pricing::bound('claude-sonnet-5-5', 20000, 20000, 0, true))->toBe(80000)
        ->and(Pricing::bound('claude-sonnet-5-5', 20000, 20000, 0))->toBe(50000)
        ->and(AssistRoutes::cachesAnHour(AssistRoutes::lane('deeper', 'claude-sonnet-5-5')['options']))->toBeTrue()
        ->and(AssistRoutes::cachesAnHour(AssistRoutes::lane('answer', 'claude-haiku-5-5')['options']))->toBeFalse();
});

it('reads from the provider\'s counts what is kept for an hour', function () {
    $hour = ['effort' => 'medium', 'cache_ttl' => '1h'];
    $start = ['input_tokens' => 40, 'cache_creation_input_tokens' => 5000, 'cache_read_input_tokens' => 0, 'output_tokens' => 1];
    $split = [...$start, 'cache_creation' => ['ephemeral_5m_input_tokens' => 1000, 'ephemeral_1h_input_tokens' => 4000]];
    $counts = ['input' => 40, 'cached' => 0, 'written' => 5000, 'output' => 9];

    // Told apart at the start of the stream; the last event has only the sum.
    expect(pricedStream($split, ['output_tokens' => 9, 'cache_creation_input_tokens' => 5000], $hour)->usage)->toBe([...$counts, 'written_hour' => 4000])
        // Not told: all of it counts as asked for.
        ->and(pricedStream($start, ['output_tokens' => 9], $hour)->usage)->toBe([...$counts, 'written_hour' => 5000])
        ->and(pricedStream($start, ['output_tokens' => 9], ['effort' => 'low'])->usage)->toBe($counts);
    // With a server-side fallback each attempt has its own.
    $last = pricedStream($split, ['output_tokens' => 9, 'iterations' => [
        ['type' => 'message', ...$split, 'output_tokens' => 4],
        ['type' => 'fallback_message', 'model' => 'claude-opus-4-8', ...$start, 'output_tokens' => 5],
    ]], $hour);
    expect($last->usage)->toBe(['input' => 80, 'cached' => 0, 'written' => 10000, 'output' => 9, 'written_hour' => 9000])
        ->and(array_map(fn (array $a): int => $a['tokens']['written_hour'], $last->attempts))->toBe([4000, 5000]);
});

it('books Go deeper\'s hour of cache in the person\'s month', function () {
    $fake = fakeAssistModels()->on('claude-haiku-5-5', ['One queue.', ['usage' => [300, 0, 0, 10]]])->on('claude-sonnet-5-5', ['Fuller.', ['usage' => [100, 0, 20000, 10, 20000]]]);
    [$api, $id] = httpSession($this);
    assistLive($api, $id, ['type' => 'turn_final', 'turn_id' => 'o-1', 'channel' => 'other', 'text' => 'How would you design the payments queue?', 'start_ms' => 1000, 'end_ms' => 4000]);

    $end = collect(assistLive($api, $id, ['type' => 'go_deeper']))->firstWhere('event', 'suggestion_end')['data'];

    $usage = AssistUsage::query()->where('assist_session_id', $id)->where('kind', 'deeper')->sole();
    // 100 x $2 + 20,000 x $4 + 10 x $10 per million; $0.0503 at the price of five minutes.
    expect($fake->asked())->toBe(['claude-haiku-5-5', 'claude-sonnet-5-5'])
        ->and([(float) $usage->cost_usd, $usage->written_tokens])->toBe([0.0803, 20000])
        ->and($end['usage']['cost_usd'])->toBe(0.0803);
});

it('sends the relay only prices every released relay knows', function () {
    $served = $this->call('GET', '/api/internal/assist/providers', [], [], [], $this->transformHeadersToServerVars(relayHeaders('GET', '/api/internal/assist/providers')))->assertOk()->json('models');

    expect(array_keys($served))->toBe(array_keys(config('assist.models')));
    foreach ($served as $name => $model) {
        expect(array_keys($model['price']))->toBe(['input', 'cache_write', 'cache_read', 'output'], $name)
            ->and($model)->not->toHaveKey('fast');
    }
    expect(array_keys($served['claude-haiku-5-5']['long_context']))->toBe(['above_tokens', 'input', 'cache_write', 'cache_read', 'output']);
});
