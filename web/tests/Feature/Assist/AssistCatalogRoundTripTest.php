<?php

declare(strict_types=1);

use App\Services\Assist\AssistRoutes;
use App\Services\Assist\Http\Pricing;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';

uses(ApiClient::class);

/*
 * The route catalog's round trip (V23-07): config/assist.php → GET /api/internal/assist/providers → the relay's catalog
 * parser. The relay takes the server's routes in place of its own, so what the server serves must be what the relay
 * reads (its `Route` refuses an unknown field, and a refused catalog keeps the old one): Go deeper streamed, never held
 * until complete, with its fallback settings. The endpoint's JSON is the fixture a relay test parses
 * (services/assist-relay/tests/fixtures/catalog_from_server.json; ASSIST_WRITE_FIXTURES=1 writes it again).
 */

beforeEach(fn () => assistRelaySetUp());

const CATALOG_FIXTURE = 'services/assist-relay/tests/fixtures/catalog_from_server.json';

function catalogCall(object $test): TestResponse
{
    return $test->call('GET', '/api/internal/assist/providers', [], [], [], test()->transformHeadersToServerVars(relayHeaders('GET', '/api/internal/assist/providers')));
}

/** The relay's lists of [screen_help] in relay.toml, by name (`models`, `light_models`, …). */
function relayScreenLists(): array
{
    $toml = (string) file_get_contents(dirname(__DIR__, 4).'/services/assist-relay/config/relay.toml');
    $section = (string) preg_replace('/^.*?\n\[screen_help\]\n(.*?)\n\[.*$/s', '$1', $toml);
    preg_match_all('/^(\w+) = \[(.*?)\]$/m', $section, $found, PREG_SET_ORDER);
    $lists = [];
    foreach ($found as [, $name, $items]) {
        preg_match_all('/"([^"]+)"/', $items, $values);
        $lists[$name] = $values[1];
    }

    return $lists;
}

/** The models' prices in relay.toml, US$ per million tokens, by model. */
function relayPrices(): array
{
    $toml = (string) file_get_contents(dirname(__DIR__, 4).'/services/assist-relay/config/relay.toml');
    preg_match_all('/^\[models\."([^"]+)"\]\n(.*?)(?=^\[|\z)/ms', $toml, $models, PREG_SET_ORDER);
    $prices = [];
    foreach ($models as [, $model, $body]) {
        preg_match('/^price = \{ (.*) \}$/m', $body, $line);
        preg_match_all('/(\w+) = ([0-9.]+)/', $line[1] ?? '', $pairs, PREG_SET_ORDER);
        $prices[$model] = array_map(floatval(...), array_column($pairs, 2, 1));
    }

    return $prices;
}

it('has one price for a model in the server and in the relay, and Groq\'s own for the answer\'s backup model', function () {
    // An hour of cache has no field in relay.toml: the relay works it out (the next test).
    $server = array_map(fn (array $model): array => Arr::except($model['price'], 'cache_write_1h'), (array) config('assist.models'));

    expect($server)->toHaveCount(10)->and(relayPrices())->toEqual($server)
        // console.groq.com/docs/model/openai/gpt-oss-120b, 25 December 2026.
        ->and($server['openai/gpt-oss-120b'])->toBe(['input' => 0.33, 'cache_write' => 0.33, 'cache_read' => 0.17, 'output' => 0.71]);
});

it('prices an hour of cache alike in the server and in the relay', function () {
    $budget = (string) file_get_contents(dirname(__DIR__, 4).'/services/assist-relay/src/budget.rs');

    expect(preg_match('/^pub const HOUR_WRITE_TIMES_INPUT: f64 = ([0-9.]+);$/m', $budget, $found))->toBe(1)
        ->and((float) $found[1])->toBe(Pricing::HOUR_WRITE_TIMES_INPUT);
});

it('serves the routes in the relay\'s shape: Go deeper streamed with its fallback settings, the answer on the fast model', function () {
    $routes = catalogCall($this)->assertOk()->json('routes');

    expect(array_keys($routes))->toBe(['answer', 'deeper_standard', 'deeper_best', 'hedge_after_ms', 'deeper_gap_ms', 'idle_refresh_secs', 'deeper_refresh_secs']);
    foreach (['answer', 'deeper_standard', 'deeper_best'] as $name) {
        // Only the fields the relay's Route reads (it refuses any other), and options as an object of plain values.
        expect(array_diff(array_keys($routes[$name]), ['model', 'fallback', 'options', 'max_output_tokens', 'first_token_timeout_ms', 'stream', 'thinking_tokens']))->toBe([], $name)
            ->and(is_array($routes[$name]['options']))->toBeTrue();
        foreach ($routes[$name]['options'] as $value) {
            expect(is_scalar($value))->toBeTrue($name);
        }
    }
    $deeperOptions = ['effort' => 'medium', 'thinking' => 'adaptive', 'fallbacks' => 'default', 'cache_ttl' => '1h'];
    expect($routes['deeper_standard'])->toMatchArray(['model' => 'claude-sonnet-5-5', 'fallback' => null, 'stream' => true, 'max_output_tokens' => 1500, 'thinking_tokens' => 2048, 'first_token_timeout_ms' => 6000])
        ->and($routes['deeper_standard']['options'])->toBe($deeperOptions)
        ->and($routes['deeper_best'])->toMatchArray(['model' => 'claude-opus-5-5', 'stream' => true])
        ->and($routes['deeper_best']['options'])->toBe($deeperOptions)
        ->and($routes['answer'])->toMatchArray(['model' => 'claude-haiku-5-5', 'fallback' => 'openai/gpt-oss-120b', 'stream' => false, 'thinking_tokens' => 0, 'first_token_timeout_ms' => null])
        ->and($routes['answer']['options'])->toBe([])
        ->and([$routes['hedge_after_ms'], $routes['deeper_gap_ms'], $routes['idle_refresh_secs'], $routes['deeper_refresh_secs']])->toBe([1200, 5000, 270, 3000]);
    // Empty options are an object, never a list the relay can't read as a table.
    expect(catalogCall($this)->getContent())->toContain('"options":{}');
});

