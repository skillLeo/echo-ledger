<?php

declare(strict_types=1);

use App\Models\AssistRelayCheck;
use App\Services\Assist\AssistMonitor;
use App\Services\Assist\RelayHealth;
use App\Services\Assist\RelayWatch;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Process\Process;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\Support\PretendRelay\PretendRelay;

require_once __DIR__.'/Support/assist_helpers.php';
require_once __DIR__.'/../../Support/alarm_mails.php';

uses(ApiClient::class);

/*
 * A question to the relay gets lost now and then, because packets do, and its connection can stay silent to its end while a
 * new one at the same moment is answered. So after 1.2 s of silence the health check asks a second time, beside the first
 * (RelayHealth::ask). These tests meet a real server on this computer that stays silent, answers late or answers wrongly
 * (Tests\Support\PretendRelay), so the time limits, the connections and the certificate check are the real client's.
 */

beforeEach(function () {
    assistRelaySetUp(healthy: false);
    $this->relay = null;
    $this->questions = 0;
    Event::listen(RequestSending::class, function () {
        $this->questions++;
    });
});

afterEach(function () {
    RelayHealth::$resolveUsing = null;
    $this->relay?->stop();
});

/** One health check of a relay that does [$does] (server.php), one word for each connection: its report, and how long it took. */
function checkOfRelayThat(string $does): array
{
    test()->relay = new PretendRelay($does);
    $started = microtime(true);

    return [...RelayHealth::probe(PretendRelay::HOST), 'took' => microtime(true) - $started];
}

const RELAY_SILENT = ['ok' => false, 'version' => null, 'error' => 'The relay did not answer.'];

const RELAY_UP = ['ok' => true, 'version' => '1.0.3', 'contract' => '1.11.0', 'features' => ['companion'], 'error' => null];

describe('a question that gets lost', function () {
    it('is asked again over a new connection, and that answer counts', function (string $lost) {
        $report = checkOfRelayThat("{$lost} answers");

        expect($report)->toMatchArray([...RELAY_UP, 'second' => true])
            ->and($report['took'])->toBeGreaterThanOrEqual(1.2)->toBeLessThan(2.5)
            ->and($report['ms'])->toBeGreaterThanOrEqual(1200)
            ->and($this->relay->did())->toBe([$lost, 'answers'])
            ->and(array_unique($this->relay->ports()))->toHaveCount(2);
    })->with(['on the way there' => 'silent', 'on the way back' => 'hears']);

    it('leaves the second one time for a lost packet of its own', function () {
        expect(checkOfRelayThat('silent answers@1.3'))->toMatchArray([...RELAY_UP, 'second' => true]);
    });

    it('is no answer when the second one gets lost too, after the 3 seconds it always took', function (string $lost) {
        $report = checkOfRelayThat($lost);

        expect($report)->toMatchArray(RELAY_SILENT)
            ->and($report['took'])->toBeGreaterThanOrEqual(3.0)->toBeLessThan(4.0)
            ->and($this->relay->did())->toBe([$lost, $lost])
            ->and($this->questions)->toBe(2);
    })->with(['on the way there' => 'silent', 'on the way back' => 'hears']);

    it('shows a no to the second one as any other no, and follows no redirect', function (string $no, string $error) {
        $report = checkOfRelayThat("silent {$no}");

        expect($report)->toMatchArray(['ok' => false, 'error' => $error])
            ->and($report['took'])->toBeLessThan(4.0)
            ->and($this->relay->did())->toBe(['silent', $no]);
    })->with([
        'an error' => ['502', 'The relay answered HTTP 502.'],
        'a redirect' => ['302', 'The relay answered HTTP 302.'],
        'the certificate of another host' => ['another', 'The relay did not answer.'],
    ]);
});

