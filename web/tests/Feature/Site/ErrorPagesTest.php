<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The error pages (resources/views/errors): instead of the framework's plain pages, each one says what happened in
 * one sentence, what to do next and has one main button (Try again where trying again can help), with the number and
 * its standard words small for support. They stand alone (no built assets), take the tokens' colours, read in Urdu
 * from right to left, and never show the technical error or echo the address.
 */

beforeEach(function () {
    config(['app.debug' => false]);
    foreach ([403, 419, 429, 500, 503] as $code) {
        Route::get("/__error-page/{$code}", fn () => abort($code));
    }
    Route::get('/__error-page/crash', fn () => throw new RuntimeException('database password is hunter2 in /var/www/app.php'));
});

it('answers an address nobody knows with a page that says what to do next', function () {
    $body = $this->get('/no-such-page-here')->assertNotFound()->getContent();

    expect($body)->toContain('<h1>We can&#039;t find that page</h1>')
        ->toContain('The link may be old, or the page has moved.')
        ->toContain('<a class="err-btn err-btn-primary" href="'.url('/').'">Go to the home page</a>')
        ->toContain('404 Not Found')
        ->not->toContain('/build/');
});

it('sends someone signed in back to their Library', function () {
    $this->actingAs(Fx::user());

    $body = $this->get('/app/sessions/01JNOSUCHSESSION0000000000')->assertNotFound()->getContent();

    expect($body)->toContain('<a class="err-btn err-btn-primary" href="'.url('/app/sessions').'">Go to your Library</a>');
});

it('gives each error its own sentence and main button', function (int $code, string $title, string $button) {
    $body = $this->get("/__error-page/{$code}")->assertStatus($code)->getContent();

    expect($body)->toContain("<h1>{$title}</h1>")->toContain($button);
})->with([
    '403' => [403, 'You can&#039;t open this page', '>Go to the home page</a>'],
    '419' => [419, 'This page was open for too long', '>Open the page again</a>'],
    '429' => [429, 'Too many tries in a short time', '>Try again</a>'],
    '500' => [500, 'Something went wrong on our side', '>Try again</a>'],
    '503' => [503, 'We&#039;ll be back in a few minutes', '>Try again</a>'],
]);

it('says on 403 that the page is another account\'s or outside the person\'s role, in English and Urdu, not only "share it again"', function () {
    $sentence = 'It belongs to another account or workspace, or your role here doesn\'t include it. Sign in with the account it was shared with, or ask the workspace\'s owner.';
    $en = $this->get('/__error-page/403')->assertForbidden()->getContent();
    expect($en)->toContain(e($sentence))->not->toContain('share it again');

    $ur = $this->get('/__error-page/403', ['Accept-Language' => 'ur'])->assertForbidden()->getContent();
    expect($ur)->toContain('<html lang="ur" dir="rtl">')->toContain(e(__($sentence, [], 'ur')))
        ->and(__($sentence, [], 'ur'))->not->toBe($sentence)->toContain('رول');
});

it('tries the same address again after a crash, and never shows what went wrong inside', function () {
    $body = $this->get('/__error-page/crash?x=1')->assertStatus(500)->getContent();

    expect($body)->toContain('<a class="err-btn err-btn-primary" href="'.url('/__error-page/crash?x=1').'">Try again</a>')
        ->toContain('500 Internal Server Error')
        ->not->toContain('hunter2')->not->toContain('RuntimeException')->not->toContain('app.php')
        ->not->toContain('Stack trace');
});

it('sends a form back to the page before it only when that page is on this site', function () {
    Route::post('/__error-page/form', fn () => abort(419));

    $home = $this->post('/__error-page/form', [], ['Referer' => 'https://'.parse_url(url('/'), PHP_URL_HOST).'.evil.example/login'])->assertStatus(419)->getContent();
    $back = $this->post('/__error-page/form', [], ['Referer' => url('/app/settings/profile')])->assertStatus(419)->getContent();

    expect($home)->toContain('<a class="err-btn err-btn-primary" href="'.url('/').'">Open the page again</a>')
        ->not->toContain('evil.example')
        ->and($back)->toContain('<a class="err-btn err-btn-primary" href="'.url('/app/settings/profile').'">Open the page again</a>');
});

it('reads in Urdu from right to left for a browser that asks for Urdu', function () {
    $body = $this->get('/no-such-page-here', ['Accept-Language' => 'ur'])->assertNotFound()->getContent();

    expect($body)->toContain('<html lang="ur" dir="rtl">')->toContain('<h1>یہ صفحہ نہیں مل رہا</h1>')
        ->toContain('ہوم پیج پر جائیں');
});

it('draws with the tokens, light or dark as the system is', function () {
    $body = $this->get('/no-such-page-here')->getContent();

    expect($body)->toContain('--el-role-bg-canvas')->toContain('@media (prefers-color-scheme: dark)')
        ->toContain('background-color: var(--el-role-bg-canvas);')
        ->toContain('.err-btn-primary { border-color: var(--el-role-accent-default); background-color: var(--el-role-accent-default);');
});

it('opens a page again by itself after a deploy, in English and Urdu, but not a button\'s request', function () {
    $wait = 'We\'re making the service better. Your recordings are safe, and this page opens by itself as soon as we\'re back.';
    $later = 'We\'re making the service better. Your recordings are safe; try again shortly.';
    Route::post('/__error-page/503', fn () => abort(503));

    $en = $this->get('/__error-page/503?x=1')->assertStatus(503)->getContent();
    $post = $this->post('/__error-page/503', [], ['Referer' => url('/app/sessions')])->assertStatus(503)->getContent();
    $crash = $this->get('/__error-page/500')->getContent();
    $ur = $this->get('/__error-page/503', ['Accept-Language' => 'ur'])->assertStatus(503)->getContent();

    expect($en)->toContain('<meta http-equiv="refresh" content="10;url='.e(url('/__error-page/503?x=1')).'">')->toContain(e($wait))
        ->and($ur)->toContain('<meta http-equiv="refresh" content="10;url='.url('/__error-page/503').'">')->toContain(e(__($wait, [], 'ur')))
        ->and(__($wait, [], 'ur'))->not->toBe($wait)->toContain('خود')
        ->and($post)->not->toContain('http-equiv="refresh"')->toContain(e($later))->not->toContain(e($wait))
        ->toContain('<a class="err-btn err-btn-primary" href="'.url('/app/sessions').'">Try again</a>')
        ->and($crash)->not->toContain('http-equiv="refresh"');
});

it('shows the mark beside the name, drawn into the page so it needs nothing loaded', function (string $address) {
    $body = $this->get($address)->getContent();

    expect(preg_match('/<a class="err-brand" href="[^"]*" dir="ltr"><svg class="err-mark" [^>]*aria-hidden="true"[^>]*>(.*?)<\/svg>EchoLedger<\/a>/s', $body, $m))->toBe(1)
        ->and($m[1])->toContain('<rect width="64" height="64"')->toContain('fill="#3E63DD"')
        ->and($body)->toContain('.err-mark { flex: none; width: var(--el-space-24); height: var(--el-space-24); }')
        ->not->toContain('<img');
})->with(['404' => ['/no-such-page-here'], '503' => ['/__error-page/503']]);
