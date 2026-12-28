<?php

declare(strict_types=1);

use App\Http\Middleware\OwnWindow;
use App\Models\CaptureSession;
use App\Models\ClientPageDraft;
use App\Services\InterfaceFlags;
use App\Services\Madad\Checking\CheckWords;
use App\Services\Madad\PageSwitch;
use App\Services\Madad\Window\PagePass;
use App\Services\WebSessions;
use App\Services\Workspaces\Workspaces;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| Check and Send in a window of the app (AG-17): a one-time address opens exactly one page of exactly one call, for the person whose app
| asked for it. Each test is one thing that can go wrong on the way.
*/

require_once __DIR__.'/Support/window_world.php';

beforeEach(function (): void {
    madadOpen(base_path('routes/madad'));
    madadFlag([PageSwitch::FLAG, InterfaceFlags::MD_PEOPLE], true);
    Queue::fake();
});

it('opens Check of the call, and Send behind it, without a sign-in on the web', function () {
    $w = checkWorld([checkLine('l1')]);
    $jar = windowOpens($w);
    $check = windowSends($jar, 'GET', windowAt($w['session'], '/check?lang=en'))->assertOk()->assertHeader('X-Frame-Options', 'DENY');
    $seen = Str::match('/name="seen" value="([0-9a-f]{64})"/', (string) $check->getContent());
    $send = windowSends($jar, 'POST', windowAt($w['session'], '/next'), ['seen' => $seen])->assertStatus(303)->headers->get('Location');
    expect(parse_url((string) $send, PHP_URL_PATH))->toStartWith('/madad/window/pages/');
    windowSends($jar, 'GET', (string) $send)->assertOk()->assertHeader('X-Frame-Options', 'DENY');

    // It is no sign-in: nothing else of the site knows this person, and today's page of the same call asks for one.
    foreach (['/app', '/madad/calls/'.$w['session']->id.'/page/check'] as $elsewhere) {
        expect(windowSends($jar, 'GET', $elsewhere)->headers->get('Location'))->toContain('/app/login');
    }
});

it('takes an address once, also when two press in the same second', function () {
    $w = checkWorld([checkLine('l1')]);
    $asked = windowAsks($w);
    $body = ['secret' => $asked['secret'], 'proof' => $asked['proof']];
    [$first, $second] = [[], []];
    windowSends($first, 'POST', '/madad/window', $body)->assertRedirectContains('/page/check');
    windowIsOver(windowSends($second, 'POST', '/madad/window', $body));
    windowIsOver(windowSends($second, 'GET', windowAt($w['session'], '/check')));
    windowSends($first, 'GET', windowAt($w['session'], '/check'))->assertOk();

    // The other one has read it already, and is a moment earlier with the mark that it is used.
    $asked = windowAsks($w);
    Cache::add('madad-window:'.hash('sha256', $asked['secret']).':used', true, 60);
    windowIsOver(windowSends($second, 'POST', '/madad/window', ['secret' => $asked['secret'], 'proof' => $asked['proof']]));
});

it('is gone after 60 seconds', function () {
    $w = checkWorld([checkLine('l1')]);
    foreach ([59 => true, 61 => false] as $seconds => $opens) {
        $asked = windowAsks($w);
        expect($asked['answer']->json('seconds'))->toBe(60);
        $this->travel($seconds)->seconds();
        $jar = [];
        $answer = windowSends($jar, 'POST', '/madad/window', ['secret' => $asked['secret'], 'proof' => $asked['proof']]);
        $opens ? $answer->assertRedirectContains('/page/check') : windowIsOver($answer);
        $this->travelBack();
    }
});

it('is worth nothing to whoever has only the address, and is used up by the try', function () {
    $w = checkWorld([checkLine('l1')]);
    $asked = windowAsks($w);
    $jar = [];
    foreach (['', Str::random(43), hash('sha256', $asked['proof']), $asked['proof']] as $proof) {
        windowIsOver(windowSends($jar, 'POST', '/madad/window', ['secret' => $asked['secret'], 'proof' => $proof]));
    }
    windowIsOver(windowSends($jar, 'POST', '/madad/window', ['secret' => ['a'], 'proof' => ['b']]));
    windowIsOver(windowSends($jar, 'GET', windowAt($w['session'], '/check')));
});

