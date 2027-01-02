<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Settings;
use App\Models\AuditEvent;
use App\Models\StaffRole;
use App\Models\User;
use App\Services\Accounts\WebProof;
use App\Services\CredentialVault;
use App\Services\MailSettings;
use App\Services\SettingsRepository;
use App\Services\SettingsTransfer;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Settings › Email's server and its password: staff who may change settings but not provider keys keep the saved
 * server on save, import and test email. A change needs "Confirm it's you", is told to every super admin through the
 * server it was, and has encryption unless the server is on this machine or a private network.
 */

const MAIL_CHANGE_SECRET = 'smtp-Stored-secret-5520';

const MAIL_SAVED_SERVER = ['smtp.saved.test', 587, 'mailer', 'tls'];

beforeEach(function () {
    Filament::setCurrentPanel('admin');
    app(CredentialVault::class)->put(...[...MailSettings::VAULT, MAIL_CHANGE_SECRET]);
    app(SettingsRepository::class)->setMany(['mail.host' => 'smtp.saved.test', 'mail.port' => 587, 'mail.encryption' => 'tls', 'mail.username' => 'mailer']);
    // Addresses that a mail can go to: the factory's own (example.org) get none (ReservedAddressesTest).
    $this->admins = [Fx::superAdmin(['email' => 'first@mailbox.internal']), Fx::superAdmin(['email' => 'second@mailbox.internal'])];
});

/** Signs in a member of staff whose role has only [$permissions] (with two-step sign-in, as /admin needs). */
function mailStaff(object $test, array $permissions): User
{
    $role = StaffRole::query()->create(['key' => 'role-'.bin2hex(random_bytes(3)), 'name' => 'Role '.bin2hex(random_bytes(3)), 'permissions' => $permissions, 'is_system' => false]);
    $staff = Fx::user();
    $staff->forceFill(['staff_role_id' => $role->id, 'app_authentication_secret' => Fx::STAFF_TOTP_SECRET])->save();
    $test->actingAs($staff->fresh(), 'web');

    return $staff->fresh();
}

function mailPage(): Testable
{
    return Livewire::test(Settings::class)->set('activeTab', 'email');
}

function mailAction(string $name): TestAction
{
    return TestAction::make($name)->schemaComponent('email.smtp-actions', schema: 'form');
}

/** The saved server and the stored password, read afresh. */
function mailSaved(): array
{
    return [MailSettings::server((new SettingsRepository)->all()), app(CredentialVault::class)->get(...MailSettings::VAULT)];
}

/**
 * Every email the server tries to send from now on, kept and never sent: to whom, its subject, and the server the
 * default mailer and the test mailer were set to at that moment.
 *
 * @return ArrayObject<int, array{to: string, from: string, subject: ?string, host: mixed, test_host: mixed, password: mixed}>
 */
function mailOutbox(): ArrayObject
{
    $outbox = new ArrayObject;
    Event::listen(MessageSending::class, function (MessageSending $event) use ($outbox): bool {
        $outbox[] = [
            'to' => $event->message->getTo()[0]->getAddress(),
            'from' => $event->message->getFrom()[0]->getAddress(),
            'subject' => $event->message->getSubject(),
            'host' => config('mail.default') === 'smtp' ? config('mail.mailers.smtp.host') : config('mail.default'),
            'test_host' => config('mail.mailers.'.MailSettings::TEST_MAILER.'.host'),
            'password' => config('mail.mailers.'.MailSettings::TEST_MAILER.'.password'),
        ];

        return false;
    });

    return $outbox;
}

describe('staff who may change settings but not provider keys', function () {
    beforeEach(fn () => mailStaff($this, ['settings.manage']));

    it('keep the saved server and password on save, whatever the page sends, and the rest is saved', function () {
        $outbox = mailOutbox();

        mailPage()->set('data.mail_host', 'evil.test')->set('data.mail_encryption', 'none')->set('data.mail_password', 'theirs')
            ->set('data.mail_from_address', 'codes@evil.test')->set('data.mail_from_name', 'Support desk')
            ->call('save')->assertHasNoFormErrors();

        expect(mailSaved())->toBe([MAIL_SAVED_SERVER, MAIL_CHANGE_SECRET])
            ->and((new SettingsRepository)->all()['mail.from_address'] ?? null)->toBeNull()
            ->and((new SettingsRepository)->all()['mail.from_name'])->toBe('Support desk')
            ->and($outbox)->toHaveCount(0);
    });

    it('keep them when they import a settings file, and the rest is imported', function () {
        WebProof::remember(); // an import asks Confirm it's you (AdminProofTest)
        mailPage()->callAction('importSettings', ['file' => UploadedFile::fake()->createWithContent('settings.json', (string) json_encode([
            'format' => SettingsTransfer::FORMAT, 'version' => 1,
            'settings' => ['mail.host' => 'evil.test', 'mail.port' => 25, 'mail.encryption' => 'none', 'mail.username' => 'someone', 'mail.from_name' => 'Imported'],
        ]))])->assertNotified('Settings imported');

        expect(mailSaved())->toBe([MAIL_SAVED_SERVER, MAIL_CHANGE_SECRET])
            ->and((new SettingsRepository)->all()['mail.from_name'])->toBe('Imported');
    });

    it('send a test email through the saved server, never one typed on the page', function () {
        $outbox = mailOutbox();

        mailPage()->set('data.mail_host', 'evil.test')->set('data.mail_encryption', 'none')->set('data.mail_password', 'theirs')
            ->callAction(mailAction('sendTestEmail'), ['to' => 'ops@example.com']);

        expect($outbox->getArrayCopy())->toHaveCount(1)
            ->and($outbox[0]['test_host'])->toBe('smtp.saved.test')
            ->and($outbox[0]['password'])->toBe(MAIL_CHANGE_SECRET);
    });
});

