<?php

declare(strict_types=1);

use App\Filament\Auth\AppAuthentication;
use App\Filament\Auth\EditProfile;
use App\Mail\EmailCodeMail;
use App\Mail\SecurityChangeMail;
use App\Models\AuditEvent;
use App\Models\Passkey;
use App\Models\User;
use App\Services\Accounts\WebProof;
use Filament\Auth\Pages\PasswordReset\ResetPassword;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Support\SoftAuthenticator;

require_once __DIR__.'/Support/account_helpers.php';

uses(AdminTestHelpers::class);

/*
| QA-H03: in the console, anyone at a signed-in browser could add their own passkey or unlink Google with no proof, and
| "Forgot password?" kept every passkey, so an intruder stayed in after the owner took the account back. Now both ask
| for the password (or a two-step code, or an email code for an account with neither), as the apps do, and a password
| reset removes the passkeys, staff's too, and says so by email.
*/

beforeEach(fn () => Mail::fake());

function securityPage(): Testable
{
    return Livewire::test(EditProfile::class, ['subpage' => 'security']);
}

function passkeyRow(User $user, string $name): Passkey
{
    return Passkey::query()->create(['user_id' => $user->id, 'name' => $name, 'credential_id' => SoftAuthenticator::b64(random_bytes(16)), 'credential' => '{}']);
}

describe('adding a passkey', function () {
    it('gives no passkey options before the person confirms it is them', function () {
        $user = User::factory()->create(['password' => 'a-long-password-1']);
        $this->actingAs($user->fresh(), 'web');

        expect(securityPage()->instance()->passkeyOptions())->toBe('')
            ->and(session()->has('passkeys.register'))->toBeFalse();
    });

    it('asks for the password, refuses a wrong one, then adds the passkey and emails the owner', function () {
        $user = User::factory()->create(['password' => 'a-long-password-1']);
        $this->actingAs($user->fresh(), 'web');
        $page = securityPage();

        $page->callAction('confirmIdentity', ['proof' => 'not-my-password'])->assertHasActionErrors(['proof']);
        expect($page->instance()->passkeyOptions())->toBe('');

        $page->setActionData(['proof' => 'a-long-password-1'])->callMountedAction()->assertHasNoActionErrors()->assertDispatched('el-proof-confirmed');
        $options = json_decode((string) $page->instance()->passkeyOptions(), true);
        $page->call('savePasskey', (new SoftAuthenticator)->create($options), 'Work laptop')->assertNotified('Passkey added');

        expect(Passkey::query()->where('user_id', $user->id)->count())->toBe(1);
        Mail::assertQueued(SecurityChangeMail::class, fn (SecurityChangeMail $m): bool => $m->hasTo($user->email)
            && $m->change === SecurityChangeMail::PASSKEY_ADDED && $m->passkey === 'Work laptop' && $m->web);
    });

    it('with two-step on, takes only an authenticator or recovery code', function () {
        $user = User::factory()->create(['password' => 'a-long-password-1']);
        [, $recovery] = accountsEnrolTotp($user);
        $this->actingAs($user->fresh(), 'web');
        $page = securityPage();

        $page->callAction('confirmIdentity', ['proof' => 'a-long-password-1'])->assertHasActionErrors(['proof']);
        $page->setActionData(['proof' => $recovery[0]])->callMountedAction()->assertHasNoActionErrors();

        expect($page->instance()->passkeyOptions())->not->toBe('');
    });

    it('asks again after 10 minutes', function () {
        $user = User::factory()->create(['password' => 'a-long-password-1']);
        $this->actingAs($user->fresh(), 'web');
        $page = securityPage()->callAction('confirmIdentity', ['proof' => 'a-long-password-1']);

        $this->travel(11)->minutes();
        expect($page->instance()->passkeyOptions())->toBe('');
    });

    it('sends a code by email to an account with no password and no two-step, and takes it', function () {
        $user = User::factory()->create(['google_id' => 'google-sub-1']);
        $user->forceFill(['has_password' => false])->save();
        $this->actingAs($user->fresh(), 'web');
        $page = securityPage();

        // Opening "Confirm it's you" sends the code.
        $page->mountAction('confirmIdentity');
        $code = null;
        Mail::assertQueued(EmailCodeMail::class, function (EmailCodeMail $mail) use (&$code, $user): bool {
            $code = $mail->code;

            return $mail->hasTo($user->email);
        });
        $page->setActionData(['proof' => '000000'])->callMountedAction()->assertHasActionErrors(['proof']);
        $page->setActionData(['proof' => $code])->callMountedAction()->assertHasNoActionErrors();

        expect($page->instance()->passkeyOptions())->not->toBe('');
    });

    it('locks after 5 wrong tries, as sign-in does', function () {
        $user = User::factory()->create(['password' => 'a-long-password-1']);
        $this->actingAs($user->fresh(), 'web');
        $page = securityPage()->mountAction('confirmIdentity');
        foreach (range(1, 5) as $_) {
            $page->setActionData(['proof' => 'wrong-password'])->callMountedAction()->assertHasActionErrors(['proof']);
        }

        $page->setActionData(['proof' => 'a-long-password-1'])->callMountedAction()->assertHasActionErrors(['proof' => 'Too many failed sign-ins. Try again later.']);
        expect($page->instance()->passkeyOptions())->toBe('');
    });
});

