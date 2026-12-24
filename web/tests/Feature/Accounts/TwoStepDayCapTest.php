<?php

declare(strict_types=1);

use App\Filament\Auth\Login;
use App\Mail\EmailCodeMail;
use App\Mail\SecurityChangeMail;
use App\Models\AuditEvent;
use App\Services\Accounts\TwoStepGuesses;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/account_helpers.php';

/*
| Wrong authenticator codes over a day, on top of the 15-minute lock (TwoStepGuesses): the fifth emails the holder, and
| after twenty the password no longer leads to the code for up to a day, while an email code still signs in. The console
| and the apps count alike.
*/

beforeEach(function () {
    Mail::fake();
    Filament::setCurrentPanel('app');
    $this->person = Fx::user(['email' => 'day-cap@example.test', 'password' => 'a-good-password-42']);
    [$this->secret] = accountsEnrolTotp($this->person);
    $this->person = $this->person->fresh();
});

/** The console's sign-in at its authenticator step: the email and the right password given. */
function dayCapChallenge(): Testable
{
    return Livewire::test(Login::class)->fillForm(['email' => 'day-cap@example.test', 'password' => 'a-good-password-42'])->call('authenticate');
}

/** [$rounds] rounds of five wrong codes at the console, each after the last round's 15-minute lock ended. */
function dayCapWrongRounds(object $test, int $rounds): void
{
    foreach (range(1, $rounds) as $round) {
        $login = dayCapChallenge();
        foreach (range(1, 5) as $try) {
            $login->set('data.multiFactor.app.code', '000000')->call('authenticate');
        }
        $test->travel(16)->minutes();
    }
}

function dayCapWarnings(): int
{
    return Mail::queued(SecurityChangeMail::class, fn (SecurityChangeMail $m): bool => $m->change === SecurityChangeMail::TWO_STEP_GUESSED
        && $m->hasTo('day-cap@example.test'))->count();
}

function dayCapEmailCode(): string
{
    return (string) Mail::queued(EmailCodeMail::class, fn (EmailCodeMail $m): bool => $m->hasTo('day-cap@example.test'))->last()?->code;
}

it('stops the password leading to the code after a day of wrong codes, while an email code still signs in', function () {
    // 20 wrong codes in about an hour: never more than the 15-minute lock lets through.
    dayCapWrongRounds($this, 4);

    $login = dayCapChallenge()->set('data.multiFactor.app.code', accountsTotp($this->person, $this->secret))->call('authenticate');
    $this->assertGuest('web');
    $login->assertNotified(__(TwoStepGuesses::PAUSED))->assertSet('step', Login::STEP_EMAIL);
    expect(AuditEvent::query()->where('event', 'two_step_paused')->where('user_id', $this->person->id)->count())->toBe(1);

    // "Email me a code": the inbox as well as the code.
    $page = Livewire::test(Login::class)->fillForm(['email' => 'day-cap@example.test'])->call('authenticate')->call('emailCode');
    $page->fillForm(['code' => dayCapEmailCode()])->call('authenticate')->assertSet('step', Login::STEP_OTP);
    $page->fillForm(['otp' => accountsTotp($this->person, $this->secret)])->call('authenticate');
    $this->assertAuthenticatedAs($this->person, 'web');
});

it('lets the password lead to the code again after a day', function () {
    dayCapWrongRounds($this, 4);
    $this->travel(25)->hours();

    dayCapChallenge()->set('data.multiFactor.app.code', accountsTotp($this->person, $this->secret))->call('authenticate');
    $this->assertAuthenticatedAs($this->person, 'web');
});

it('emails the holder at the fifth wrong code, once a day, naming no device', function () {
    $login = dayCapChallenge();
    foreach (range(1, 4) as $try) {
        $login->set('data.multiFactor.app.code', '000000')->call('authenticate');
    }
    expect(dayCapWarnings())->toBe(0);

    $login->set('data.multiFactor.app.code', '000000')->call('authenticate');
    expect(dayCapWarnings())->toBe(1);

    $this->travel(16)->minutes();
    dayCapWrongRounds($this, 1);
    expect(dayCapWarnings())->toBe(1);

    $mail = new SecurityChangeMail(SecurityChangeMail::TWO_STEP_GUESSED, '', 'https://app.example.test/app/settings/security');
    expect($mail->render())->toContain('then typed 5 wrong codes from your authenticator app')->toContain('After 20 wrong codes')
        ->and($mail->envelope()->subject)->toContain('Wrong two-step codes were typed');
    // In Urdu too (the number in its own direction, as the translator puts every value in a right-to-left line).
    expect($mail->locale('ur')->render())->toContain("آتھنٹیکیٹر ایپ کے \u{2068}5\u{2069} غلط کوڈ");
});

it('never counts a code typed in one account\'s challenge for another account named in the form', function () {
    $other = Fx::user(['email' => 'day-cap-other@example.test', 'password' => 'another-good-password-7']);
    accountsEnrolTotp($other);
    $login = Livewire::test(Login::class)->fillForm(['email' => 'day-cap-other@example.test', 'password' => 'another-good-password-7'])->call('authenticate');

    foreach (range(1, TwoStepGuesses::EMAIL_AT) as $try) {
        $login->set('data.email', 'day-cap@example.test')->set('data.multiFactor.app.code', '000000')->call('authenticate');
    }

    expect(dayCapWarnings())->toBe(0)
        ->and(app(TwoStepGuesses::class)->pausedFor($this->person))->toBe(0);
    // Those were wrong passwords for the address typed: its 15-minute lock, as for anyone's wrong passwords, then no pause.
    $this->travel(16)->minutes();
    dayCapChallenge()->set('data.multiFactor.app.code', accountsTotp($this->person, $this->secret))->call('authenticate');
    $this->assertAuthenticatedAs($this->person, 'web');
});

it('counts a wrong code after an email code too', function () {
    $page = Livewire::test(Login::class)->fillForm(['email' => 'day-cap@example.test'])->call('authenticate')->call('emailCode');
    $page->fillForm(['code' => dayCapEmailCode()])->call('authenticate')->assertSet('step', Login::STEP_OTP);
    foreach (range(1, TwoStepGuesses::EMAIL_AT) as $try) {
        $page->fillForm(['otp' => '000000'])->call('authenticate');
    }

    expect(dayCapWarnings())->toBe(1);
});

it('counts the apps\' wrong codes, stops their password leading to the code, and keeps their email code way', function () {
    foreach (range(1, TwoStepGuesses::DAILY_MAX - 1) as $try) {
        app(TwoStepGuesses::class)->wrong($this->person);
    }
    $body = ['email' => 'day-cap@example.test', 'password' => 'a-good-password-42', 'name' => 'Phone', 'platform' => 'android'];

    $this->postJson('/api/auth/password', $body + ['otp' => '000000'])->assertStatus(422)->assertJsonPath('code', 'invalid_otp');
    $this->postJson('/api/auth/password', $body + ['otp' => accountsTotp($this->person, $this->secret)])
        ->assertStatus(429)->assertJsonPath('code', 'too_many_attempts')->assertHeader('Retry-After');

    $this->postJson('/api/auth/code', ['email' => 'day-cap@example.test']);
    $this->postJson('/api/auth/code/verify', ['email' => 'day-cap@example.test', 'code' => dayCapEmailCode(), 'otp' => accountsTotp($this->person, $this->secret),
        'name' => 'Phone', 'platform' => 'android'])->assertSuccessful()->assertJsonStructure(['token']);
});