it('keeps Go deeper and screen help\'s Go deeper streaming in the server\'s catalog, with the fallback beta for Go deeper', function () {
    expect(config('assist.routes.deeper.hold_until_complete'))->toBeFalse()
        ->and(config('assist.routes.screen_deeper.hold_until_complete'))->toBeFalse()
        ->and(config('assist.routes.deeper.options.fallbacks'))->toBe('default')
        ->and(config('assist.routes.deeper.beta'))->toBe('server-side-fallback-2026-07-01')
        ->and(AssistRoutes::streams('deeper'))->toBeTrue()
        ->and(AssistRoutes::streams('answer'))->toBeFalse('the answer route follows its model: Haiku streams anyway')
        // Sonnet and Opus stay held where no route says otherwise (the automatic upgrade).
        ->and(config('assist.models.claude-sonnet-5-5.hold_until_complete'))->toBeTrue()
        ->and(config('assist.models.claude-opus-5-5.hold_until_complete'))->toBeTrue();
    // The lane HTTP mode runs Go deeper on: the route's options over the model's own, its timeout and thinking room.
    expect(AssistRoutes::lane('deeper', 'claude-sonnet-5-5'))->toMatchArray(['first_token_ms' => 6000, 'stream' => true, 'thinking_tokens' => 2048, 'beta' => 'server-side-fallback-2026-07-01'])
        ->and(AssistRoutes::lane('deeper', 'claude-sonnet-5-5')['options'])->toMatchArray(['effort' => 'medium', 'thinking' => 'adaptive', 'fallbacks' => 'default'])
        // Light: the fast model as it answers, Go deeper's task only.
        ->and(AssistRoutes::lane('deeper', 'claude-haiku-5-5'))->toMatchArray(['options' => ['effort' => 'low', 'thinking' => 'disabled'], 'first_token_ms' => null, 'thinking_tokens' => 0, 'beta' => null])
        ->and(AssistRoutes::lane('answer', 'openai/gpt-oss-120b')['options'])->toBe(['reasoning_effort' => 'low']);
});

it('never routes a plain screen look past CA-C2: Sonnet on Standard and Best, Haiku on Light, as relay.toml has it', function () {
    $relay = relayScreenLists();
    expect([AssistRoutes::model('screen', 'standard'), AssistRoutes::fallback('screen')])->toBe($relay['models'])
        ->and([AssistRoutes::model('screen', 'best'), AssistRoutes::fallback('screen')])->toBe($relay['models'])
        ->and([AssistRoutes::model('screen', 'light')])->toBe($relay['light_models'])
        ->and([AssistRoutes::model('screen_deeper', 'standard'), AssistRoutes::fallback('screen_deeper')])->toBe($relay['deeper_models'])
        ->and([AssistRoutes::model('screen_deeper', 'best'), AssistRoutes::fallback('screen_deeper')])->toBe($relay['best_models'])
        // The catalog serves no screen route: the relay's own lists always apply.
        ->and(catalogCall($this)->json('routes'))->not->toHaveKey('screen');
});

it('lets the relay token use the deeper models of the plan\'s tiers only: Free Light, Pro Standard, Business Best', function () {
    $models = fn (string $plan): array => relayClaims($this->api(Fx::token(assistPerson($plan)))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated()->json('relay.token'))['models'];

    expect($models('free'))->toBe(['claude-haiku-5-5', 'openai/gpt-oss-120b']);
    app('auth')->forgetGuards();
    expect($models('pro'))->toContain('claude-sonnet-5-5')->not->toContain('claude-opus-5-5');
    app('auth')->forgetGuards();
    expect($models('business'))->toContain('claude-sonnet-5-5')->toContain('claude-opus-5-5');
    expect(AssistRoutes::tiers(['fast']))->toBe(['light'])
        ->and(AssistRoutes::tiers(['fast', 'balanced']))->toBe(['light', 'standard'])
        ->and(AssistRoutes::tiers(['fast', 'balanced', 'deep', 'max']))->toBe(['light', 'standard', 'best'])
        ->and(AssistRoutes::models(['light']))->toBe(['claude-haiku-5-5', 'openai/gpt-oss-120b']);
});

it('is the JSON the relay\'s catalog test parses', function () {
    $served = catalogCall($this)->assertOk()->json();
    expect($served['keys'])->toBe([], 'no key in the fixture: the test stores none');
    $path = dirname(__DIR__, 4).'/'.CATALOG_FIXTURE;
    $json = json_encode($served, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)."\n";
    // `keys` and `options` must stay objects in the file, as served.
    $json = str_replace(['"keys": []', '"options": []'], ['"keys": {}', '"options": {}'], $json);
    if (getenv('ASSIST_WRITE_FIXTURES') === '1') {
        file_put_contents($path, $json);
    }
    expect(is_file($path))->toBeTrue('missing: run this test once with ASSIST_WRITE_FIXTURES=1')
        ->and(json_decode((string) file_get_contents($path), true))->toBe(json_decode($json, true), 'the served catalog changed: run with ASSIST_WRITE_FIXTURES=1 and run the relay\'s tests')
        ->and((string) file_get_contents($path))->toContain('"options": {}')->toContain('"keys": {}');
});