describe('the proof itself', function () {
    it('saves no passkey without a fresh proof, even with options asked for earlier', function () {
        $user = User::factory()->create(['password' => 'a-long-password-1']);
        $this->actingAs($user->fresh(), 'web');
        $page = securityPage()->mountAction('confirmIdentity')->setActionData(['proof' => 'a-long-password-1'])->callMountedAction();
        $options = json_decode((string) $page->instance()->passkeyOptions(), true);

        $this->travel(11)->minutes();
        $page->call('savePasskey', (new SoftAuthenticator)->create($options), 'Late key')->assertNotified("Couldn't add that passkey");
        expect(Passkey::query()->count())->toBe(0);
    });

    it('counts only for the account that gave it, never for another signed in later in the same session', function () {
        $first = User::factory()->create(['password' => 'a-long-password-1']);
        $this->actingAs($first->fresh(), 'web');
        securityPage()->mountAction('confirmIdentity')->setActionData(['proof' => 'a-long-password-1'])->callMountedAction();
        expect(WebProof::fresh())->toBeTrue();

        $this->actingAs(User::factory()->create()->fresh(), 'web');
        expect(WebProof::fresh())->toBeFalse()
            ->and(securityPage()->instance()->passkeyOptions())->toBe('');
    });

    it('leaves the passkey to a second tap on Add after the proof (a browser asks for a passkey only on a tap)', function () {
        $this->actingAs(User::factory()->create(['password' => 'a-long-password-1'])->fresh(), 'web');
        $html = securityPage()->html();

        expect($html)->toContain('Confirmed. Tap Add to make the passkey.')
            ->not->toMatch('/el-proof-confirmed[^"]*="[^"]*add\(\)/');
    });

    it('is asked before two-step sign-in is set up', function () {
        $user = User::factory()->create(['password' => 'a-long-password-1']);
        $this->actingAs($user->fresh(), 'web');

        securityPage()->call('setUpTwoStep')->assertActionMounted('confirmIdentity')
            ->setActionData(['proof' => 'wrong-password'])->callMountedAction()->assertHasActionErrors(['proof']);
        // The set-up itself refuses to open without it.
        securityPage()->mountAction('setUpAppAuthentication')->assertActionNotMounted('setUpAppAuthentication');

        securityPage()->call('setUpTwoStep')->setActionData(['proof' => 'a-long-password-1'])->callMountedAction()
            ->assertHasNoActionErrors()->assertActionMounted('setUpAppAuthentication');
    });
});

describe('choosing a first password', function () {
    it('asks an account with no password for a code by email first', function () {
        $user = User::factory()->create(['google_id' => 'google-sub-9']);
        $user->forceFill(['has_password' => false])->save();
        $this->actingAs($user->fresh(), 'web');
        $page = securityPage()->mountAction('changePassword');
        $code = null;
        Mail::assertQueued(EmailCodeMail::class, function (EmailCodeMail $mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });

        $page->setActionData(['password' => 'a-brand-new-pass-1', 'passwordConfirmation' => 'a-brand-new-pass-1', 'proof' => '000000'])
            ->callMountedAction()->assertHasActionErrors(['proof']);
        expect($user->fresh()->has_password)->toBeFalse();

        $page->setActionData(['password' => 'a-brand-new-pass-1', 'passwordConfirmation' => 'a-brand-new-pass-1', 'proof' => $code])
            ->callMountedAction()->assertHasNoActionErrors()->assertNotified('Password saved');
        expect($user->fresh()->has_password)->toBeTrue();
    });
});

