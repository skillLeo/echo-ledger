<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Auth\EditProfile;
use App\Filament\Auth\Login;
use App\Http\Middleware\AccountGate;
use App\Http\Middleware\EnsureNotSuspended;
use App\Mail\EmailCodeMail;
use App\Models\AuditEvent;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Services\Accounts\InviteLinks;
use App\Services\Accounts\SignUp;
use App\Services\Accounts\WebProof;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\Feature\Support\SoftAuthenticator;

require_once __DIR__.'/Support/account_helpers.php';

uses(AdminTestHelpers::class);

/*
| The pre-launch audit (S2): a suspended account signs in nowhere, and an account signed in before it was suspended, or
| while it is being deleted, cannot accept an invitation, join with a link or ask to delete itself as if nothing
| happened. Google and passkey sign-in refuse it as the password and the email code do (EnsureNotSuspended::message(), with the support address).
*/

beforeEach(function () {
    Filament::setCurrentPanel('app');
    Mail::fake();
});

function suspend(User $user): User
{
    $user->forceFill(['suspended_at' => now()])->save();

    return $user->fresh();
}

/** A workspace "Acme" with an invitation for [$email]: its signed accept address. */
function suspendedInvitation(string $email): array
{
    $owner = Fx::user(['name' => 'Omar Owner']);
    $team = Workspace::query()->findOrFail($owner->current_workspace_id);
    $token = Str::random(48);
    WorkspaceInvitation::query()->create(['workspace_id' => $team->id, 'email' => $email, 'role' => WorkspaceRole::Member->value,
        'token_hash' => hash('sha256', $token), 'invited_by' => $owner->id, 'expires_at' => now()->addDays(7)]);

    return [$team, URL::temporarySignedRoute('invitations.accept', now()->addDays(7), ['token' => $token])];
}

describe('the invitation, invite link and delete routes', function () {
    it('pass through the account gate', function () {
        foreach (['invitations.accept', 'join.accept', 'account.delete.store', 'account.delete.code'] as $name) {
            expect(Route::getRoutes()->getByName($name)?->gatherMiddleware())->toContain('auth:web')->toContain(AccountGate::class);
        }
    });

    it('will not let a suspended account accept an invitation, and sign it out', function () {
        $person = Fx::user(['email' => 'person@example.test']);
        [$team, $accept] = suspendedInvitation('person@example.test');
        $this->actingAs(suspend($person), 'web');

        $this->post($accept)->assertForbidden();
        $this->assertGuest('web');
        expect($team->roleOf($person))->toBeNull()
            ->and(WorkspaceInvitation::query()->sole()->accepted_at)->toBeNull();
    });

    it('will not let a suspended account join with an invite link', function () {
        app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
        $owner = Fx::user();
        $team = Workspace::query()->findOrFail($owner->current_workspace_id);
        ['url' => $url, 'link' => $link] = app(InviteLinks::class)->create($team, $owner, WorkspaceRole::Member, 7, 2);
        $person = Fx::user();
        $this->actingAs($person, 'web');
        $this->get($url)->assertOk();

        suspend($person);
        $this->post(route('join.accept'))->assertForbidden();
        $this->assertGuest('web');
        expect($team->roleOf($person))->toBeNull()->and($link->fresh()->uses)->toBe(0);
    });

    it('will not let an account that is being deleted join a team', function () {
        $person = Fx::user(['email' => 'leaving@example.test']);
        [$team, $accept] = suspendedInvitation('leaving@example.test');
        $person->forceFill(['deletes_at' => now()->addDays(7)])->save();
        $this->actingAs($person->fresh(), 'web');

        $this->post($accept)->assertForbidden();
        expect($team->roleOf($person))->toBeNull();
    });

    it('will not take a deletion request from a suspended account', function () {
        $person = Fx::user();
        $this->actingAs(suspend($person), 'web');

        $this->post('/account/delete', ['password' => 'password', 'understood' => '1'])->assertForbidden();
        $this->assertGuest('web');
        expect($person->fresh()->deletes_at)->toBeNull();
    });

    it('still lets an account in good standing accept an invitation and ask to delete itself', function () {
        $person = Fx::user(['email' => 'person@example.test']);
        [$team, $accept] = suspendedInvitation('person@example.test');
        $this->actingAs($person, 'web');

        $this->post($accept)->assertRedirect();
        expect($team->roleOf($person))->toBe(WorkspaceRole::Member);
        $this->post('/account/delete', ['password' => 'password', 'understood' => '1'])->assertOk()->assertSee('Your account will be deleted');
    });
});