describe('the first question', function () {
    it('is the only one when it is answered in time', function (string $does) {
        expect(checkOfRelayThat($does))->toMatchArray([...RELAY_UP, 'second' => false])
            ->and($this->questions)->toBe(1)
            ->and($this->relay->did())->toBe([$does]);
    })->with(['at once' => 'answers', 'a little late' => 'answers@0.6']);

    it('is the only one when the answer is a real no, which is shown as before', function (string $no, array $report) {
        expect(checkOfRelayThat("{$no} answers"))->toMatchArray($report)
            ->and($this->questions)->toBe(1)
            ->and($this->relay->did())->toBe([$no]);
    })->with([
        'an error' => ['502', ['ok' => false, 'version' => null, 'error' => 'The relay answered HTTP 502.']],
        'a redirect' => ['302', ['ok' => false, 'version' => null, 'error' => 'The relay answered HTTP 302.']],
        'not ready' => ['starting', ['ok' => false, 'version' => '1.0.3', 'error' => 'The relay answered HTTP 200.']],
        'a contract and features that are none' => ['strange', ['ok' => true, 'version' => '1.0.3', 'contract' => null, 'features' => [], 'error' => null]],
        'the certificate of another host' => ['another', RELAY_SILENT],
        'a connection that ends without a word' => ['hangs-up', RELAY_SILENT],
        'an answer that breaks off' => ['half', RELAY_SILENT],
        'an answer that is no HTTP' => ['words', RELAY_SILENT],
    ]);

    it('is the only one when nobody listens there', function () {
        $this->relay = new PretendRelay('answers');
        Http::globalOptions([...$this->relay->options(), 'curl' => [CURLOPT_CONNECT_TO => ['::127.0.0.1:1']]]);

        expect(RelayHealth::probe(PretendRelay::HOST))->toMatchArray(RELAY_SILENT)
            ->and($this->questions)->toBe(1)->and($this->relay->did())->toBe([]);
    });

    it('still has its 3 seconds: whatever comes of the second one spoils no late answer', function (string $second) {
        $report = checkOfRelayThat("answers@1.8 {$second}");

        expect($report)->toMatchArray([...RELAY_UP, 'second' => false])
            ->and($report['took'])->toBeGreaterThanOrEqual(1.8)
            ->and($this->relay->did())->toBe(['answers@1.8', $second]);
    })->with(['silence' => 'silent', 'an error' => '502', 'not ready' => 'starting', 'the certificate of another host' => 'another']);

    it('has the last word with a late no too, and nothing is waited for after it', function (string $no, array $report) {
        $got = checkOfRelayThat("{$no}@1.5 answers@1.2");

        expect($got)->toMatchArray($report)
            ->and($got['took'])->toBeLessThan(2.4) // when the second one would have been answered
            ->and($this->questions)->toBe(2);
    })->with([
        'an error' => ['502', ['ok' => false, 'error' => 'The relay answered HTTP 502.']],
        'the certificate of another host' => ['another', RELAY_SILENT],
        'an answer that breaks off' => ['half', RELAY_SILENT],
    ]);
});

