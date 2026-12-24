<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Mail\DeletionScheduledMail;
use App\Mail\EmailChangedMail;
use App\Mail\EmailCodeMail;
use App\Mail\InvitationMail;
use App\Mail\LoginAlertMail;
use App\Mail\TranscriptReadyMail;
use App\Models\CaptureSession;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\AccountDeletion;
use App\Services\Accounts\EmailChange;
use App\Services\Accounts\EmailCodes;
use App\Services\Accounts\EmailPreferences;
use App\Services\Accounts\Invitations;
use App\Services\Accounts\LoginAlerts;
use App\Services\Accounts\SignUp;
use App\Services\Library\ReadyNotices;
use App\Services\SettingsRepository;
use Filament\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Emails go out in the language the person chose for the apps and the console (Urdu or English). A mail to the User
 * reads it through HasLocalePreference; a send to a bare address passes it with ->locale(); a queued mail keeps it on
 * the queue. An invitation to an address with no account uses the inviter's language; a sign-up code for a new address
 * is in English. A line Urdu lacks reads in English, and the security emails go out whatever the setting holds.
 */

/** [$user] with [$language] chosen in the console's settings (null: nothing chosen). */
function mailLanguageUser(?string $language, array $attributes = []): User
{
    $user = Fx::user($attributes);
    if ($language !== null) {
        $user->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
    }

    return $user->fresh();
}

/** The emails the array mailer delivered, as they left the server. @return list<SentMessage> */
function mailLanguageDelivered(): array
{
    return app('mail.manager')->mailer()->getSymfonyTransport()->messages()->all();
}

it('reads the language chosen in the console, and English when none or another is chosen', function (mixed $preferences, string $language) {
    $user = Fx::user();
    $user->forceFill(['console_preferences' => $preferences])->save();

    expect($user->fresh())->toBeInstanceOf(HasLocalePreference::class)
        ->and($user->fresh()->preferredLocale())->toBe($language);
})->with([
    'Urdu' => [['shell' => ['app_language' => 'ur']], 'ur'],
    'English' => [['shell' => ['app_language' => 'en']], 'en'],
    'nothing chosen' => [null, 'en'],
    'no shell settings' => [['library' => ['view' => 'grid']], 'en'],
    'a language the server has no words for' => [['shell' => ['app_language' => 'fr']], 'en'],
    'a broken setting' => [['shell' => 'ur'], 'en'],
    'a number' => [['shell' => ['app_language' => 7]], 'en'],
]);

it('writes a mail sent to the User in their language', function () {
    $urdu = mailLanguageUser('ur');
    $english = mailLanguageUser('en');

    Mail::to($urdu)->send(new TranscriptReadyMail('Laptop call', 'https://example.test/app/sessions/1'));
    Mail::to($english)->send(new TranscriptReadyMail('Laptop call', 'https://example.test/app/sessions/1'));

    [$toUrdu, $toEnglish] = mailLanguageDelivered();
    expect($toUrdu->getOriginalMessage()->getSubject())->toBe(__('Transcript ready: :title', ['title' => 'Laptop call'], 'ur'))
        ->not->toBe('Transcript ready: Laptop call')
        ->and($toUrdu->getOriginalMessage()->getHtmlBody())->toMatch('/<html[^>]* dir="rtl"/')
        ->and($toEnglish->getOriginalMessage()->getSubject())->toBe('Transcript ready: Laptop call')
        ->and($toEnglish->getOriginalMessage()->getHtmlBody())->toMatch('/<html[^>]* dir="ltr"/');
});

it('sends the console\'s own notifications to the User in their language', function () {
    Notification::fake();
    $urdu = mailLanguageUser('ur');
    $english = mailLanguageUser(null);

    $urdu->notify(app(VerifyEmail::class));
    $english->notify(app(VerifyEmail::class));

    Notification::assertSentTo($urdu, VerifyEmail::class, fn ($n, $channels, $notifiable, ?string $locale): bool => $locale === 'ur');
    Notification::assertSentTo($english, VerifyEmail::class, fn ($n, $channels, $notifiable, ?string $locale): bool => $locale === 'en');
});

it('passes the person\'s language to the sends that go to an address', function (?string $language, string $expected) {
    Mail::fake();
    $user = mailLanguageUser($language);

    $user->sendEmailVerificationNotification();
    $user->sendPasswordResetNotification('token');
    app(LoginAlerts::class)->browserSignedIn($user, 'Safari on macOS', '203.0.113.9', 'PK');
    app(EmailCodes::class)->send($user->email, null, '203.0.113.9');

    $sent = Mail::queued(Mailable::class);
    expect($sent)->toHaveCount(4)
        ->and($sent->map(fn ($mail): ?string => $mail->locale)->unique()->values()->all())->toBe([$expected]);
})->with([
    'Urdu' => ['ur', 'ur'],
    'English' => ['en', 'en'],
    'nothing chosen' => [null, 'en'],
]);