it('gives an address only to the person of the call, in its workspace', function () {
    $w = checkWorld([checkLine('l1')]);
    $workspaces = app(Workspaces::class);
    $mate = Fx::user();
    $workspaces->addMember($w['client']->workspace, $mate);
    windowAsks($w, Fx::device($mate, ['workspace_id' => $w['client']->workspace_id]))['answer']->assertNotFound();
    windowAsks($w, Fx::device())['answer']->assertNotFound();
    windowAsks($w, windowApp($w, ['workspace_id' => $workspaces->createFor($w['user'], 'Second')->id]))['answer']->assertNotFound();
    windowAsks($w, with: ['proof' => 'short'])['answer']->assertUnprocessable();
});

it('gives no address to somebody who has something to read on the web first', function () {
    $w = checkWorld([checkLine('l1')]);
    $w['user']->forceFill(['consent_seen_at' => null])->save();
    windowAsks($w)['answer']->assertNotFound();
});

it('counts its limit by person: a busy window closes no other one in the same office', function () {
    [$one, $two] = [checkWorld([checkLine('l1')]), checkWorld([checkLine('l1')])];
    [$jar, $other] = [windowOpens($one), windowOpens($two)];
    for ($n = 0; $n < 600; $n++) {
        RateLimiter::hit(md5('madad-window'.'madad-window:'.$one['user']->id));
    }
    windowIsOver(windowSends($jar, 'GET', windowAt($one['session'], '/check')));
    windowSends($other, 'GET', windowAt($two['session'], '/check'))->assertOk();
});

it('is over when the token of the app is past its end', function () {
    $w = checkWorld([checkLine('l1')]);
    $jar = windowOpens($w);
    DB::table('personal_access_tokens')->update(['expires_at' => now()->subMinute()]);
    windowIsOver(windowSends($jar, 'GET', windowAt($w['session'], '/check')));
});

it('is no browser in the list of those that are signed in, and ends when the others are signed out', function () {
    $w = checkWorld([checkLine('l1')]);
    $jar = windowOpens($w);
    windowSends($jar, 'GET', windowAt($w['session'], '/check'))->assertOk();
    $typed = ['_old_input' => ['madad_window' => 'typed into a form']];
    DB::table('sessions')->insert(['id' => str_repeat('w', 40), 'user_id' => $w['user']->id, 'payload' => base64_encode((string) json_encode($typed)), 'last_activity' => now()->getTimestamp()]);
    expect(array_column(app(WebSessions::class)->list($w['user']->id, null), 'id'))->toBe([str_repeat('w', 40)]);

    app(WebSessions::class)->revokeOthers($w['user']->id, null);
    windowIsOver(windowSends($jar, 'GET', windowAt($w['session'], '/check')));
});

it('never cleans up the sign-ins of the web, which may live longer than a window', function () {
    $w = checkWorld([checkLine('l1')]);
    $jar = windowOpens($w);
    config(['session.lifetime' => 1440, 'session.lottery' => [1, 1]]);
    DB::table('sessions')->insert(['id' => str_repeat('w', 40), 'user_id' => $w['user']->id, 'payload' => base64_encode('{}'), 'last_activity' => now()->subHours(5)->getTimestamp()]);
    windowSends($jar, 'GET', windowAt($w['session'], '/check'))->assertOk();
    expect(DB::table('sessions')->where('id', str_repeat('w', 40))->exists())->toBeTrue();
});