describe('the follow-up review', function () {
    it('sets up two-step sign-in on an account with no password, with no password field after the proof', function () {
        $user = User::factory()->create(['google_id' => 'google-sub-5']);
        $user->forceFill(['has_password' => false])->save();
        $this->actingAs($user->fresh(), 'web');
        $page = securityPage()->call('setUpTwoStep')->assertActionMounted('confirmIdentity');
        $code = '';
        Mail::assertQueued(EmailCodeMail::class, function (EmailCodeMail $mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });
        $page->setActionData(['proof' => $code])->callMountedAction()->assertActionMounted('setUpAppAuthentication');
        $secret = decrypt($page->instance()->mountedActions[0]['arguments']['encrypted'])['secret'];

        $page->setActionData(['code' => accountsTotp($user->fresh(), $secret)])->callMountedAction()->assertHasNoActionErrors();
        expect($user->fresh()->hasTwoFactor())->toBeTrue();
    });

    it('keeps the emailed code when only the new password is wrong, so it can be used again', function () {
        $user = User::factory()->create(['google_id' => 'google-sub-6']);
        $user->forceFill(['has_password' => false])->save();
        $this->actingAs($user->fresh(), 'web');
        $page = securityPage()->mountAction('changePassword');
        $code = '';
        Mail::assertQueued(EmailCodeMail::class, function (EmailCodeMail $mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });

        $page->setActionData(['password' => 'a-brand-new-pass-1', 'passwordConfirmation' => 'not-the-same-pass-1', 'proof' => $code])
            ->callMountedAction()->assertHasActionErrors(['password'])->assertHasNoActionErrors(['proof']);
        $page->setActionData(['password' => 'a-brand-new-pass-1', 'passwordConfirmation' => 'a-brand-new-pass-1', 'proof' => $code])
            ->callMountedAction()->assertHasNoActionErrors();
        expect($user->fresh()->has_password)->toBeTrue();
    });

    it('emails the account holder when the password is set or changed on the website', function () {
        $user = User::factory()->create(['password' => 'a-long-password-1']);
        $this->actingAs($user->fresh(), 'web');

        securityPage()->callAction('changePassword', ['currentPassword' => 'a-long-password-1', 'password' => 'another-long-pass-2', 'passwordConfirmation' => 'another-long-pass-2'])
            ->assertHasNoActionErrors();
        Mail::assertQueued(SecurityChangeMail::class, fn (SecurityChangeMail $m): bool => $m->hasTo($user->email)
            && $m->change === SecurityChangeMail::PASSWORD_CHANGED && $m->web);
    });

    it('will not unlink Google when it is the only way to sign in, and sends no code for it', function () {
        $user = User::factory()->create(['google_id' => 'google-sub-7']);
        $user->forceFill(['has_password' => false])->save();
        $this->actingAs($user->fresh(), 'web');

        securityPage()->mountAction('unlinkGoogle')->assertActionNotMounted('unlinkGoogle')
            ->assertNotified('Google is your only way to sign in');
        Mail::assertNotQueued(EmailCodeMail::class);
        expect($user->fresh()->google_id)->toBe('google-sub-7');
    });

    it('checks again when Unlink is pressed: a passkey removed while the dialog was open keeps Google', function () {
        $user = User::factory()->create(['google_id' => 'google-sub-9']);
        $user->forceFill(['has_password' => false])->save();
        $key = passkeyRow($user, 'Phone');
        $this->actingAs($user->fresh(), 'web');
        $page = securityPage()->mountAction('unlinkGoogle')->assertActionMounted('unlinkGoogle');
        $code = '';
        Mail::assertQueued(EmailCodeMail::class, function (EmailCodeMail $mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });

        $key->delete();
        $page->setActionData(['proof' => $code])->callMountedAction()->assertNotified('Google is your only way to sign in');
        expect($user->fresh()->google_id)->toBe('google-sub-9');
    });

    it('says what signs you in after Unlink, with no hint that contradicts it', function () {
        $user = User::factory()->create(['password' => 'a-long-password-1', 'google_id' => 'google-sub-8']);
        $this->actingAs($user->fresh(), 'web');

        $page = securityPage()->mountAction('unlinkGoogle')->assertActionMounted('unlinkGoogle');
        expect((string) $page->instance()->getMountedAction()->getModalDescription())
            ->toBe('Google will no longer sign you in. You sign in with your password or a passkey.');
    });

    it('will not remove the last passkey when it is the only way to sign in', function () {
        $user = User::factory()->create();
        $user->forceFill(['has_password' => false])->save();
        $only = passkeyRow($user, 'Only key');
        $this->actingAs($user->fresh(), 'web');

        securityPage()->call('removePasskey', $only->id)->assertNotified('This passkey is your only way to sign in');
        expect(Passkey::query()->whereKey($only->id)->exists())->toBeTrue();

        // With a recent "Confirm it's you" (removing a passkey asks for one since the pre-launch audit, below).
        $second = passkeyRow($user, 'Second key');
        WebProof::remember();
        securityPage()->call('removePasskey', $second->id)->assertNotified('Passkey removed');
    });
});

