<?php

declare(strict_types=1);

use App\Http\Middleware\ToastKeepsNoSession;
use App\Mail\EmailCodeMail;
use App\Models\User;
use App\Services\Accounts\SignUp;
use App\Services\SettingsRepository;
use Filament\Livewire\Notifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\TestCase;

/*
| A small message that closes itself sends a request of its own. When a sign-in's request is on its way beside it, both
| carry the old session cookie, and the closing one's answer may come last: it must not put the old session back
| (ToastKeepsNoSession). Real requests here, with a browser's cookies and sessions in the database, as in production.
*/

uses(AdminTestHelpers::class);

/** A browser: its cookies, the answers taken in the order they arrive, and nothing left over at the server between two requests. */
final class ToastBrowser
{
    /** @var array<string, string> */
    public array $cookies = [];

    /** @var array<string, string> the newest snapshot of each component, by its name */
    public array $snapshots = [];

    public function __construct(private readonly TestCase $test) {}

    /** Sends a request with the cookies of now ([$cookies] for one that left earlier). Its answer is taken with take(). */
    public function send(string $method, string $uri, string $body = '', ?array $cookies = null): TestResponse
    {
        $app = app();
        $app['auth']->forgetGuards();
        $app['session']->forgetDrivers();
        $app['cookie']->flushQueuedCookies();
        $app->forgetInstance('session.store');
        $app->forgetInstance('redirect');
        $app->forgetScopedInstances();
        Livewire::flushState();
        $server = ['HTTP_ACCEPT' => 'text/html', 'HTTP_SEC_FETCH_DEST' => 'document'];
        if ($uri === Livewire::getUpdateUri()) {
            $server = ['HTTP_ACCEPT' => '*/*', 'HTTP_X_LIVEWIRE' => '1', 'CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        }

        return $this->test->call($method, $uri, [], $cookies ?? $this->cookies, [], $server, $body);
    }

    /** The answer arrives: its cookies replace the browser's. */
    public function take(TestResponse $answer): TestResponse
    {
        foreach ($answer->headers->getCookies() as $cookie) {
            if ($cookie->getExpiresTime() !== 0 && $cookie->getExpiresTime() < time()) {
                unset($this->cookies[$cookie->getName()]);
            } else {
                $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
            }
        }

        return $answer;
    }

    public function open(string $uri): TestResponse
    {
        $answer = $this->take($this->send('GET', $uri));
        preg_match_all('/wire:snapshot="([^"]*)"/', (string) $answer->getContent(), $found);
        foreach ($found[1] as $snapshot) {
            $this->keep(html_entity_decode($snapshot, ENT_QUOTES | ENT_HTML5));
        }

        return $answer;
    }

    /** The body Livewire sends for these components: [name, calls, updates] each. */
    public function body(array ...$components): string
    {
        return json_encode(['_token' => 'x', 'components' => array_map(fn (array $one): array => [
            'snapshot' => $this->snapshots[$one[0]], 'updates' => (object) ($one[2] ?? []), 'calls' => $one[1],
        ], $components)], JSON_THROW_ON_ERROR);
    }

    /** Presses the button of a sign-in page's step, without taking the answer yet. */
    public function press(string $page, array $fields): TestResponse
    {
        $data = [];
        foreach ($fields as $name => $value) {
            $data['data.'.$name] = $value;
        }
        $answer = $this->send('POST', Livewire::getUpdateUri(), $this->body([$page, [toastCall('authenticate')], $data]));
        $answer->assertOk();
        foreach ($answer->json('components') as $component) {
            $this->keep($component['snapshot']);
        }

        return $answer;
    }

    /** Fetches the message the last answer announced, as the page does; returns the message's id. */
    public function pullMessage(TestResponse $after): string
    {
        $pulled = $this->take($this->send('POST', Livewire::getUpdateUri(), $this->body([Notifications::class, [toastCall('pullNotifications', [[$after->json('filamentNotificationBatch')]])]])));
        $this->keep($pulled->assertOk()->json('components.0.snapshot'));

        return (string) array_key_first($this->messages());
    }

    /** @return array<string, mixed> the messages on the page */
    public function messages(): array
    {
        return json_decode($this->snapshots[Notifications::class], true)['data']['notifications'][0];
    }

    public function signedInAs(): ?int
    {
        $answer = $this->take($this->send('GET', '/app/get-the-apps'));

        return $answer->getStatusCode() === 200 ? (int) app('auth')->guard('web')->id() : null;
    }

    private function keep(string $snapshot): void
    {
        $this->snapshots[json_decode($snapshot, true)['memo']['name']] = $snapshot;
    }
}

/** One call as Livewire's script sends it. */
function toastCall(string $method, array $params = []): array
{
    return ['method' => $method, 'params' => $params, 'metadata' => (object) []];
}

/** The call of a message that closed. */
function toastClosed(string $id = 'a3931b8d-7e13-4e7d-9396-7f718d6ea9d6'): array
{
    return toastCall('__dispatch', ['notificationsClosed', ['ids' => [$id]]]);
}

/** @return list<string> which of the two cookies that say what session the browser is in an answer sets */
function toastSessionCookies(TestResponse $answer): array
{
    $set = array_map(fn ($cookie): string => $cookie->getName(), $answer->headers->getCookies());

    return array_values(array_intersect(toastBoth(), $set));
}

/** @return list<string> */
function toastBoth(): array
{
    return [(string) config('session.cookie'), 'XSRF-TOKEN'];
}

function toastMailedCode(string $email): string
{
    $code = null;
    Mail::assertQueued(EmailCodeMail::class, function (EmailCodeMail $mail) use ($email, &$code): bool {
        $code = $mail->hasTo($email) ? $mail->code : $code;

        return true;
    });

    return (string) $code;
}

beforeEach(function () {
    // Production's: only there an old session is really gone after a sign-in.
    config(['session.driver' => 'database']);
    Mail::fake();
    $this->browser = new ToastBrowser($this);
});

/** The sign-up as far as its last button, with the message "Code sent" still on the page. Returns the message's id. */
function toastSignUp(ToastBrowser $browser, string $page = 'App\Filament\Auth\Register'): string
{
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    $browser->open('/app/register')->assertOk();
    $sent = $browser->take($browser->press($page, ['email' => 'new.person@example.test']));
    $message = $browser->pullMessage($sent);
    expect($message)->not->toBe('');
    $browser->take($browser->press($page, ['code' => toastMailedCode('new.person@example.test')]));
    $browser->take($browser->press($page, ['name' => 'New Person']));

    return $message;
}

it('keeps a new customer signed in when the answer of a closing message comes after the one of Create my account', function (string $first) {
    $browser = $this->browser;
    $message = toastSignUp($browser);
    $old = $browser->cookies;
    $closing = $browser->body([Notifications::class, [toastClosed($message)]]);

    // Both requests leave with the old cookies. The server works on them in either order, the closing one's answer comes last.
    if ($first === 'the closing message') {
        $late = $browser->send('POST', Livewire::getUpdateUri(), $closing, $old);
        $made = $browser->press('App\Filament\Auth\Register', ['accept_terms' => true, 'adult' => true]);
    } else {
        $made = $browser->press('App\Filament\Auth\Register', ['accept_terms' => true, 'adult' => true]);
        $late = $browser->send('POST', Livewire::getUpdateUri(), $closing, $old);
    }
    expect($made->json('components.0.effects.redirect'))->toEndWith('/app/get-the-apps');
    $browser->take($made);
    $browser->take($late->assertOk());

    $person = User::query()->where('email', 'new.person@example.test')->firstOrFail();
    expect($browser->signedInAs())->toBe($person->id);
})->with(['the closing message', 'Create my account']);

it('keeps a person signed in with a code when the answer of a closing message comes last, also of two', function () {
    $person = Fx::user(['email' => 'farah@example.test']);
    $person->forceFill(['has_password' => false])->save();
    $browser = $this->browser;
    $browser->open('/app/login')->assertOk();
    $message = $browser->pullMessage($browser->take($browser->press('App\Filament\Auth\Login', ['email' => 'farah@example.test'])));
    $old = $browser->cookies;
    $closing = $browser->body([Notifications::class, [toastClosed($message)]]);

    $signedIn = $browser->press('App\Filament\Auth\Login', ['code' => toastMailedCode('farah@example.test')]);
    $late = $browser->send('POST', Livewire::getUpdateUri(), $closing, $old);
    $later = $browser->send('POST', Livewire::getUpdateUri(), $closing, $old);
    $browser->take($signedIn);
    $browser->take($late->assertOk());
    $browser->take($later->assertOk());

    expect($browser->signedInAs())->toBe($person->id);
});

it('keeps a person signed out when a message closes beside the sign-out', function (string $first) {
    $person = Fx::user(['email' => 'farah@example.test', 'password' => 'a-good-password-42']);
    $browser = $this->browser;
    $browser->open('/app/login');
    $browser->take($browser->press('App\Filament\Auth\Login', ['email' => 'farah@example.test']));
    $browser->take($browser->press('App\Filament\Auth\Login', ['password' => 'a-good-password-42']));
    expect($browser->signedInAs())->toBe($person->id);
    $browser->open('/app')->assertOk();
    $old = $browser->cookies;
    $closing = $browser->body([Notifications::class, [toastClosed()]]);

    $late = $first === 'the closing message' ? $browser->send('POST', Livewire::getUpdateUri(), $closing, $old) : null;
    $out = $browser->send('POST', '/app/logout');
    $late ??= $browser->send('POST', Livewire::getUpdateUri(), $closing, $old);
    $browser->take($out->assertRedirect());
    $browser->take($late);

    expect($browser->signedInAs())->toBeNull()
        // Nor does the session of before live on for whoever still has its cookie.
        ->and(DB::table('sessions')->where('user_id', $person->id)->count())->toBe(0);
    $browser->cookies = $old;
    expect($browser->signedInAs())->toBeNull();
})->with(['the closing message', 'the sign-out']);

it('takes the message off the page, and its answer sets neither session cookie', function () {
    $browser = $this->browser;
    $message = toastSignUp($browser);
    $before = $browser->cookies;
    expect($browser->messages())->toHaveKey($message);

    $closed = $browser->send('POST', Livewire::getUpdateUri(), $browser->body([Notifications::class, [toastClosed($message)]]));

    $closed->assertOk();
    expect(json_decode($closed->json('components.0.snapshot'), true)['data']['notifications'][0])->toBe([])
        ->and($closed->json('components.0.effects.html'))->not->toContain('new.person@example.test')
        ->and(toastSessionCookies($closed))->toBe([]);
    // The one-message event of the same component counts too, and the session goes on for the next request.
    $one = $browser->send('POST', Livewire::getUpdateUri(), $browser->body([Notifications::class, [toastCall('__dispatch', ['notificationClosed', ['id' => $message]])]]));
    expect(toastSessionCookies($one->assertOk()))->toBe([])
        ->and($browser->take($closed) && $browser->cookies === $before)->toBeTrue();
});

it('does the same in the admin panel', function () {
    $this->actingAs($this->makeAdmin(), 'web');
    preg_match_all('/wire:snapshot="([^"]*)"/', (string) $this->get('/admin/settings')->assertOk()->getContent(), $found);
    $snapshots = array_map(fn (string $one): string => html_entity_decode($one, ENT_QUOTES | ENT_HTML5), $found[1]);
    $admin = collect($snapshots)->first(fn (string $one): bool => json_decode($one, true)['memo']['name'] === Notifications::class);
    $answer = $this->postJson(Livewire::getUpdateUri(), ['components' => [['snapshot' => $admin, 'updates' => [], 'calls' => [toastClosed()]]]], ['X-Livewire' => '1']);
    expect(toastSessionCookies($answer->assertOk()))->toBe([]);
});

it('leaves the cookies of every other request as they are', function () {
    $browser = $this->browser;
    toastSignUp($browser);
    $page = 'App\Filament\Auth\Register';
    $bodies = [
        'the message and another component' => $browser->body([Notifications::class, [toastClosed()]], [$page, [toastCall('$refresh')]]),
        'the other one first' => $browser->body([$page, [toastCall('$refresh')]], [Notifications::class, [toastClosed()]]),
        'a page alone' => $browser->body([$page, [toastCall('$refresh')]]),
        'a page that is told of a closing message' => $browser->body([$page, [toastClosed()]]),
        'the messages being fetched' => $browser->body([Notifications::class, [toastCall('pullNotifications', [[]])]]),
        'a closing message and a fetch in one' => $browser->body([Notifications::class, [toastClosed(), toastCall('pullNotifications', [[]])]]),
        'no call at all' => $browser->body([Notifications::class, []]),
        'another event' => $browser->body([Notifications::class, [toastCall('__dispatch', ['notificationsSent', []])]]),
    ];
    foreach ($bodies as $what => $body) {
        expect([$what, toastSessionCookies($browser->send('POST', Livewire::getUpdateUri(), $body))])->toBe([$what, toastBoth()]);
    }
    // The same body at another address is nothing to it.
    expect(toastSessionCookies($browser->send('GET', '/app/login', $browser->body([Notifications::class, [toastClosed()]]))))->toBe(toastBoth());
});

it('answers a broken body exactly as without it', function () {
    $browser = $this->browser;
    toastSignUp($browser);
    $good = $browser->body([Notifications::class, [toastClosed()]]);
    $edit = function (callable $change) use ($good): string {
        $body = json_decode($good, true);
        $change($body);

        return (string) json_encode($body);
    };
    $bodies = [
        'empty' => '',
        'not JSON' => '{"components":[',
        'a word' => '"components"',
        'null' => 'null',
        'a number' => '7',
        'a list' => '[1,2]',
        'too deep' => str_repeat('[', 600).str_repeat(']', 600),
        'not UTF-8' => "{\"components\":\"\xB1\x31\"}",
        'no components' => $edit(function (array &$b) {
            unset($b['components']);
        }),
        'components a word' => $edit(function (array &$b) {
            $b['components'] = 'x';
        }),
        'components empty' => $edit(function (array &$b) {
            $b['components'] = [];
        }),
        'a component a word' => $edit(function (array &$b) {
            $b['components'] = ['x'];
        }),
        'no snapshot' => $edit(function (array &$b) {
            unset($b['components'][0]['snapshot']);
        }),
        'a snapshot as a list' => $edit(function (array &$b) {
            $b['components'][0]['snapshot'] = ['memo' => ['name' => Notifications::class]];
        }),
        'a snapshot that is not JSON' => $edit(function (array &$b) {
            $b['components'][0]['snapshot'] = '{"memo":';
        }),
        'a snapshot of a word' => $edit(function (array &$b) {
            $b['components'][0]['snapshot'] = '"memo"';
        }),
        'a memo of a word' => $edit(function (array &$b) {
            $b['components'][0]['snapshot'] = '{"memo":"name"}';
        }),
        'a name as a list' => $edit(function (array &$b) {
            $b['components'][0]['snapshot'] = '{"memo":{"name":["x"]}}';
        }),
        'no calls' => $edit(function (array &$b) {
            unset($b['components'][0]['calls']);
        }),
        'calls a word' => $edit(function (array &$b) {
            $b['components'][0]['calls'] = 'x';
        }),
        'a call a word' => $edit(function (array &$b) {
            $b['components'][0]['calls'] = ['x'];
        }),
        'a call without a method' => $edit(function (array &$b) {
            unset($b['components'][0]['calls'][0]['method']);
        }),
        'a method as a list' => $edit(function (array &$b) {
            $b['components'][0]['calls'][0]['method'] = ['__dispatch'];
        }),
        'params a word' => $edit(function (array &$b) {
            $b['components'][0]['calls'][0]['params'] = 'notificationsClosed';
        }),
        'no params' => $edit(function (array &$b) {
            $b['components'][0]['calls'][0]['params'] = [];
        }),
        'an event as a list' => $edit(function (array &$b) {
            $b['components'][0]['calls'][0]['params'][0] = ['notificationsClosed'];
        }),
        'updates a word' => $edit(function (array &$b) {
            $b['components'][0]['updates'] = 'x';
        }),
        'no updates' => $edit(function (array &$b) {
            unset($b['components'][0]['updates']);
        }),
    ];
    foreach ($bodies as $what => $body) {
        $with = $browser->send('POST', Livewire::getUpdateUri(), $body);
        $this->withoutMiddleware(ToastKeepsNoSession::class);
        $without = $browser->send('POST', Livewire::getUpdateUri(), $body);
        app()->offsetUnset(ToastKeepsNoSession::class);

        // An error page carries a new nonce each time, of one length: the size stands for its words.
        expect([$what, $with->getStatusCode(), toastSessionCookies($with), strlen((string) $with->getContent())])
            ->toBe([$what, $without->getStatusCode(), toastSessionCookies($without), strlen((string) $without->getContent())]);
    }
});

it('puts no old session back either when the closing message is refused', function () {
    $browser = $this->browser;
    $message = toastSignUp($browser);
    $body = json_decode($browser->body([Notifications::class, [toastClosed($message)]]), true);
    // A server that was updated meanwhile, or a snapshot changed on the way: the checksum no longer fits.
    $snapshot = json_decode($body['components'][0]['snapshot'], true);
    $snapshot['memo']['path'] = 'elsewhere';
    $body['components'][0]['snapshot'] = json_encode($snapshot);

    $answer = $browser->send('POST', Livewire::getUpdateUri(), (string) json_encode($body));

    expect($answer->getStatusCode())->toBeGreaterThanOrEqual(400)
        ->and(toastSessionCookies($answer))->toBe([]);
});
