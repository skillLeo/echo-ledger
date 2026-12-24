<?php

declare(strict_types=1);

use App\Services\Health\ErrorAlerts;
use App\Support\SentryScrubber;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Sentry\Event;
use Sentry\Laravel\Http\SetRequestIpMiddleware;
use Sentry\Laravel\Http\SetRequestMiddleware;
use Sentry\SentrySdk;
use Sentry\Serializer\PayloadSerializer;
use Sentry\State\HubInterface;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Sentry\UserDataBag;

/*
| Error reports to Sentry (docs/runbooks/MONITORING.md): off until a DSN is set, and when one is, an error report carries
| the kind of error and where it happened, never what anyone typed, uploaded or said, nor who they are beyond an id.
*/

/** A transport that keeps the events instead of sending them, with a made-up DSN. */
function sentryCapture(): object
{
    $transport = new class implements TransportInterface
    {
        /** @var list<Event> */
        public array $events = [];

        public function send(Event $event): Result
        {
            $this->events[] = $event;

            return new Result(ResultStatus::success(), $event);
        }

        public function close(?int $timeout = null): Result
        {
            return new Result(ResultStatus::success());
        }
    };
    // The client is built again from config/sentry.php, as on a server with a DSN, sending through this transport.
    config(['sentry.dsn' => 'https://public@o0.ingest.sentry.invalid/1', 'sentry.transport' => $transport]);
    app()->forgetInstance(HubInterface::class);
    app(HubInterface::class);
    // What the package adds at boot when a DSN is set: the request and the visitor's address for the report.
    app(Kernel::class)->pushMiddleware(SetRequestMiddleware::class)->pushMiddleware(SetRequestIpMiddleware::class);

    return $transport;
}

/**
 * What a person sent with the request that fails. Kept here, away from the code on the error's stack, because Sentry
 * sends a few lines of source around each frame (the code, never its values).
 *
 * @return array{cookie: string, header: string, referer: string, token: string, query: string, body: array<string, string>}
 */
function sentrySecrets(): array
{
    return [
        'cookie' => 'cookie-secret-value',
        'header' => 'header-secret-value',
        'referer' => 'RefToken0123456789',
        'token' => 'AbCdEf0123456789xyz',
        'query' => 'query.secret@example.com',
        'body' => ['name' => 'Ali Khan', 'email' => 'ali.khan@example.com', 'link' => 'https://example.com/x', 'phone' => '4155550123', 'transcript' => 'body secret words'],
    ];
}

it('is off until a DSN is set, and its settings send no personal data', function () {
    $options = SentrySdk::getCurrentHub()->getClient()->getOptions();

    expect(config('sentry.dsn'))->toBeNull()
        ->and($options->getDsn())->toBeNull()
        ->and($options->shouldSendDefaultPii())->toBeFalse()
        ->and($options->getMaxRequestBodySize())->toBe('never')
        ->and($options->getTracesSampleRate())->toBeNull()
        ->and($options->getEnableLogs())->toBeFalse()
        ->and(config('sentry.before_send'))->toBe([SentryScrubber::class, 'beforeSend'])
        ->and(config('sentry.breadcrumbs.logs'))->toBeFalse()
        ->and(config('sentry.breadcrumbs.sql_bindings'))->toBeFalse();
});

