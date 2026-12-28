<?php

declare(strict_types=1);

use App\Filament\Auth\Login;
use App\Filament\Auth\Register;
use App\Filament\Support\Shell;
use App\Http\Middleware\VisitorLanguage;
use App\Mail\EmailCodeMail;
use App\Models\User;
use App\Services\Accounts\SignUp;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

require_once __DIR__.'/Support/account_helpers.php';

/*
 * A new account's console starts in the language its sign-up page was in (English or Urdu, VisitorLanguage): the person
 * chose it there already, so they need not find Settings › Profile › Language.
 */

beforeEach(function () {
    Mail::fake();
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function signUpLanguageWeb(string $language, string $email): User
{
    App::setLocale($language); // VisitorLanguage, on every request of the sign-up page
    $page = Livewire::test(Register::class)->fillForm(['email' => $email])->call('authenticate')->assertSet('step', Login::STEP_CODE);
    $code = null;
    Mail::assertQueued(EmailCodeMail::class, function (EmailCodeMail $mail) use ($email, &$code): bool {
        $code = $mail->hasTo($email) ? $mail->code : $code;

        return true;
    });
    $page->fillForm(['code' => (string) $code])->call('authenticate')->assertSet('step', Login::STEP_PROFILE)
        ->fillForm(['name' => 'Zara Khan', 'accept_terms' => true, 'adult' => true])->call('authenticate')->assertHasNoFormErrors();

    return User::query()->where('email', $email)->firstOrFail();
}

it('opens the console in the language the sign-up page was in', function (string $language) {
    expect(Shell::preferences(signUpLanguageWeb($language, "new.{$language}@example.test"))['app_language'])->toBe($language);
})->with(['ur', 'en']);

it('does the same for a sign-up through Google, from the language the person picked', function () {
    fakeGoogle('google-new-person', 'new.google@example.test', 'New Person');

    googleSignUp($this->withCookie(VisitorLanguage::COOKIE, 'ur'))->assertRedirect('/app');

    expect(Shell::preferences(User::query()->where('email', 'new.google@example.test')->firstOrFail())['app_language'])->toBe('ur');
});
