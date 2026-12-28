<?php

declare(strict_types=1);

use App\Filament\Auth\Login;
use App\Filament\Auth\Register;
use App\Mail\EmailCodeMail;
use App\Models\User;
use App\Services\Accounts\SignUp;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\Attempting;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

// The sign-in and sign-up steps count tries per network and email, each step on its own, with looser caps for
// everyone on one network together, shared by both pages.

beforeEach(function () {
    Filament::setCurrentPanel('app');
    Mail::fake();
});

/** The code last emailed to [$email]. */
function signInLimitsCodeFor(string $email): string
{
    $code = '';
    Mail::assertQueued(EmailCodeMail::class, function (EmailCodeMail $mail) use ($email, &$code): bool {
        if ($mail->hasTo($email)) {
            $code = $mail->code;
        }

        return true;
    });

    return $code;
}

/** A 6-digit code that is not [$code]. */
function signInLimitsWrongCode(string $code): string
{
    return $code === '000000' ? '111111' : '000000';
}

it('counts Continue per person: ten from one person do not stop the next person on the same network', function () {
    Fx::user(['email' => 'first.person@example.test', 'password' => 'correct-password-123']);
    Fx::user(['email' => 'second.person@example.test', 'password' => 'correct-password-123']);

    foreach (range(1, 10) as $i) {
        Livewire::test(Login::class)->fillForm(['email' => 'first.person@example.test'])->call('authenticate')
            ->assertSet('step', Login::STEP_PASSWORD);
    }
    Livewire::test(Login::class)->fillForm(['email' => 'first.person@example.test'])->call('authenticate')
        ->assertSet('step', Login::STEP_EMAIL)->assertNotified('Too many tries. Try again in 1 minute.');

    Livewire::test(Login::class)->fillForm(['email' => 'second.person@example.test'])->call('authenticate')
        ->assertSet('step', Login::STEP_PASSWORD);
});

it('counts wrong passwords per person: five wrong ones for one account do not stop another account on the same network', function () {
    Fx::user(['email' => 'first.person@example.test', 'password' => 'correct-password-123']);
    $second = Fx::user(['email' => 'second.person@example.test', 'password' => 'correct-password-123']);

    foreach (range(1, 5) as $i) {
        Livewire::test(Login::class)->fillForm(['email' => 'first.person@example.test', 'password' => 'wrong-password'])->call('authenticate');
    }
    expect(Auth::guard('web')->check())->toBeFalse();

    Livewire::test(Login::class)->fillForm(['email' => 'second.person@example.test', 'password' => 'correct-password-123'])->call('authenticate');
    expect(Auth::guard('web')->id())->toBe($second->id);
});

it('gives each sign-up step its own count: wrong codes do not use up the last step', function () {
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    $page = Livewire::test(Register::class)->fillForm(['email' => 'new.person@example.test'])->call('authenticate')
        ->assertSet('step', Login::STEP_CODE);
    $code = signInLimitsCodeFor('new.person@example.test');

    foreach (range(1, 3) as $i) {
        $page->fillForm(['code' => signInLimitsWrongCode($code)])->call('authenticate')->assertHasFormErrors(['code']);
    }
    $page->fillForm(['code' => $code])->call('authenticate')->assertSet('step', Login::STEP_PROFILE)
        ->fillForm(['name' => 'Ayesha Malik', 'accept_terms' => true, 'adult' => true])->call('authenticate')->assertHasNoFormErrors();

    expect(User::query()->where('email', 'new.person@example.test')->exists())->toBeTrue();
});

it('still caps everyone on one network together, and opens again a minute later', function () {
    // Sign-up is closed: each new address is told so at the email step, after its try was counted.
    $page = Livewire::test(Login::class);
    foreach (range(1, Login::PER_NETWORK_PER_MINUTE) as $i) {
        $page->fillForm(['email' => "person{$i}@example.test"])->call('authenticate')->assertHasFormErrors(['email']);
    }
    $page->fillForm(['email' => 'one.more@example.test'])->call('authenticate')
        ->assertHasNoFormErrors()->assertNotified('Too many tries. Try again in 1 minute.');

    $this->travel(61)->seconds();
    $page->fillForm(['email' => 'one.more@example.test'])->call('authenticate')->assertHasFormErrors(['email']);
});

it('shares the network\'s count between the sign-in and sign-up pages', function () {
    $this->freezeTime();
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    $login = Livewire::test(Login::class);
    $register = Livewire::test(Register::class);
    foreach (range(1, Login::PER_NETWORK_PER_MINUTE) as $i) {
        ($i % 2 === 0 ? $login : $register)->fillForm(['email' => "person{$i}@example.test"])->call('authenticate')->call('startOver');
    }

    $register->fillForm(['email' => 'one.more@example.test'])->call('authenticate')->assertNotified('Too many tries. Try again in 60 seconds.');
    $login->fillForm(['email' => 'one.more@example.test'])->call('authenticate')->assertSet('step', Login::STEP_EMAIL)
        ->assertNotified('Too many tries. Try again in 1 minute.');
});