it('shows only this one call: another one of the same person, in the same window, is not there', function () {
    $w = checkWorld([checkLine('l1')]);
    $other = windowOther($w);
    $jar = windowOpens($w);
    foreach (['', '/check', '/sound'] as $rest) {
        windowIsOver(windowSends($jar, 'GET', windowAt($other['session'], $rest)));
    }
    windowIsOver(windowSends($jar, 'POST', windowAt($other['session'], '/change'), ['do' => 'out', 'id' => 'l1']));
    // The page of that other call neither, by its own number.
    $id = checkNext($other)->headers->get('Location');
    windowIsOver(windowSends($jar, 'GET', '/madad/window/pages/'.Str::between((string) $id, '/pages/', '/send').'/send'));
    windowSends($jar, 'GET', windowAt($w['session'], '/check'))->assertOk();
});

it('is over as soon as the app is signed out, removed, moved to another workspace or its person is out', function (string $what) {
    $w = checkWorld([checkLine('l1')]);
    $device = windowApp($w);
    $jar = windowOpens($w, $device);
    $asked = windowAsks($w, $device);
    windowSends($jar, 'GET', windowAt($w['session'], '/check'))->assertOk();
    match ($what) {
        'signed out' => $device->signOut('self'),
        'removed' => $device->delete(),
        'moved' => $device->forceFill(['workspace_id' => app(Workspaces::class)->createFor($w['user'], 'Second')->id])->save(),
        'no member' => DB::table('workspace_user')->where(['workspace_id' => $w['client']->workspace_id, 'user_id' => $w['user']->id])->delete(),
        'suspended' => $w['user']->forceFill(['suspended_at' => now()])->save(),
    };
    windowIsOver(windowSends($jar, 'GET', windowAt($w['session'], '/check')));
    windowIsOver(windowSends($jar, 'POST', windowAt($w['session'], '/change'), ['do' => 'out', 'id' => 'l1']));
    // An address from before is worth nothing any more.
    $new = [];
    windowIsOver(windowSends($new, 'POST', '/madad/window', ['secret' => $asked['secret'], 'proof' => $asked['proof']]));
    expect(checkDid($w)['out'] ?? [])->toBe([]);
})->with(['signed out', 'removed', 'moved', 'no member', 'suspended']);

it('leaves the person in the workspace they chose on the web', function () {
    $w = checkWorld([checkLine('l1')]);
    $second = app(Workspaces::class)->createFor($w['user'], 'Second');
    app(Workspaces::class)->switchTo($w['user'], $second);
    $jar = windowOpens($w);
    windowSends($jar, 'GET', windowAt($w['session'], '/check'))->assertOk();
    windowSends($jar, 'POST', windowAt($w['session'], '/change'), ['do' => 'out', 'id' => 'l1'])->assertStatus(303);
    expect($w['user']->refresh()->current_workspace_id)->toBe($second->id);

    // Whatever else saves the person during a request, it does not save that one with it.
    $device = windowApp($w);
    Fx::token($device);
    $person = PagePass::read(['user' => $w['user']->id, 'workspace' => $w['client']->workspace_id, 'call' => $w['session']->id, 'token' => $device->tokens()->max('id'), 'until' => now()->addHour()->getTimestamp()])->person();
    expect($person->current_workspace_id)->toBe((int) $w['client']->workspace_id);
    $person->touch();
    expect($w['user']->refresh()->current_workspace_id)->toBe($second->id);
});