/*
| The pre-launch audit (S2): removing a passkey in the console asked for nothing and told nobody. Now it takes the same
| proof as adding one (10 minutes in this browser), in the Remove dialog itself, and emails the account holder.
*/
describe('removing a passkey', function () {
    it('asks for the password in the dialog without a recent proof, refuses a wrong one, then removes it and emails the owner', function () {
        $user = User::factory()->create(['password' => 'a-long-password-1']);
        $key = passkeyRow($user, 'Old phone');
        $this->actingAs($user->fresh(), 'web');

        // The page's own call, without a recent proof, opens the dialog instead of removing it.
        $page = securityPage()->call('removePasskey', $key->id)->assertActionMounted('removePasskey');
        expect(Passkey::query()->whereKey($key->id)->exists())->toBeTrue()
            ->and((string) $page->instance()->getMountedAction()->getModalDescription())->toBe('It will no longer sign you in. To remove it, enter your password.');

        $page->setActionData(['proof' => ''])->callMountedAction()->assertHasActionErrors(['proof' => 'required']);
        $page->setActionData(['proof' => 'not-my-password'])->callMountedAction()->assertHasActionErrors(['proof' => 'That password is wrong.']);
        expect(Passkey::query()->whereKey($key->id)->exists())->toBeTrue();
        Mail::assertNotQueued(SecurityChangeMail::class);

        $page->setActionData(['proof' => 'a-long-password-1'])->callMountedAction()->assertHasNoActionErrors()->assertNotified('Passkey removed');
        expect(Passkey::query()->whereKey($key->id)->exists())->toBeFalse()
            ->and(AuditEvent::query()->where('event', 'passkey_removed')->where('user_id', $user->id)->exists())->toBeTrue();
        Mail::assertQueued(SecurityChangeMail::class, fn (SecurityChangeMail $m): bool => $m->hasTo($user->email)
            && $m->change === SecurityChangeMail::PASSKEY_REMOVED && $m->passkey === 'Old phone' && $m->web);
    });

    it('removes with no field within 10 minutes of a proof, and asks again after them', function () {
        $user = User::factory()->create(['password' => 'a-long-password-1']);
        [$first, $second] = [passkeyRow($user, 'Laptop'), passkeyRow($user, 'Tablet')];
        $this->actingAs($user->fresh(), 'web');
        WebProof::remember();

        $page = securityPage()->mountAction('removePasskey', ['passkey' => $first->id])->assertActionMounted('removePasskey');
        expect((string) $page->instance()->getMountedAction()->getModalDescription())->toBe('It will no longer sign you in.');
        $page->callMountedAction()->assertHasNoActionErrors()->assertNotified('Passkey removed');
        expect(Passkey::query()->whereKey($first->id)->exists())->toBeFalse();
        Mail::assertQueued(SecurityChangeMail::class, fn (SecurityChangeMail $m): bool => $m->change === SecurityChangeMail::PASSKEY_REMOVED && $m->passkey === 'Laptop');

        $this->travel(11)->minutes();
        securityPage()->callAction('removePasskey', [], ['passkey' => $second->id])->assertHasActionErrors(['proof' => 'required']);
        expect(Passkey::query()->whereKey($second->id)->exists())->toBeTrue();
    });

    it('takes an authenticator code with two-step on, and an emailed code from an account with neither', function () {
        $user = User::factory()->create(['password' => 'a-long-password-1']);
        [, $recovery] = accountsEnrolTotp($user);
        $key = passkeyRow($user, 'Phone');
        $this->actingAs($user->fresh(), 'web');
        $page = securityPage()->mountAction('removePasskey', ['passkey' => $key->id]);
        expect((string) $page->instance()->getMountedAction()->getModalDescription())->toBe('It will no longer sign you in. To remove it, enter a code from your authenticator app.');
        $page->setActionData(['proof' => 'a-long-password-1'])->callMountedAction()->assertHasActionErrors(['proof']);
        $page->setActionData(['proof' => $recovery[0]])->callMountedAction()->assertHasNoActionErrors()->assertNotified('Passkey removed');

        $google = User::factory()->create(['google_id' => 'google-sub-5']);
        $google->forceFill(['has_password' => false])->save();
        $only = passkeyRow($google, 'Work key');
        $this->actingAs($google->fresh(), 'web');
        $page = securityPage()->mountAction('removePasskey', ['passkey' => $only->id]);
        expect((string) $page->instance()->getMountedAction()->getModalDescription())->toBe('It will no longer sign you in. To remove it, enter the code we just emailed you.');
        $code = '';
        Mail::assertQueued(EmailCodeMail::class, function (EmailCodeMail $mail) use (&$code, $google): bool {
            $code = $mail->hasTo($google->email) ? $mail->code : $code;

            return true;
        });
        $page->setActionData(['proof' => $code])->callMountedAction()->assertHasNoActionErrors()->assertNotified('Passkey removed');
        expect(Passkey::query()->whereKey($only->id)->exists())->toBeFalse();
    });

    it('opens no dialog and emails no code for the passkey that is the only way in', function () {
        $user = User::factory()->create();
        $user->forceFill(['has_password' => false])->save();
        $only = passkeyRow($user, 'Only key');
        $this->actingAs($user->fresh(), 'web');

        securityPage()->mountAction('removePasskey', ['passkey' => $only->id])->assertActionNotMounted('removePasskey')
            ->assertNotified('This passkey is your only way to sign in');
        Mail::assertNotQueued(EmailCodeMail::class);
        expect(Passkey::query()->whereKey($only->id)->exists())->toBeTrue();
    });

    it('never removes another account\'s passkey', function () {
        $user = User::factory()->create(['password' => 'a-long-password-1']);
        $theirs = passkeyRow(User::factory()->create(), 'Their key');
        $this->actingAs($user->fresh(), 'web');
        WebProof::remember();

        securityPage()->call('removePasskey', $theirs->id)->assertNotNotified('Passkey removed');
        expect(Passkey::query()->whereKey($theirs->id)->exists())->toBeTrue();
        Mail::assertNotQueued(SecurityChangeMail::class);
    });
});