it('looks up at most so many addresses an hour from one network', function () {
    Fx::user(['email' => 'first.person@example.test', 'password' => 'correct-password-123']);
    Livewire::test(Login::class)->fillForm(['email' => 'first.person@example.test'])->call('authenticate')->assertSet('step', Login::STEP_PASSWORD);
    $key = Login::networkKey('lookups', '127.0.0.1');
    expect(RateLimiter::attempts($key))->toBe(1);

    foreach (range(2, Login::LOOKUPS_PER_NETWORK_HOUR) as $i) {
        RateLimiter::hit($key, 3600);
    }
    $this->travel(2)->minutes();
    Livewire::test(Login::class)->fillForm(['email' => 'first.person@example.test'])->call('authenticate')
        ->assertSet('step', Login::STEP_EMAIL)->assertNotified('Too many tries. Try again in 58 minutes.');

    $this->travel(1)->hours();
    Livewire::test(Login::class)->fillForm(['email' => 'first.person@example.test'])->call('authenticate')->assertSet('step', Login::STEP_PASSWORD);
});

it('takes at most so many wrong passwords from one network in 15 minutes, whichever accounts they were for', function () {
    $last = Login::WRONG_PASSWORDS_PER_NETWORK + 1;
    foreach (range(1, $last) as $i) {
        $user = Fx::user(['email' => "person{$i}@example.test", 'password' => 'correct-password-123']);
    }
    // Right passwords take no place: an office signing in together is not held up.
    foreach (range(1, 5) as $i) {
        Livewire::test(Login::class)->fillForm(['email' => "person{$i}@example.test", 'password' => 'correct-password-123'])->call('authenticate');
        expect(Auth::guard('web')->check())->toBeTrue();
        Auth::guard('web')->logout();
    }
    foreach (range(1, Login::WRONG_PASSWORDS_PER_NETWORK) as $i) {
        Livewire::test(Login::class)->fillForm(['email' => "person{$i}@example.test", 'password' => 'wrong-password'])->call('authenticate')
            ->assertHasFormErrors(['email']);
    }

    Livewire::test(Login::class)->fillForm(['email' => "person{$last}@example.test", 'password' => 'correct-password-123'])->call('authenticate')
        ->assertNotified('Too many failed sign-ins. Try again in 15 minutes.');
    expect(Auth::guard('web')->check())->toBeFalse();

    $this->travel(16)->minutes();
    Livewire::test(Login::class)->fillForm(['email' => "person{$last}@example.test", 'password' => 'correct-password-123'])->call('authenticate');
    expect(Auth::guard('web')->id())->toBe($user->id);
});

it('holds a place among the wrong passwords while a password is checked, so tries sent at once cannot all pass', function () {
    $user = Fx::user(['email' => 'first.person@example.test', 'password' => 'correct-password-123']);
    $key = Login::networkKey('wrong-passwords', '127.0.0.1');
    $during = null;
    Event::listen(Attempting::class, function () use ($key, &$during): void {
        $during ??= RateLimiter::attempts($key);
    });

    Livewire::test(Login::class)->fillForm(['email' => 'first.person@example.test', 'password' => 'correct-password-123'])->call('authenticate');

    expect($during)->toBe(1)
        ->and(RateLimiter::attempts($key))->toBe(0)
        ->and(Auth::guard('web')->id())->toBe($user->id);
});

it('counts an IPv6 network by its /64', function () {
    expect(Login::networkKey('continue', '2001:db8:1:2::1'))->toBe(Login::networkKey('continue', '2001:db8:1:2:ffff::9'))
        ->and(Login::networkKey('continue', '2001:db8:1:3::1'))->not->toBe(Login::networkKey('continue', '2001:db8:1:2::1'));
});

it('says "Too many tries" on the sign-up page', function () {
    $this->freezeTime();
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    $page = Livewire::test(Register::class)->fillForm(['email' => 'new.person@example.test'])->call('authenticate')
        ->assertSet('step', Login::STEP_CODE);
    $wrong = signInLimitsWrongCode(signInLimitsCodeFor('new.person@example.test'));

    foreach (range(1, 10) as $i) {
        $page->fillForm(['code' => $wrong])->call('authenticate')->assertHasFormErrors(['code']);
    }
    $page->fillForm(['code' => $wrong])->call('authenticate')->assertHasNoFormErrors()
        ->assertNotified('Too many tries. Try again in 60 seconds.');
});
