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

    expect(collect($carried)->pluck('password')->filter()->all())->not->toContain(SEC_SMTP_SECRET);
});