it('sends an error without the person, the secret link, the query, headers, cookies, body or arguments', function () {
    $transport = sentryCapture();
    $secret = sentrySecrets();
    Route::post('/sentry-probe/{token}', function (Request $request) {
        (function (string $words) use ($request) {
            throw new RuntimeException("Could not save '{$request->input('name')}' for {$request->input('email')} at {$request->input('link')} {$request->input('phone')}");
        })((string) $request->input('transcript'));
    });

    $this->withCookie('el_session', $secret['cookie'])
        ->withHeaders(['Authorization' => 'Bearer '.$secret['header'], 'Referer' => 'https://example.com/s/'.$secret['referer']])
        ->post('/sentry-probe/'.$secret['token'].'?email='.$secret['query'], $secret['body'])
        ->assertStatus(500);

    expect($transport->events)->toHaveCount(1);
    $event = $transport->events[0];
    $payload = (new PayloadSerializer(SentrySdk::getCurrentHub()->getClient()->getOptions()))->serialize($event);
    foreach ([...array_values(array_diff_key($secret, ['body' => 1])), ...array_values($secret['body']), gethostname(), '127.0.0.1'] as $value) {
        expect($payload)->not->toContain($value);
    }
    expect($event->getExceptions()[0]->getType())->toBe(RuntimeException::class)
        ->and($event->getExceptions()[0]->getValue())->toStartWith('Could not save')
        ->and($event->getRequest())->toBe(['method' => 'POST', 'url' => rtrim((string) config('app.url'), '/').'/sentry-probe/{token}']);
});

it('keeps only the account id of the person', function () {
    $event = Event::createEvent();
    $event->setUser(new UserDataBag(42, 'ali.khan@example.com', '203.0.113.7', 'alikhan'));
    $event->setExtra(['note' => 'private']);

    $out = SentryScrubber::beforeSend($event);

    expect($out->getUser()?->getId())->toBe(42)
        ->and($out->getUser()?->getEmail())->toBeNull()
        ->and($out->getUser()?->getIpAddress())->toBeNull()
        ->and($out->getUser()?->getUsername())->toBeNull()
        ->and($out->getExtra())->toBe([]);
});

it('sends only the command tag and the trace context, so a name in another tag or context never goes out', function () {
    $event = Event::createEvent();
    $event->setTags(['command' => 'stt:reconcile', 'customer' => 'ali.khan@example.com']);
    $event->setContext('laravel', ['name' => 'Ali Khan']);
    $event->setContext('violation', ['model' => 'App\\Models\\User', 'relation' => 'devices']);
    $event->setContext('trace', ['trace_id' => str_repeat('a', 32), 'span_id' => str_repeat('b', 16)]);

    $out = SentryScrubber::beforeSend($event);

    expect($out->getTags())->toBe(['command' => 'stt:reconcile'])
        ->and(array_keys($out->getContexts()))->toBe(['trace']);
});

it('takes IP addresses out of the message, and keeps times and Class::method', function () {
    expect(ErrorAlerts::clean('Refused 203.0.113.7:443, 2001:db8::1, fe80::a1b2:3c4d and ::1 at 10:15:30 in Cache::add for 2001:0db8:85a3:0000:0000:8a2e:0370:7334'))
        ->toBe('Refused [ip]:443, [ip], [ip] and [ip] at 10:15:30 in Cache::add for [ip]');

    $event = Event::createEvent();
    $event->setMessage('Too many tries from 198.51.100.23');
    expect(SentryScrubber::beforeSend($event)->getMessage())->toBe('Too many tries from [ip]');
});

it('names the route by its pattern, so a name or an email in the address never goes out', function () {
    $transport = sentryCapture();
    Route::get('/sentry-lists/{key}', fn () => throw new RuntimeException('List failed'))->where('key', '.*');

    ['name' => $name, 'email' => $email] = sentrySecrets()['body'];
    $this->get('/sentry-lists/'.rawurlencode($name).'/'.rawurlencode($email))->assertStatus(500);

    $payload = (new PayloadSerializer(SentrySdk::getCurrentHub()->getClient()->getOptions()))->serialize($transport->events[0]);
    expect($payload)->not->toContain($name)->not->toContain(rawurlencode($name))
        ->not->toContain($email)->not->toContain(rawurlencode($email))
        ->and($transport->events[0]->getRequest()['url'])->toEndWith('/sentry-lists/{key}')
        ->and($transport->events[0]->getTransaction())->toBe('/sentry-lists/{key}');
});