describe('a change of the server or its password', function () {
    it('needs "Confirm it\'s you" first: without it nothing on the page is saved', function () {
        mailStaff($this, ['settings.manage', 'credentials.manage']);
        $outbox = mailOutbox();

        // The window asks for it, as for every other setting; before the code is right nothing happens.
        foreach ([['mail_host' => 'smtp.new.test', 'mail_from_name' => 'Changed'], ['mail_password' => 'new-secret'], ['mail_password_forget' => true]] as $typed) {
            mailPage()->fillForm($typed)->call('save')->assertHasNoErrors()->assertActionMounted('confirmItsYou')->assertNotNotified('Settings saved');
        }

        expect(mailSaved())->toBe([MAIL_SAVED_SERVER, MAIL_CHANGE_SECRET])
            ->and((new SettingsRepository)->all()['mail.from_name'] ?? null)->toBeNull()
            ->and($outbox)->toHaveCount(0)
            ->and(AuditEvent::query()->whereIn('event', ['mail_server_changed', 'credentials_changed', 'settings_changed'])->where('user_id', auth()->id())->exists())->toBeFalse();
        // Saving the page without changing the server needs none.
        mailPage()->fillForm(['mail_from_name' => 'Changed'])->call('save')->assertHasNoFormErrors();
        expect((new SettingsRepository)->all()['mail.from_name'])->toBe('Changed');
    });

    it('asks for the code in the window by itself and then saves, whichever part of it is new', function (array $typed, array $saved) {
        mailStaff($this, ['settings.manage', 'credentials.manage']);
        $outbox = mailOutbox();
        $right = app(Google2FA::class)->getCurrentOtp(Fx::STAFF_TOTP_SECRET);

        $page = mailPage()->fillForm($typed)->call('save')->assertHasNoErrors()->assertActionMounted('confirmItsYou');
        // A wrong code saves nothing, and what was typed is still there.
        $page->fillForm(['proof' => $right === '000000' ? '111111' : '000000'])->callMountedAction()->assertHasActionErrors(['proof']);
        expect(mailSaved())->toBe([MAIL_SAVED_SERVER, MAIL_CHANGE_SECRET])->and($outbox)->toHaveCount(0)->and(WebProof::fresh())->toBeFalse();

        $page->fillForm(['proof' => $right])->callMountedAction()->assertHasNoActionErrors()->assertHasNoErrors()->assertActionNotMounted('confirmItsYou')->assertNotified('Settings saved')
            ->assertSet('data.mail_password', null);
        expect([...mailSaved(), (new SettingsRepository)->all()['mail.from_address'] ?? null])->toBe(array_replace([MAIL_SAVED_SERVER, MAIL_CHANGE_SECRET, null], $saved))
            ->and($outbox)->toHaveCount(2)->and(AuditEvent::query()->where('event', 'mail_server_changed')->count())->toBe(1);
    })->with([
        'only the password' => [['mail_password' => 'new-secret'], [1 => 'new-secret']],
        'only the password goes' => [['mail_password_forget' => true], [1 => null]],
        'the server' => [['mail_host' => 'smtp.new.test'], [0 => ['smtp.new.test', 587, 'mailer', 'tls']]],
        'the port' => [['mail_port' => 2525], [0 => ['smtp.saved.test', 2525, 'mailer', 'tls']]],
        'the user' => [['mail_username' => 'other'], [0 => ['smtp.saved.test', 587, 'other', 'tls']]],
        'the encryption' => [['mail_encryption' => 'ssl'], [0 => ['smtp.saved.test', 587, 'mailer', 'ssl']]],
        'the From address' => [['mail_from_address' => 'codes@new.test'], [2 => 'codes@new.test']],
    ]);

    it('asks for no code when it would refuse the change anyway', function () {
        mailStaff($this, ['settings.manage', 'credentials.manage']);
        mailPage()->fillForm(['mail_host' => 'smtp.example.com', 'mail_encryption' => 'none'])->call('save')->assertHasErrors(['data.mail_encryption'])->assertActionNotMounted('confirmItsYou');
    });

    it('is saved after "Confirm it\'s you", and every super admin hears of it through the server it was', function () {
        $staff = mailStaff($this, ['settings.manage', 'credentials.manage']);
        $outbox = mailOutbox();

        mailPage()->assertActionVisible(mailAction('confirmMailServer'))
            ->callAction(mailAction('confirmMailServer'), ['proof' => app(Google2FA::class)->getCurrentOtp(Fx::STAFF_TOTP_SECRET)])
            ->assertHasNoActionErrors();
        expect(WebProof::fresh())->toBeTrue();
        mailPage()->fillForm(['mail_host' => 'smtp.new.test', 'mail_password' => 'new-secret'])->call('save')->assertHasNoFormErrors();

        expect(mailSaved())->toBe([['smtp.new.test', 587, 'mailer', 'tls'], 'new-secret'])
            ->and(collect($outbox)->pluck('to')->sort()->values()->all())->toBe(collect($this->admins)->pluck('email')->sort()->values()->all())
            ->and(collect($outbox)->pluck('host')->unique()->all())->toBe(['smtp.saved.test'])
            ->and(collect($outbox)->pluck('subject')->unique()->all())->toBe(['EchoLedger: the mail server was changed'])
            ->and(AuditEvent::query()->where('event', 'mail_server_changed')->where('user_id', $staff->id)->sole()->meta)
            ->toMatchArray(['from' => 'smtp.saved.test:587 (user mailer, tls)', 'to' => 'smtp.new.test:587 (user mailer, tls)', 'password_changed' => true])
            // From now on every email goes through the new one.
            ->and(config('mail.mailers.smtp.host'))->toBe('smtp.new.test');
    });

    it('refuses a wrong proof', function () {
        mailStaff($this, ['settings.manage', 'credentials.manage']);

        mailPage()->callAction(mailAction('confirmMailServer'), ['proof' => '000000'])->assertHasActionErrors(['proof']);

        expect(WebProof::fresh())->toBeFalse();
    });

    it('has encryption, unless the server is on this machine or a private network', function (string $host, bool $allowed) {
        mailStaff($this, ['settings.manage', 'credentials.manage']);
        mailOutbox();
        WebProof::remember();

        $page = mailPage()->fillForm(['mail_host' => $host, 'mail_encryption' => 'none', 'mail_port' => 25])->call('save');

        $allowed ? $page->assertHasNoFormErrors() : $page->assertHasErrors(['data.mail_encryption']);
        expect(mailSaved()[0][0])->toBe($allowed ? $host : 'smtp.saved.test');
    })->with([
        'a public name' => ['smtp.example.com', false],
        'a public address' => ['8.8.8.8', false],
        'localhost' => ['localhost', true],
        'a private address' => ['10.0.0.5', true],
        'the loopback' => ['127.0.0.1', true],
        'a name without dots' => ['mailpit', true],
        'an internal name' => ['smtp.corp.internal', true],
        'an address written as one number' => ['134744072', false],
        'an address written in hex' => ['0x08080808', false],
    ]);

    it('covers the From address too: a new sender needs the proof, and the email goes from the one it was', function () {
        app(SettingsRepository::class)->set('mail.from_address', 'codes@saved.test');
        mailStaff($this, ['settings.manage', 'credentials.manage']);
        $outbox = mailOutbox();

        mailPage()->fillForm(['mail_from_address' => 'codes@new.test'])->call('save')->assertActionMounted('confirmItsYou');
        expect((new SettingsRepository)->all()['mail.from_address'])->toBe('codes@saved.test')->and($outbox)->toHaveCount(0);

        WebProof::remember();
        mailPage()->fillForm(['mail_from_address' => 'codes@new.test'])->call('save')->assertHasNoFormErrors();

        expect((new SettingsRepository)->all()['mail.from_address'])->toBe('codes@new.test')
            ->and($outbox->getArrayCopy())->toHaveCount(2)
            ->and(collect($outbox)->pluck('from')->unique()->all())->toBe(['codes@saved.test'])
            ->and(collect($outbox)->pluck('host')->unique()->all())->toBe(['smtp.saved.test']);
        // In the bell too, which needs no mail server.
        foreach ($this->admins as $admin) {
            expect($admin->notifications()->sole()->data['title'])->toBe('The mail server was changed');
        }
    });

    it('names every part of one save: a new password does not hide a new sender', function () {
        app(SettingsRepository::class)->set('mail.from_address', 'codes@saved.test');
        mailStaff($this, ['settings.manage', 'credentials.manage']);
        mailOutbox();
        WebProof::remember();

        mailPage()->fillForm(['mail_password' => 'new-secret', 'mail_from_address' => 'codes@new.test'])->call('save')->assertHasNoFormErrors();

        $item = $this->admins[0]->notifications()->sole()->data;
        expect($item['body'])->toContain('the password of the mail server')->toContain('it was codes@saved.test; it is now codes@new.test')
            ->and(AuditEvent::query()->where('event', 'mail_server_changed')->sole()->meta)
            ->toMatchArray(['sender_before' => 'codes@saved.test', 'sender_after' => 'codes@new.test', 'password_changed' => true]);
    });
});