describe('unlinking Google', function () {
    it('needs the password, then unlinks and emails the owner', function () {
        $user = User::factory()->create(['password' => 'a-long-password-1', 'google_id' => 'google-sub-2']);
        $this->actingAs($user->fresh(), 'web');

        securityPage()->callAction('unlinkGoogle', ['proof' => ''])->assertHasActionErrors(['proof' => 'required']);
        securityPage()->callAction('unlinkGoogle', ['proof' => 'wrong-password'])->assertHasActionErrors(['proof' => 'That password is wrong.']);
        expect($user->fresh()->google_id)->toBe('google-sub-2');

        securityPage()->callAction('unlinkGoogle', ['proof' => 'a-long-password-1'])->assertHasNoActionErrors()->assertNotified('Google unlinked');
        expect($user->fresh()->google_id)->toBeNull();
        Mail::assertQueued(SecurityChangeMail::class, fn (SecurityChangeMail $m): bool => $m->change === SecurityChangeMail::GOOGLE_UNLINKED && $m->web);
    });
});

describe('linking Google', function () {
    it('does not start or finish a link before the person confirms it is them', function () {
        fakeGoogle(id: 'google-sub-new');
        $user = User::factory()->create(['password' => 'a-long-password-1']);
        $this->actingAs($user->fresh(), 'web');

        $this->get('/auth/google/redirect?intent=link')->assertRedirect(EditProfile::settingsUrl('security'));
        // Nor when the browser comes back from Google with a link it never was allowed to start.
        $this->withSession(['google.intent' => 'link'])->get('/auth/google/callback')->assertRedirect(EditProfile::settingsUrl('security'));

        expect($user->fresh()->google_id)->toBeNull();
        Mail::assertNotQueued(SecurityChangeMail::class);
    });

    it('opens Confirm it\'s you from the Google row, then goes to Google', function () {
        fakeGoogle(id: 'google-sub-new');
        $user = User::factory()->create(['password' => 'a-long-password-1']);
        $this->actingAs($user->fresh(), 'web');

        securityPage()->call('linkGoogle')->assertActionMounted('confirmIdentity')
            ->setActionData(['proof' => 'a-long-password-1'])->callMountedAction()->assertHasNoActionErrors()
            ->assertRedirect(route('auth.google.redirect', ['intent' => 'link']));
    });

    it('links after the proof and emails the owner', function () {
        fakeGoogle(id: 'google-sub-new');
        $user = User::factory()->create(['password' => 'a-long-password-1']);
        $this->actingAs($user->fresh(), 'web');
        securityPage()->mountAction('confirmIdentity', ['then' => 'google'])->setActionData(['proof' => 'a-long-password-1'])->callMountedAction();

        $this->get('/auth/google/redirect?intent=link')->assertRedirect();
        $this->get('/auth/google/callback')->assertRedirect(EditProfile::settingsUrl('security'));

        expect($user->fresh()->google_id)->toBe('google-sub-new');
        Mail::assertQueued(SecurityChangeMail::class, fn (SecurityChangeMail $m): bool => $m->hasTo($user->email)
            && $m->change === SecurityChangeMail::GOOGLE_LINKED && $m->web);
    });
});

