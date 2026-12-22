<?php

declare(strict_types=1);

use App\Mail\EmailCodeMail;
use App\Models\DeviceSignInCode;
use App\Models\User;
use App\Services\Accounts\DeviceSignIn;
use App\Services\Accounts\WebProof;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/account_helpers.php';

/*
| The apps' browser sign-in gives the app a lasting token, so a signed-in browser alone (someone else at an unlocked
| computer, a stolen session) must not approve it. "Sign in" first asks for the proof the account can give (password,
| authenticator code, or a code by email), unless this browser confirmed it's them in the last 10 minutes.
*/

beforeEach(function () {
    Mail::fake();
});

/** @return array<string, string> */
function appSignInQuery(): array
{
    return ['code_challenge' => DeviceSignIn::challengeOf(str_repeat('v', 43)), 'code_challenge_method' => 'S256', 'state' => 'st-proof',
        'redirect_uri' => DeviceSignIn::REDIRECT_URI, 'name' => 'Work laptop', 'platform' => 'windows'];
}

function approveAppSignIn(User $user, array $extra = []): TestResponse
{
    return test()->actingAs($user, 'web')->post('/device/sign-in', [...appSignInQuery(), ...$extra]);
}

function signInCodes(): int
{
    return DeviceSignInCode::query()->count();
}

it('asks for the password before approving, and approves with it', function () {
    $user = Fx::user(['password' => 'a-long-password-1']);
    $page = route('device.sign-in', appSignInQuery());

    $this->actingAs($user, 'web')->get($page)->assertOk()->assertSee('Your password')->assertSee('name="proof"', false);
    approveAppSignIn($user)->assertRedirect($page)->assertSessionHasErrors('proof');
    approveAppSignIn($user, ['proof' => 'not-my-password'])->assertRedirect($page)->assertSessionHasErrors('proof');
    expect(signInCodes())->toBe(0);

    $location = (string) approveAppSignIn($user, ['proof' => 'a-long-password-1'])->headers->get('Location');
    expect($location)->toStartWith(DeviceSignIn::REDIRECT_URI.'?code=')->and(signInCodes())->toBe(1);
});

it('goes straight on within 10 minutes of a proof, and asks again after', function () {
    $user = Fx::user(['password' => 'a-long-password-1']);
    approveAppSignIn($user, ['proof' => 'a-long-password-1']);

    $this->get('/device/sign-in?'.http_build_query(appSignInQuery()))->assertOk()->assertDontSee('name="proof"', false);
    expect((string) approveAppSignIn($user)->headers->get('Location'))->toStartWith(DeviceSignIn::REDIRECT_URI.'?code=');

    $this->travel(WebProof::MINUTES * 60 + 1)->seconds();
    approveAppSignIn($user)->assertSessionHasErrors('proof');
    expect(signInCodes())->toBe(2);
});

it('takes only a code from the authenticator app with two-step on', function () {
    $user = Fx::user(['password' => 'a-long-password-1']);
    [$secret] = accountsEnrolTotp($user);
    $user = $user->fresh();

    $this->actingAs($user, 'web')->get('/device/sign-in?'.http_build_query(appSignInQuery()))->assertSee('Code from your authenticator app');
    approveAppSignIn($user, ['proof' => 'a-long-password-1'])->assertSessionHasErrors('proof');
    expect(signInCodes())->toBe(0);

    expect((string) approveAppSignIn($user, ['proof' => accountsTotp($user, $secret)])->headers->get('Location'))->toStartWith(DeviceSignIn::REDIRECT_URI.'?code=');
});

it('emails a code to an account with no password and no two-step, and takes it', function () {
    $user = Fx::user(['has_password' => false]);
    $page = route('device.sign-in', appSignInQuery());

    $this->actingAs($user, 'web')->get($page)->assertSee('Email me a code');
    approveAppSignIn($user, ['send_code' => '1'])->assertRedirect($page)->assertSessionHasNoErrors();
    $this->get($page)->assertSee('Sent to');
    expect(signInCodes())->toBe(0);

    $code = (string) Mail::queued(EmailCodeMail::class)->last()->code;
    expect((string) approveAppSignIn($user, ['proof' => $code])->headers->get('Location'))->toStartWith(DeviceSignIn::REDIRECT_URI.'?code=');
});

it('lets Cancel through without a proof', function () {
    $user = Fx::user(['password' => 'a-long-password-1']);

    expect((string) approveAppSignIn($user, ['cancel' => '1'])->headers->get('Location'))->toStartWith(DeviceSignIn::REDIRECT_URI.'?error=access_denied')
        ->and(signInCodes())->toBe(0);
});

it('refuses an account that cannot sign a device in before asking for a proof', function () {
    $unconfirmed = User::factory()->unverified()->create();

    approveAppSignIn($unconfirmed, ['proof' => 'whatever'])->assertForbidden()->assertSee('Confirm your email');
    expect(signInCodes())->toBe(0);
});
