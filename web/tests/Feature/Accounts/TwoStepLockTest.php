<?php

declare(strict_types=1);

use App\Filament\Auth\Login;
use App\Models\User;
use App\Services\Accounts\SignInGuard;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\Failed;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| The console's sign-in with a password and an authenticator code: a wrong code counts as a failed sign-in, as on the
| apps and after an email code. Five in 15 minutes close the address for the rest of them, however slowly they come,
| so a person who has the password cannot try codes until one fits.
*/

/** @return array{0: User, 1: string} an account with the authenticator app on, and its secret */
function lockTestPerson(): array
{
    Filament::setCurrentPanel('app');
    $user = User::factory()->create(['email' => 'two-step-lock@example.test']);
    $provider = AppAuthentication::make();
    $secret = $provider->generateSecret();
    $provider->saveSecret($user, $secret);

    return [$user->fresh(), $secret];
}

function lockTestCode(User $user, string $secret): string
{
    $provider = collect(Filament::getPanel('app')->getMultiFactorAuthenticationProviders())->first(fn (mixed $p): bool => $p instanceof AppAuthentication);

    return $provider->getCurrentCode($user, $secret);
}

/** The sign-in page at its authenticator step: the email and the right password given. */
function lockTestChallenge(): Testable
{
    return Livewire::test(Login::class)->fillForm(['email' => 'two-step-lock@example.test', 'password' => 'password'])->call('authenticate');
}

it('closes the address after wrong authenticator codes, even when they come slowly', function () {
    [$user, $secret] = lockTestPerson();
    $login = lockTestChallenge();

    // 20 wrong codes in four minutes: never more than the page's own 5 a minute.
    foreach (range(1, 4) as $minute) {
        foreach (range(1, 5) as $try) {
            $login->set('data.multiFactor.app.code', '000000')->call('authenticate');
        }
        $this->travel(61)->seconds();
    }
    $login->set('data.multiFactor.app.code', lockTestCode($user, $secret))->call('authenticate');

    $this->assertGuest('web');
    expect(app(SignInGuard::class)->lockedFor('two-step-lock@example.test'))->toBeGreaterThan(0);
});

it('counts each wrong code once, and the fifth closes the address for 15 minutes', function () {
    [$user, $secret] = lockTestPerson();
    $login = lockTestChallenge();
    foreach (range(1, 4) as $try) {
        $login->set('data.multiFactor.app.code', '000000')->call('authenticate')->assertHasErrors();
    }
    expect(app(SignInGuard::class)->lockedFor('two-step-lock@example.test'))->toBe(0);

    $login->set('data.multiFactor.app.code', '000000')->call('authenticate');
    expect(app(SignInGuard::class)->lockedFor('two-step-lock@example.test'))->toBeGreaterThan(0);

    // The right password does not open it either while it is closed.
    lockTestChallenge();
    $this->assertGuest('web');

    $this->travel(16)->minutes();
    lockTestChallenge()->set('data.multiFactor.app.code', lockTestCode($user, $secret))->call('authenticate');
    $this->assertAuthenticatedAs($user, 'web');
});

it('signs in with the right code after a few wrong ones, and starts the count again', function () {
    [$user, $secret] = lockTestPerson();
    $login = lockTestChallenge();
    foreach (range(1, 3) as $try) {
        $login->set('data.multiFactor.app.code', '000000')->call('authenticate');
    }
    $login->set('data.multiFactor.app.code', lockTestCode($user, $secret))->call('authenticate');

    $this->assertAuthenticatedAs($user, 'web');
    expect(RateLimiter::attempts('sign-in-failures:'.hash('sha256', 'two-step-lock@example.test')))->toBe(0);
});

it('counts failures for the account\'s own stored address', function () {
    [$user] = lockTestPerson();
    foreach (range(1, SignInGuard::MAX_FAILURES) as $try) {
        event(new Failed('web', $user, ['email' => 'another-spelling@example.test', 'password' => 'wrong']));
    }

    expect(app(SignInGuard::class)->lockedFor('two-step-lock@example.test'))->toBeGreaterThan(0);
    lockTestChallenge();
    $this->assertGuest('web');
});

it('counts a code before it is checked, so the fifth try closes the address even after four counted elsewhere', function () {
    [$user, $secret] = lockTestPerson();
    $login = lockTestChallenge();
    foreach (range(1, 4) as $try) {
        app(SignInGuard::class)->fail('two-step-lock@example.test', $user->id);
    }

    $login->set('data.multiFactor.app.code', '000000')->call('authenticate');
    $login->set('data.multiFactor.app.code', lockTestCode($user, $secret))->call('authenticate');

    $this->assertGuest('web');
});