it('writes an invitation in the invited person\'s language, or the inviter\'s when the address has no account', function () {
    Mail::fake();
    $inviter = mailLanguageUser('ur');
    $workspace = Workspace::query()->findOrFail($inviter->current_workspace_id);
    $english = mailLanguageUser('en', ['email' => 'english@example.test']);

    app(Invitations::class)->invite($workspace, $inviter, 'nobody-yet@example.test', WorkspaceRole::Member);
    app(Invitations::class)->invite($workspace, $inviter, 'english@example.test', WorkspaceRole::Member);
    app(Invitations::class)->tellAdded($workspace, $inviter, $english);

    Mail::assertQueued(InvitationMail::class, fn (InvitationMail $mail): bool => $mail->hasTo('nobody-yet@example.test') && $mail->locale === 'ur');
    Mail::assertQueued(InvitationMail::class, fn (InvitationMail $mail): bool => $mail->hasTo('english@example.test') && $mail->locale === 'en');
    Mail::assertNotQueued(InvitationMail::class, fn (InvitationMail $mail): bool => $mail->hasTo('english@example.test') && $mail->locale !== 'en');
});

it('writes a sign-up code for a new address in English, and an account\'s code in its language', function () {
    Mail::fake();
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    $urdu = mailLanguageUser('ur');

    app(EmailCodes::class)->send('someone-new@example.test', null, '203.0.113.9');
    app(EmailCodes::class)->send($urdu->email, null, '203.0.113.10');

    Mail::assertQueued(EmailCodeMail::class, fn (EmailCodeMail $mail): bool => $mail->hasTo('someone-new@example.test') && $mail->locale === 'en');
    Mail::assertQueued(EmailCodeMail::class, fn (EmailCodeMail $mail): bool => $mail->hasTo($urdu->email) && $mail->locale === 'ur');
});

it('keeps the language on a mail a queued job sends, as it leaves the server', function (string $language) {
    $owner = mailLanguageUser($language);
    EmailPreferences::set($owner, EmailPreferences::TRANSCRIPTION, false);
    $session = CaptureSession::factory()->create(['user_id' => $owner->id, 'title' => 'Laptop call']);
    app(ReadyNotices::class)->ask($owner, $session);

    app(ReadyNotices::class)->deliver($session, true);

    $delivered = mailLanguageDelivered();
    expect($delivered)->toHaveCount(1)
        ->and($delivered[0]->getOriginalMessage()->getSubject())->toBe($language === 'ur' ? __('Transcript ready: :title', ['title' => 'Laptop call'], 'ur') : 'Transcript ready: Laptop call')
        ->and($delivered[0]->getOriginalMessage()->getTextBody())->toContain($language === 'ur' ? __('Open the recording', [], 'ur') : 'Open the recording');
})->with(['Urdu' => 'ur', 'English' => 'en']);

it('writes a line Urdu has no words for in English, and still sends the email', function () {
    $owner = mailLanguageUser('ur');
    $translator = app('translator');
    $translator->load('*', '*', 'ur');
    $loaded = (new ReflectionProperty($translator, 'loaded'))->getValue($translator);
    unset($loaded['*']['*']['ur']['Transcript ready: :title']);
    $translator->setLoaded($loaded);

    Mail::to($owner)->send(new TranscriptReadyMail('Laptop call', 'https://example.test/app/sessions/1'));

    $delivered = mailLanguageDelivered();
    expect($delivered)->toHaveCount(1)
        ->and($delivered[0]->getOriginalMessage()->getSubject())->toBe("Transcript ready: \u{2068}Laptop call\u{2069}")
        ->and($delivered[0]->getOriginalMessage()->getTextBody())->toContain(__('Open the recording', [], 'ur'));
});

it('sends the security emails whatever the language setting holds', function (mixed $preferences, string $language) {
    Mail::fake();
    $user = Fx::user();
    $user->forceFill(['console_preferences' => $preferences])->save();
    $user = $user->fresh();

    app(LoginAlerts::class)->browserSignedIn($user, 'Safari on macOS', '203.0.113.9', 'PK');
    app(EmailChange::class)->tellOldAddress($user, 'before@example.test', byTwoStep: true);
    app(AccountDeletion::class)->schedule($user);

    Mail::assertQueued(LoginAlertMail::class, fn (LoginAlertMail $mail): bool => $mail->hasTo($user->email) && $mail->locale === $language);
    Mail::assertQueued(EmailChangedMail::class, fn (EmailChangedMail $mail): bool => $mail->hasTo('before@example.test') && $mail->locale === $language);
    Mail::assertQueued(DeletionScheduledMail::class, fn (DeletionScheduledMail $mail): bool => $mail->hasTo($user->email) && $mail->locale === $language);
})->with([
    'Urdu' => [['shell' => ['app_language' => 'ur']], 'ur'],
    'nothing chosen' => [null, 'en'],
    'a language the server has no words for' => [['shell' => ['app_language' => 'fr']], 'en'],
    'a broken setting' => [['shell' => 'ur'], 'en'],
]);
