<?php

declare(strict_types=1);

use App\Http\Middleware\OwnWindow;
use App\Models\CaptureSession;
use App\Models\Device;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/check_world.php';

/*
| For the tests of Check and Send in a window of the app (AG-17). One window is one jar of cookies: nothing of a request stays for the
| next one but what is in it, so what these tests open is opened by its cookie, as in the app.
*/

/** The app of [$user] in the workspace of the call. */
function windowApp(array $w, array $with = []): Device
{
    return Fx::device($w['user'], ['workspace_id' => $w['client']->workspace_id, ...$with]);
}

/** Another call of the same person, with the same page prepared. */
function windowOther(array $w): array
{
    $other = readJobCall($w, DRAFT_CALL, ['caller_name' => 'Anna Berg', 'caller_source' => 'phone']);
    $other['draft'] = $w['draft']->replicate()->forceFill(['capture_session_id' => $other['session']->id]);
    $other['draft']->save();
    $other['at'] = '/madad/calls/'.$other['session']->id.'/page';

    return $other;
}

/** The app asks for an address. @return array{answer: TestResponse, secret: string, proof: string} */
function windowAsks(array $w, ?Device $device = null, array $with = []): array
{
    $proof = Str::random(43);
    windowNobody();
    $answer = test()->withToken(Fx::token($device ?? windowApp($w)))->postJson('/api/madad/calls/'.$w['session']->id.'/page-address', ['proof' => hash('sha256', $proof), 'lang' => 'en', ...$with]);

    return ['answer' => $answer, 'secret' => Str::after((string) $answer->json('page'), '#'), 'proof' => $proof];
}

/** Whoever was there for the request before is not here for this one. */
function windowNobody(): void
{
    test()->flushHeaders();
    Auth::forgetGuards();
    foreach (['session', 'session.store', StartSession::class] as $one) {
        app()->forgetInstance($one);
    }
}

/**
 * One request of a window.
 *
 * @param  array<string, string>  $jar  its cookies; what the answer sets or takes is in it afterwards
 */
function windowSends(array &$jar, string $method, string $uri, array $body = [], string $accept = 'text/html'): TestResponse
{
    windowNobody();
    config(['session.driver' => 'database']);
    $window = test()->withCookies($jar);
    $answer = $method === 'GET' ? $window->get($uri, ['Accept' => $accept]) : $window->post($uri, $body, ['Accept' => $accept]);
    foreach ($answer->headers->getCookies() as $cookie) {
        $jar[$cookie->getName()] = (string) $answer->getCookie($cookie->getName())?->getValue();
    }
    // Only what this window has goes along with its next request.
    (fn () => $this->defaultCookies = [])->call(test()->target ?? test());

    return $answer;
}

/** Opens Check of the call in a new window. @return array<string, string> its jar */
function windowOpens(array $w, ?Device $device = null, array $with = []): array
{
    $jar = [];
    $asked = windowAsks($w, $device, $with);
    $asked['answer']->assertOk();
    windowSends($jar, 'POST', '/madad/window', ['secret' => $asked['secret'], 'proof' => $asked['proof']])
        ->assertRedirectContains('/madad/window/calls/'.$w['session']->id.'/page/check');

    return $jar;
}

/** The window is told to go: the app closes it, and the browser opens as before. */
function windowIsOver(TestResponse $answer): void
{
    $answer->assertStatus(303)->assertRedirect(OwnWindow::OVER);
}

function windowAt(CaptureSession $call, string $rest = ''): string
{
    return '/madad/window/calls/'.$call->id.'/page'.$rest;
}