it('has no link that leads anywhere else', function (string $lang) {
    $w = checkWorld([checkLine('l1', ['asks' => ['look']]), checkTask('l2')]);
    $jar = windowOpens($w, with: ['lang' => $lang]);
    $pages = [];
    foreach (['?lang='.$lang, '/check?lang='.$lang, '/check?lang='.$lang.'&edit=l1', '/check?lang='.$lang.'&add=new'] as $rest) {
        $pages[$rest] = (string) windowSends($jar, 'GET', windowAt($w['session'], $rest))->assertOk()->getContent();
    }
    windowSends($jar, 'POST', windowAt($w['session'], '/change'), ['do' => 'right', 'id' => 'l1']);
    $seen = Str::match('/name="seen" value="([0-9a-f]{64})"/', (string) windowSends($jar, 'GET', windowAt($w['session'], '/check'))->getContent());
    $send = (string) windowSends($jar, 'POST', windowAt($w['session'], '/next?lang='.$lang), ['seen' => $seen])->headers->get('Location');
    $pages['send'] = (string) windowSends($jar, 'GET', $send)->assertOk()->getContent();

    foreach ($pages as $which => $html) {
        preg_match_all('/<(?:a|form|audio|iframe|button)\b[^>]*?\b(?:href|action|src|formaction)="([^"]*)"/', $html, $links);
        $out = array_filter(array_map(html_entity_decode(...), $links[1]), static fn (string $to): bool => ! str_starts_with((string) parse_url($to, PHP_URL_PATH), '/madad/window/') && $to !== '' && ! str_starts_with($to, '#'));
        expect(array_values($out))->toBe([], $which);
        expect($html)->toContain('href="'.OwnWindow::CLOSED.'"');
    }
})->with(['en', 'ar', 'ur']);

it('never shows the page of another window when two are open', function () {
    $w = checkWorld([checkLine('l1')]);
    $other = windowOther($w);
    [$one, $two] = [windowOpens($w), windowOpens($other)];
    windowSends($one, 'GET', windowAt($w['session'], '/check'))->assertOk();
    windowSends($two, 'GET', windowAt($other['session'], '/check'))->assertOk();
    // With one jar for both, the later one stays, and the first is over: it never turns into the other call.
    $asked = windowAsks($other);
    windowSends($one, 'POST', '/madad/window', ['secret' => $asked['secret'], 'proof' => $asked['proof']]);
    windowIsOver(windowSends($one, 'GET', windowAt($w['session'], '/check')));
    windowSends($one, 'GET', windowAt($other['session'], '/check'))->assertOk();
});

it('plays the sound of this call, and only of this one', function () {
    Fx::fakeRecordingsDisk();
    $w = checkWorld([checkLine('l1')]);
    Fx::readyRecording($w['session'], 'the sound of the call');
    $jar = windowOpens($w);
    expect((string) windowSends($jar, 'GET', windowAt($w['session'], '/check'))->getContent())->toContain('src="'.windowAt($w['session'], '/sound').'"');
    $sound = windowSends($jar, 'GET', windowAt($w['session'], '/sound'))->assertOk();
    expect(file_get_contents($sound->baseResponse->getFile()->getPathname()))->toBe('the sound of the call');
    $w['session']->forceFill(['audio_deleted_at' => now()])->save();
    windowIsOver(windowSends($jar, 'GET', windowAt($w['session'], '/sound')));
    Fx::cleanupDisks();
});

it('is over when the call is deleted meanwhile', function () {
    $w = checkWorld([checkLine('l1')]);
    $jar = windowOpens($w);
    $asked = windowAsks($w);
    CaptureSession::query()->withoutGlobalScopes()->findOrFail($w['session']->id)->delete();
    windowIsOver(windowSends($jar, 'GET', windowAt($w['session'], '/check')));
    $new = [];
    windowIsOver(windowSends($new, 'POST', '/madad/window', ['secret' => $asked['secret'], 'proof' => $asked['proof']]));
    windowAsks($w)['answer']->assertNotFound();
});

it('is not there while the switch is off, and an open page is over then', function () {
    $w = checkWorld([checkLine('l1')]);
    $jar = windowOpens($w);
    $asked = windowAsks($w);
    madadFlag(PageSwitch::FLAG, false);
    windowAsks($w)['answer']->assertNotFound();
    windowIsOver(windowSends($jar, 'GET', windowAt($w['session'], '/check')));
    windowSends($jar, 'GET', windowAt($w['session'], '/check'), accept: 'application/json')->assertNotFound();
    $new = [];
    windowIsOver(windowSends($new, 'POST', '/madad/window', ['secret' => $asked['secret'], 'proof' => $asked['proof']]));
});

