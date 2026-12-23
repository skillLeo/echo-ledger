<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Settings;
use App\Models\StaffRole;
use App\Services\CredentialVault;
use App\Services\MailSettings;
use App\Services\SettingsRepository;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The stored SMTP password belongs to the saved mail server. A test email typed with another server must not carry it
| there: staff who may change settings, but not credentials, could otherwise send the password to a server of their own.
*/

const SEC_SMTP_SECRET = 'smtp-Vault-secret-7319';

it('never sends the stored SMTP password to a server other than the saved one', function () {
    Filament::setCurrentPanel('admin');
    $role = StaffRole::query()->create(['key' => 'settings-only', 'name' => 'Settings only', 'permissions' => ['settings.manage'], 'is_system' => false]);
    $staff = Fx::user();
    $staff->forceFill(['staff_role_id' => $role->id, 'app_authentication_secret' => Fx::STAFF_TOTP_SECRET])->save();
    $this->actingAs($staff->fresh(), 'web');

    app(CredentialVault::class)->put(...[...MailSettings::VAULT, SEC_SMTP_SECRET]);
    foreach (['mail.host' => 'smtp.saved.test', 'mail.port' => 587, 'mail.encryption' => 'tls', 'mail.username' => 'mailer'] as $key => $value) {
        app(SettingsRepository::class)->set($key, $value);
    }

    // What would leave for the mail server, read the moment before sending; nothing is sent.
    $carried = [];
    Event::listen(MessageSending::class, function () use (&$carried): bool {
        $carried[] = config('mail.mailers.'.MailSettings::TEST_MAILER);

        return false;
    });

    Livewire::test(Settings::class)->set('activeTab', 'email')
        ->fillForm(['mail_host' => 'evil.test', 'mail_port' => 25, 'mail_encryption' => 'none', 'mail_username' => 'mailer'])
        ->callAction(TestAction::make('sendTestEmail')->schemaComponent('email.smtp-actions', schema: 'form'), ['to' => 'ops@example.com']);

    // Staff who may not change the server test the saved one: the password goes nowhere else.
    expect($carried)->toHaveCount(1)
        ->and(collect($carried)->filter(fn (array $c): bool => $c['password'] === SEC_SMTP_SECRET)->pluck('host')->unique()->all())->toBe(['smtp.saved.test'])
        ->and(collect($carried)->pluck('host')->all())->not->toContain('evil.test');
});

/**
 * The password a test email with these form values would carry, sent by a super admin with the saved server set up.
 *
 * @param  array<string, mixed>  $form
 */
function secSmtpCarried(object $test, array $form): mixed
{
    Filament::setCurrentPanel('admin');
    $test->actingAs(Fx::superAdmin(), 'web');
    app(CredentialVault::class)->put(...[...MailSettings::VAULT, SEC_SMTP_SECRET]);
    foreach (['mail.host' => 'smtp.saved.test', 'mail.port' => 587, 'mail.encryption' => 'tls', 'mail.username' => 'mailer'] as $key => $value) {
        app(SettingsRepository::class)->set($key, $value);
    }
    $carried = [];
    Event::listen(MessageSending::class, function () use (&$carried): bool {
        $carried[] = config('mail.mailers.'.MailSettings::TEST_MAILER.'.password');

        return false;
    });
    Livewire::test(Settings::class)->set('activeTab', 'email')
        ->fillForm(['mail_host' => 'smtp.saved.test', 'mail_port' => 587, 'mail_encryption' => 'tls', 'mail_username' => 'mailer', ...$form])
        ->callAction(TestAction::make('sendTestEmail')->schemaComponent('email.smtp-actions', schema: 'form'), ['to' => 'ops@example.com']);
    expect($carried)->toHaveCount(1);

    return $carried[0];
}

it('sends the stored password with the saved server only, never in plain text, and a typed one where it is typed', function (array $form, ?string $password) {
    expect(secSmtpCarried($this, $form))->toBe($password);
})->with([
    'the saved server' => [[], SEC_SMTP_SECRET],
    'the saved server, host in capitals' => [['mail_host' => 'SMTP.Saved.test'], SEC_SMTP_SECRET],
    'another host' => [['mail_host' => 'evil.test'], null],
    'another port' => [['mail_port' => 2525], null],
    'another user' => [['mail_username' => 'someone'], null],
    'no encryption, on a private network' => [['mail_host' => '10.0.0.5', 'mail_encryption' => 'none'], null],
    'a typed password to another host' => [['mail_host' => 'new.example.com', 'mail_password' => 'typed-secret'], 'typed-secret'],
]);

it('sends no test email without encryption to a server outside a private network', function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs(Fx::superAdmin(), 'web');
    app(CredentialVault::class)->put(...[...MailSettings::VAULT, SEC_SMTP_SECRET]);
    $sent = 0;
    Event::listen(MessageSending::class, function () use (&$sent): bool {
        $sent++;

        return false;
    });

    Livewire::test(Settings::class)->set('activeTab', 'email')
        ->fillForm(['mail_host' => 'smtp.example.com', 'mail_port' => 25, 'mail_encryption' => 'none', 'mail_password' => 'typed-secret'])
        ->callAction(TestAction::make('sendTestEmail')->schemaComponent('email.smtp-actions', schema: 'form'), ['to' => 'ops@example.com'])
        ->assertNotified('Without encryption only for a server on this machine or a private network: localhost, a private IP address such as 10.0.0.5, or a name without dots.');

    expect($sent)->toBe(0);
});
