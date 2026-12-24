<?php

declare(strict_types=1);

use App\Filament\Auth\Login;
use App\Filament\Auth\Register;
use App\Mail\EmailCodeMail;
use App\Services\Accounts\SignUp;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/account_helpers.php';

/*
| Keyboard focus on the console's sign-in: each step's first field takes it when Livewire adds the field, since the
| button that had it is gone and the email above is read-only by then. Filament's autofocus only works on page load.
*/

beforeEach(function () {
    Filament::setCurrentPanel('app');
    Mail::fake();
    Http::preventStrayRequests();
    $this->person = Fx::user(['email' => 'farah@example.test', 'password' => 'a-good-password-42']);
});

function signInFocusCode(string $email): string
{
    $code = null;
    Mail::assertQueued(EmailCodeMail::class, function (EmailCodeMail $mail) use ($email, &$code): bool {
        if ($mail->hasTo($email)) {
            $code = $mail->code;
        }

        return true;
    });

    return (string) $code;
}

/** The <input> tag of one field of the sign-in form, as the page now shows it. */
function signInFocusInput(Testable $page, string $field): string
{
    $html = $page->html();
    expect(preg_match('/<input\b(?:[^>"]|"[^"]*")*\bid="form\.'.preg_quote($field, '/').'"(?:[^>"]|"[^"]*")*>/s', $html, $tag))->toBe(1, "No {$field} field on the page");

    return $tag[0];
}

const SIGN_IN_FOCUS_HOOK = 'x-init="$nextTick(() => $el.focus())"';

it('moves the focus to the password when the password step appears', function () {
    $page = Livewire::test(Login::class)->fillForm(['email' => 'farah@example.test'])->call('authenticate')->assertSet('step', Login::STEP_PASSWORD);

    expect(signInFocusInput($page, 'password'))->toContain(SIGN_IN_FOCUS_HOOK)
        ->and(signInFocusInput($page, 'email'))->toContain('readonly')->not->toContain(SIGN_IN_FOCUS_HOOK);
});

it('moves the focus to the emailed code, then to the authenticator code', function () {
    [$secret] = accountsEnrolTotp($this->person);
    $page = Livewire::test(Login::class)->fillForm(['email' => 'farah@example.test'])->call('authenticate')
        ->call('emailCode')->assertSet('step', Login::STEP_CODE);
    $code = signInFocusInput($page, 'code');
    expect($code)->toContain(SIGN_IN_FOCUS_HOOK)->toContain('inputmode="numeric"')->toContain('maxlength="9"');

    $page->fillForm(['code' => signInFocusCode('farah@example.test')])->call('authenticate')->assertSet('step', Login::STEP_OTP);
    expect(signInFocusInput($page, 'otp'))->toContain(SIGN_IN_FOCUS_HOOK);
    $this->assertGuest('web');
    expect($secret)->not->toBe('');
});

it('moves the focus to the name when a new address reaches the profile step', function () {
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    $page = Livewire::test(Register::class)->fillForm(['email' => 'new.one@example.test'])->call('authenticate')->assertSet('step', Login::STEP_CODE);

    $page->fillForm(['code' => signInFocusCode('new.one@example.test')])->call('authenticate')->assertSet('step', Login::STEP_PROFILE);
    expect(signInFocusInput($page, 'name'))->toContain(SIGN_IN_FOCUS_HOOK);
});

it('keeps the email field on the browser\'s own autofocus when the page opens', function () {
    $email = signInFocusInput(Livewire::test(Login::class), 'email');

    expect($email)->toContain('autofocus')->not->toContain('x-init');
});

/** The first <input> of a field of Filament's two-step challenge (after a password), as the page now shows it. */
function signInFocusChallengeInput(Testable $page, string $field): string
{
    $html = $page->html();
    expect(preg_match('/<input\b(?:[^>"]|"[^"]*")*\bid="multiFactorChallengeForm\.app\.'.preg_quote($field, '/').'"(?:[^>"]|"[^"]*")*>/s', $html, $tag))->toBe(1, "No {$field} field on the page");

    return $tag[0];
}

it('moves the focus to the authenticator code asked for after a password, and to a recovery code when chosen', function () {
    accountsEnrolTotp($this->person);
    $page = Livewire::test(Login::class)->fillForm(['email' => 'farah@example.test'])->call('authenticate')->assertSet('step', Login::STEP_PASSWORD)
        ->fillForm(['password' => 'a-good-password-42'])->call('authenticate');
    expect($page->get('userUndertakingMultiFactorAuthentication'))->not->toBeEmpty();
    $this->assertGuest('web');
    expect(signInFocusChallengeInput($page, 'code'))->toContain(SIGN_IN_FOCUS_HOOK)->toContain('autocomplete="one-time-code"');

    $page->set('data.multiFactor.app.useRecoveryCode', true);
    expect(signInFocusChallengeInput($page, 'recoveryCode'))->toContain(SIGN_IN_FOCUS_HOOK);
});