it('is over when the page breaks, so the browser can take it over', function () {
    $w = checkWorld([checkLine('l1')]);
    $jar = windowOpens($w);
    ClientPageDraft::query()->withoutGlobalScopes()->update(['body' => json_encode(['lines' => 'broken'])]);
    windowIsOver(windowSends($jar, 'GET', windowAt($w['session'], '/check')));
});

it('has one cookie, only for its own addresses, that is gone with the window', function () {
    $w = checkWorld([checkLine('l1')]);
    $asked = windowAsks($w);
    $jar = [];
    $before = windowSends($jar, 'GET', '/madad/window')->assertOk();
    $enter = windowSends($jar, 'POST', '/madad/window', ['secret' => $asked['secret'], 'proof' => $asked['proof']]);
    $check = windowSends($jar, 'GET', windowAt($w['session'], '/check'));
    foreach ([$before, $enter, $check] as $answer) {
        expect($answer->headers->getCookies())->toHaveCount(1);
        $cookie = $answer->headers->getCookies()[0];
        expect([$cookie->getName(), $cookie->getPath(), $cookie->getExpiresTime(), $cookie->isHttpOnly(), $cookie->getSameSite()])->toBe([OwnWindow::COOKIE, '/madad/window', 0, true, 'strict']);
    }
    // Whoever knew the cookie from before the door knows nothing after it.
    expect($before->getCookie(OwnWindow::COOKIE)->getValue())->not->toBe($enter->getCookie(OwnWindow::COOKIE)->getValue());
    // A page that nobody closes ends by itself.
    foreach (range(1, 5) as $_) {
        $this->travel(59)->minutes();
        $last = windowSends($jar, 'GET', windowAt($w['session'], '/check'));
    }
    windowIsOver($last);
});

it('writes the address nowhere: not into a log, the database, a page or an address that a server sees', function () {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $one) use (&$logged): void {
        $logged[] = $one->message.json_encode($one->context);
    });
    config(['cache.default' => 'database']);
    $w = checkWorld([checkLine('l1')]);
    $asked = windowAsks($w);
    expect($asked['secret'])->toMatch('/^[\w-]{43}$/')->and($asked['answer']->json('page'))->toBe('/madad/window#'.$asked['secret'])
        ->and($asked['answer']->headers->get('Cache-Control'))->toContain('no-store');
    $rows = json_encode(DB::table('cache')->get());
    foreach ([$asked['secret'], $asked['proof'], 'James', 'SECRETQUOTE'] as $secret) {
        expect($rows)->not->toContain($secret);
    }
    $jar = [];
    $answer = windowSends($jar, 'POST', '/madad/window', ['secret' => $asked['secret'], 'proof' => $asked['proof']])->assertRedirectContains('/page/check');
    $all = json_encode([$logged, DB::table('cache')->get(), DB::table('sessions')->get(), $answer->headers->get('Location'), $answer->getContent()]);
    expect($all)->not->toContain($asked['secret'])->not->toContain($asked['proof']);
    windowSends($jar, 'GET', '/madad/window')->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Frame-Options', 'DENY');
});

it('sends nothing without a press on Send', function () {
    Mail::fake();
    $w = checkWorld([checkLine('l1')]);
    $jar = windowOpens($w);
    $seen = Str::match('/name="seen" value="([0-9a-f]{64})"/', (string) windowSends($jar, 'GET', windowAt($w['session'], '/check'))->getContent());
    $send = (string) windowSends($jar, 'POST', windowAt($w['session'], '/next'), ['seen' => $seen])->headers->get('Location');
    windowSends($jar, 'GET', $send)->assertOk();
    Mail::assertNothingOutgoing();
    expect(DB::table('client_agreement_links')->whereNotNull('last_sent_at')->count())->toBe(0);
});

it('leaves today\'s page in the browser as it was', function () {
    $w = checkWorld([checkLine('l1')]);
    $html = (string) checkOpen($w)->assertOk()->getContent();
    expect($html)->not->toContain('/madad/window')->toContain('/app/')->toContain(CheckWords::say('en', 'close'));
});