describe('both questions', function () {
    it('go to the same checked address with the same guards, each over a connection of its own', function () {
        $this->relay = new PretendRelay('silent answers');
        $asked = [];
        Http::globalMiddleware(function (callable $next) use (&$asked) {
            return function (RequestInterface $request, array $options) use ($next, &$asked) {
                $asked[] = ['url' => (string) $request->getUri(), 'accept' => $request->getHeaderLine('Accept'), ...Arr::only($options, ['curl', 'allow_redirects', 'verify'])];

                return $next($request, $options);
            };
        });

        expect(RelayHealth::probe(PretendRelay::HOST))->toMatchArray(['ok' => true, 'second' => true])
            ->and($asked)->toHaveCount(2)->and($asked[1])->toBe($asked[0])
            ->and($asked[0]['url'])->toBe('https://relay.example.com/healthz')
            ->and($asked[0]['allow_redirects'])->toBeFalse()
            ->and($asked[0]['verify'])->toBe($this->relay->options()['verify']) // as this test set it: the check leaves it on
            ->and(Arr::except($asked[0]['curl'], CURLOPT_CONNECT_TO))->toBe([
                CURLOPT_RESOLVE => ['relay.example.com:443:93.184.215.14'], CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true]);
    });

    it('are one, as before, on a host that has the function for two at a time switched off', function (string $does, array $report) {
        $this->relay = new PretendRelay($does);
        $php = new Process([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'disable_functions=curl_multi_exec',
            base_path('tests/Support/PretendRelay/probe.php'), json_encode($this->relay->options(), JSON_THROW_ON_ERROR)]);

        expect(json_decode($php->mustRun()->getOutput(), true))->toMatchArray(['two_at_a_time' => false, ...$report])
            ->and($this->relay->did())->toBe([explode(' ', $does)[0]]);
    })->with(['answered' => ['answers', RELAY_UP], 'lost' => ['silent answers', RELAY_SILENT]]);
});

describe('a check that the second question saved', function () {
    it('is counted once more each time, as `second`, and weighs once in the uptime', function () {
        $this->travelTo(now()->startOfMinute());
        $this->relay = new PretendRelay('silent answers silent answers silent answers');
        $sources = fn (): array => AssistRelayCheck::query()->orderBy('id')->pluck('source')->all();

        $this->artisan('assist:relay-check')->expectsOutputToContain('Relay ok')->assertSuccessful();
        expect($sources())->toBe(['second', 'scheduled']);

        // A minute later the same answer is not kept again (one in 5 minutes is), and still counted.
        $this->travel(1)->minutes();
        $this->artisan('assist:relay-check')->assertSuccessful();
        expect($sources())->toBe(['second', 'scheduled', 'second']);

        $monitor = app(AssistMonitor::class);
        $monitor->checkNow();
        expect($sources())->toBe(['second', 'scheduled', 'second', 'second', 'manual']);

        // Somebody else is asking this moment: the last report again, which is counted already.
        Cache::lock(RelayHealth::lockKey(PretendRelay::HOST), 10)->get();
        $monitor->checkNow();
        expect($sources())->toBe(['second', 'scheduled', 'second', 'second', 'manual', 'manual']);

        $second = AssistRelayCheck::query()->where('source', AssistRelayCheck::SECOND)->first();
        expect($second->only(['host', 'ok', 'version', 'error']))->toBe(['host' => PretendRelay::HOST, 'ok' => true, 'version' => '1.0.3', 'error' => null])
            ->and($second->ms)->toBeGreaterThanOrEqual(1200)
            ->and($monitor->now()['relay'])->toMatchArray(['status' => 'up', 'checks_24h' => 1, 'uptime_24h' => 100.0, 'outages' => []]);
    });

    it('is no miss for the alarm', function () {
        config(['echoledger.alerts.email' => 'owner@example.test']);
        $this->relay = new PretendRelay('silent answers');
        $watch = app(RelayWatch::class);
        $twoMisses = function () use ($watch) {
            $watch->saw(false, 'The relay did not answer.');
            $watch->saw(false, 'The relay did not answer.');
        };

        $twoMisses();
        $this->artisan('assist:relay-check')->assertSuccessful();
        $twoMisses();
        expect(alarmMails())->toBe([]);

        $watch->saw(false, 'The relay did not answer.'); // the third in a row
        expect(alarmMails())->toHaveCount(1);
    });

    it('lets a call start that was refused before', function () {
        $this->relay = new PretendRelay('silent answers');

        $this->api(Fx::token(assistPerson()))->postJson('/api/assist/sessions', ['platform' => 'android', 'mode' => 'balanced', 'transports' => ['relay', 'http']])
            ->assertCreated()->assertJsonPath('transport', 'relay');

        expect($this->relay->did())->toBe(['silent', 'answers']);
    });
});