describe('Forgot password?', function () {
    it('removes every passkey of the account, staff too, and lists them in an email', function () {
        $admin = $this->makeAdmin(['email' => 'staff@example.test', 'password' => 'old-password-1234', 'google_id' => 'google-sub-staff']);
        passkeyRow($admin, 'Old laptop');
        passkeyRow($admin, 'Intruder key');
        $other = User::factory()->create();
        passkeyRow($other, 'Someone else');

        $token = Password::broker(Filament::getAuthPasswordBroker())->createToken($admin);
        Livewire::test(ResetPassword::class, ['email' => $admin->email, 'token' => $token])
            ->fillForm(['password' => 'taken-back-password-1', 'passwordConfirmation' => 'taken-back-password-1'])
            ->call('resetPassword');

        expect(Passkey::query()->where('user_id', $admin->id)->count())->toBe(0)
            // Another account's passkeys stay.
            ->and(Passkey::query()->where('user_id', $other->id)->count())->toBe(1)
            // Google is unlinked too: whoever linked their own Google account is out as well.
            ->and($admin->fresh()->google_id)->toBeNull()
            ->and(AuditEvent::query()->where('user_id', $admin->id)->where('event', 'passkey_removed')->count())->toBe(2);
        Mail::assertQueued(SecurityChangeMail::class, fn (SecurityChangeMail $m): bool => $m->hasTo('staff@example.test')
            && $m->change === SecurityChangeMail::PASSWORD_RESET && $m->removedPasskeys === ['Intruder key', 'Old laptop'] && $m->googleUnlinked);
    });

    it('still tells the owner when there was no passkey', function () {
        $user = User::factory()->create(['password' => 'old-password-1234']);
        $token = Password::broker(Filament::getAuthPasswordBroker())->createToken($user);
        Livewire::test(ResetPassword::class, ['email' => $user->email, 'token' => $token])
            ->fillForm(['password' => 'taken-back-password-1', 'passwordConfirmation' => 'taken-back-password-1'])
            ->call('resetPassword');

        Mail::assertQueued(SecurityChangeMail::class, fn (SecurityChangeMail $m): bool => $m->change === SecurityChangeMail::PASSWORD_RESET && $m->removedPasskeys === [] && ! $m->googleUnlinked);
    });

    it('writes the email in plain words with each passkey named', function () {
        $html = (new SecurityChangeMail(SecurityChangeMail::PASSWORD_RESET, '', 'https://echoledger.test/app/settings/security', null, false, ['Old laptop', '<b>Intruder</b>'], googleUnlinked: true))->render();

        expect($html)->toContain('Your password was reset')->toContain('Old laptop')->toContain('removed')->toContain('Google was unlinked too')
            ->not->toContain('<b>Intruder</b>');
        expect((new SecurityChangeMail(SecurityChangeMail::GOOGLE_LINKED, 'Chrome on macOS', 'https://echoledger.test/app/settings/security', web: true))->render())
            ->toContain('A Google account was linked to your account on the EchoLedger website in')->toContain('Chrome on macOS');
    });
});

