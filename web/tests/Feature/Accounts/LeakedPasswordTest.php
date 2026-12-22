<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use App\Services\Accounts\LeakedPasswordCheck;
use App\Support\Api\AccountRules;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\Rules\Password;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class);

/*
| A new password known from a data leak is refused, in Settings, on the reset page (both Password::default()) and in
| the apps (PUT /api/account/password, `password_compromised` beside the words). Only the first 5 characters of the
| password's SHA-1 hash leave the server; a slow or missing answer lets the password through after 3 seconds.
*/

const LEAKED_PASSWORD = 'a-leaked-password-42';
const FRESH_PASSWORD = 'a-fresh-password-42';

beforeEach(function () {
    $this->checksLeakedPasswords = true;
    Mail::fake();
});

/** Have I Been Pwned's answer for [$password]'s range: its own suffix seen [$count] times among others, as the API pads. */
function pwnedRange(string $password, int $count): string
{
    $suffix = substr(strtoupper(sha1($password)), 5);

    return implode("\r\n", ['0018A45C4D1DEF81644B54AB7F969B88D65:0', $suffix.':'.$count, '011053FD0102E94D6AE2F8B83D76FAF94F6:13']);
}

function fakePwned(?string $leaked): void
{
    Http::fake(['api.pwnedpasswords.com/*' => Http::response($leaked !== null ? pwnedRange($leaked, 2_000) : '0018A45C4D1DEF81644B54AB7F969B88D65:3')]);
}

function changePassword(object $test, string $new): TestResponse
{
    $user = Fx::user();
    [, $token] = $test->enroll($user);
    $test->user = $user;

    return $test->asToken($token)->putJson('/api/account/password', ['current' => 'password', 'new' => $new]);
}

it('refuses a leaked password from the apps with password_compromised and readable words, and keeps the old one', function () {
    fakePwned(LEAKED_PASSWORD);

    changePassword($this, LEAKED_PASSWORD)->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('errors.new', [AccountRules::LEAKED])
        ->assertJsonPath('error_codes.new', [['code' => 'password_compromised']]);
    expect(Hash::check('password', $this->user->fresh()->password))->toBeTrue()
        ->and(AccountRules::LEAKED)->toBe('This password has appeared in a data leak. Choose a different one.');
});

it('takes a password the service has not seen', function () {
    fakePwned(null);

    changePassword($this, FRESH_PASSWORD)->assertNoContent();
    expect(Hash::check(FRESH_PASSWORD, $this->user->fresh()->password))->toBeTrue();
});

it('lets the password through when the service is down or answers an error, and logs no password', function (Closure $answer) {
    Http::fake(['api.pwnedpasswords.com/*' => $answer]);
    Exceptions::fake();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });

    changePassword($this, LEAKED_PASSWORD)->assertNoContent();
    expect(Hash::check(LEAKED_PASSWORD, $this->user->fresh()->password))->toBeTrue()
        ->and(implode("\n", $logged))->toContain('Leaked-password check unavailable')->not->toContain(LEAKED_PASSWORD)
        ->not->toContain(substr(strtoupper(sha1(LEAKED_PASSWORD)), 0, 5));
    // Laravel's own verifier reports the failure with a trace, which may hold the password among its arguments.
    Exceptions::assertNothingReported();
})->with([
    'no answer' => fn (): Closure => fn () => throw new ConnectionException('timed out'),
    'an error' => fn (): Closure => fn () => Http::response('', 503),
]);

it('sends only the first 5 characters of the hash, and asks nothing about a password already refused', function () {
    fakePwned(null);
    $hash = strtoupper(sha1(FRESH_PASSWORD));

    changePassword($this, 'short1')->assertStatus(422)->assertJsonPath('error_codes.new.0.code', 'too_short');
    Http::assertNothingSent();

    $this->asToken(Fx::token(Fx::device($this->user)))->putJson('/api/account/password', ['current' => 'password', 'new' => FRESH_PASSWORD])->assertNoContent();
    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://api.pwnedpasswords.com/range/'.substr($hash, 0, 5)
        && ! str_contains($request->url(), substr($hash, 5)) && $request->hasHeader('Add-Padding', 'true'));
});

it('waits at most 3 seconds for the service', function () {
    $verifier = app(UncompromisedVerifier::class);

    expect(AppServiceProvider::PASSWORD_LEAK_TIMEOUT)->toBe(3)
        ->and($verifier)->toBeInstanceOf(LeakedPasswordCheck::class)
        ->and((fn (): int => $this->timeout)->call($verifier))->toBe(3);
});

it('refuses it in the console too, with the field\'s name, in English and Urdu', function () {
    fakePwned(LEAKED_PASSWORD);
    $message = fn (): string => Validator::make(['password' => LEAKED_PASSWORD], ['password' => Password::default()], [], ['password' => 'new password'])->errors()->first('password');

    expect($message())->toBe('This new password has appeared in a data leak. Choose a different one.');
    app()->setLocale('ur');
    expect($message())->toContain('ڈیٹا لیک');
    app()->setLocale('en');

    // A password not in the answer passes the same rule.
    expect(Validator::make(['password' => FRESH_PASSWORD], ['password' => Password::default()])->passes())->toBeTrue();
});

it('never asks the service in other tests: every password passes there', function () {
    $this->checksLeakedPasswords = false;
    Http::fake();

    expect(app(UncompromisedVerifier::class)->verify(['value' => LEAKED_PASSWORD, 'threshold' => 0]))->toBeTrue();
    Http::assertNothingSent();
});
