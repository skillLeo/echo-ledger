<?php

declare(strict_types=1);

use App\Filament\Auth\Login;
use App\Filament\Auth\Register;
use App\Mail\EmailCodeMail;
use App\Models\User;
use App\Services\Accounts\SignUp;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

// The sign-in and sign-up steps count tries per network address and email, each step on its own, with a looser cap
// for everyone on one network address together.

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
        ->assertSet('step', Login::STEP_EMAIL)->assertNotified('Too many login attempts');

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
        ->fillForm(['name' => 'Ayesha Malik', 'accept_terms' => true])->call('authenticate')->assertHasNoFormErrors();

    expect(User::query()->where('email', 'new.person@example.test')->exists())->toBeTrue();
});

it('still caps everyone on one network address together, and opens again a minute later', function () {
    // Sign-up is closed: each new address is told so at the email step, after its try was counted.
    $page = Livewire::test(Login::class);
    foreach (range(1, Login::PER_ADDRESS_PER_MINUTE) as $i) {
        $page->fillForm(['email' => "person{$i}@example.test"])->call('authenticate')->assertHasFormErrors(['email']);
    }
    $page->fillForm(['email' => 'one.more@example.test'])->call('authenticate')
        ->assertHasNoFormErrors()->assertNotified('Too many login attempts');

    $this->travel(61)->seconds();
    $page->fillForm(['email' => 'one.more@example.test'])->call('authenticate')->assertHasFormErrors(['email']);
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