describe('two-step sign-in changes', function () {
    /** [$user] with two-step sign-in on, its secret returned (no code of it used yet). */
    function twoStepMailsEnrol(User $user): string
    {
        $provider = AppAuthentication::make()->recoverable();
        $secret = $provider->generateSecret();
        $provider->saveSecret($user, $secret);
        $provider->saveRecoveryCodes($user, $provider->generateRecoveryCodes());

        return $secret;
    }

    it('emails the account holder when two-step sign-in is turned on', function () {
        $user = User::factory()->create(['password' => 'a-long-password-1']);
        $this->actingAs($user->fresh(), 'web');
        $page = securityPage()->call('setUpTwoStep')->setActionData(['proof' => 'a-long-password-1'])->callMountedAction()
            ->assertActionMounted('setUpAppAuthentication');
        $secret = decrypt($page->instance()->mountedActions[0]['arguments']['encrypted'])['secret'];
        $page->setActionData(['code' => accountsTotp($user->fresh(), $secret)])->callMountedAction()->assertHasNoActionErrors();

        expect($user->fresh()->hasTwoFactor())->toBeTrue();
        Mail::assertQueued(SecurityChangeMail::class, fn (SecurityChangeMail $m): bool => $m->hasTo($user->email)
            && $m->change === SecurityChangeMail::TWO_FACTOR_ON && $m->web);
    });

    it('emails the account holder when new recovery codes are made', function () {
        $user = User::factory()->create(['password' => 'a-long-password-1']);
        $secret = twoStepMailsEnrol($user);
        $this->actingAs($user->fresh(), 'web');
        securityPage()->mountAction('regenerateAppAuthenticationRecoveryCodes')
            ->setActionData(['code' => accountsTotp($user->fresh(), $secret), 'password' => 'a-long-password-1'])->callMountedAction()->assertHasNoActionErrors();

        Mail::assertQueued(SecurityChangeMail::class, fn (SecurityChangeMail $m): bool => $m->hasTo($user->email)
            && $m->change === SecurityChangeMail::RECOVERY_CODES && $m->web);
    });

    it('emails the account holder when two-step sign-in is turned off', function () {
        $user = User::factory()->create(['password' => 'a-long-password-1']);
        $secret = twoStepMailsEnrol($user);
        $this->actingAs($user->fresh(), 'web');
        securityPage()->mountAction('disableAppAuthentication')
            ->setActionData(['code' => accountsTotp($user->fresh(), $secret), 'password' => 'a-long-password-1'])->callMountedAction()->assertHasNoActionErrors();

        expect($user->fresh()->hasTwoFactor())->toBeFalse();
        Mail::assertQueued(SecurityChangeMail::class, fn (SecurityChangeMail $m): bool => $m->hasTo($user->email)
            && $m->change === SecurityChangeMail::TWO_FACTOR_OFF && $m->web && ! $m->bySupport);
    });

    it('says when support turned two-step sign-in off', function () {
        $html = (new SecurityChangeMail(SecurityChangeMail::TWO_FACTOR_OFF, '', 'https://echoledger.test/app/settings/security', bySupport: true))->render();

        expect(strip_tags($html))->toContain('Two-step sign-in was turned off for your account by EchoLedger support, at the request of someone who said they were you.');
    });
});