describe('signing in on the console', function () {
    it('answers a suspended account like any other at the email step and after a wrong password, and says why after the right one', function () {
        Fx::user(['email' => 'nida@example.test']);
        suspend(Fx::user(['email' => 'farah@example.test']));
        $first = fn (string $email) => Livewire::test(Login::class)->fillForm(['email' => $email])->call('authenticate')
            ->assertHasNoFormErrors()->assertSet('step', Login::STEP_PASSWORD)->assertDontSee('suspended');
        $first('nida@example.test');
        $page = $first('farah@example.test');

        $page->fillForm(['password' => 'not-the-password'])->call('authenticate')->assertHasFormErrors(['email']);
        expect($page->errors()->get('data.email'))->not->toContain(EnsureNotSuspended::message());
        $page->fillForm(['password' => 'password'])->call('authenticate')->assertHasFormErrors(['email' => EnsureNotSuspended::message()]);
        $this->assertGuest('web');
    });

    it('says why only after the right email code', function () {
        suspend(Fx::user(['email' => 'farah@example.test']));
        $page = Livewire::test(Login::class)->fillForm(['email' => 'farah@example.test'])->call('authenticate')
            ->call('emailCode')->assertHasNoFormErrors()->assertSet('step', Login::STEP_CODE);
        $code = null;
        Mail::assertQueued(EmailCodeMail::class, function (EmailCodeMail $mail) use (&$code): bool {
            $code = $mail->code;

            return true;
        });

        $page->fillForm(['code' => $code === '000000' ? '111111' : '000000'])->call('authenticate')->assertHasFormErrors(['code']);
        expect($page->errors()->get('data.code'))->not->toContain(EnsureNotSuspended::message());
        $page->fillForm(['code' => $code])->call('authenticate')->assertHasFormErrors(['code' => EnsureNotSuspended::message()]);
        $this->assertGuest('web');
    });
});

describe('signing in with Google', function () {
    it('refuses a suspended account that Google is linked to, with the reason', function () {
        $person = Fx::user(['email' => 'person@example.test']);
        $person->forceFill(['google_id' => 'google-sub-1'])->save();
        suspend($person);
        fakeGoogle();

        $this->get('/auth/google/callback')->assertStatus(422)->assertSee('This account is suspended')->assertSee(EnsureNotSuspended::message())->assertDontSee(':email');
        $this->assertGuest('web');
        expect(AuditEvent::query()->where('event', 'google_login')->exists())->toBeFalse();
    });

    it('refuses it before asking for the password or the two-step code', function () {
        // Not linked yet: Google's address is the account's, which would ask for its password to link.
        suspend(Fx::user(['email' => 'person@example.test']));
        fakeGoogle();
        $this->get('/auth/google/callback')->assertStatus(422)->assertSee(EnsureNotSuspended::message())->assertDontSee(':email');
        expect(session()->has('google.pending'))->toBeFalse();

        // Linked, with two-step sign-in: no code is asked for either.
        $other = Fx::user(['email' => 'other@example.test']);
        $other->forceFill(['google_id' => 'google-sub-2'])->save();
        accountsEnrolTotp($other);
        suspend($other);
        fakeGoogle('google-sub-2', 'other@example.test');
        $this->get('/auth/google/callback')->assertStatus(422)->assertSee(EnsureNotSuspended::message())->assertDontSee(':email');
        $this->assertGuest('web');
    });

    it('refuses an account suspended while its password step was open', function () {
        $person = Fx::user(['email' => 'person@example.test']);
        fakeGoogle();
        $this->get('/auth/google/callback')->assertRedirect(route('auth.google.confirm'));

        suspend($person);
        $this->post(route('auth.google.confirm.store'), ['password' => 'password'])->assertStatus(422)->assertSee(EnsureNotSuspended::message())->assertDontSee(':email');
        $this->assertGuest('web');
    });
});

describe('signing in with a passkey', function () {
    it('refuses a suspended account, with the reason', function () {
        $admin = $this->signInAsAdmin();
        $authenticator = new SoftAuthenticator;
        WebProof::remember();
        $page = Livewire::test(EditProfile::class, ['subpage' => 'security']);
        $page->call('savePasskey', $authenticator->create(json_decode((string) $page->instance()->passkeyOptions(), true)), 'Laptop');
        auth('web')->logout();
        session()->flush();
        suspend($admin);

        $options = $this->postJson('/passkeys/login/options')->assertOk()->json();
        $this->postJson('/passkeys/login', ['credential' => $authenticator->get($options)])
            ->assertStatus(422)->assertJsonPath('message', EnsureNotSuspended::message());
        $this->assertGuest('web');
        expect(AuditEvent::query()->where('event', 'passkey_login')->exists())->toBeFalse();
    });
});
