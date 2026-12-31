<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Exceptions\ApiError;
use App\Filament\Pages\AccountBeingDeleted;
use App\Mail\DeletionScheduledMail;
use App\Mail\EmailCodeMail;
use App\Models\AccountExport;
use App\Models\AuditEvent;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\Device;
use App\Models\Recording;
use App\Models\RequestLink;
use App\Models\Screen;
use App\Models\Transcript;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Services\Accounts\AccountDeletion;
use App\Services\Accounts\AccountProof;
use App\Services\Accounts\GoogleSignIn;
use App\Services\Accounts\Invitations;
use App\Services\Accounts\InviteLinks;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Retention\RetentionChoice;
use App\Services\Screens\ScreenStore;
use App\Services\Sharing\RequestLinks;
use App\Services\Workspaces\Workspaces;
use App\Support\Limits;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Livewire\Livewire;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/Support/account_helpers.php';
require_once __DIR__.'/../Api/Support/screen_helpers.php';

beforeEach(function () {
    Filament::setCurrentPanel('app');
    Mail::fake();
});

/** Erases [$owner]'s account, with [$meanwhile] right after their first recording is gone; what it threw, or null. */
function whileErasing(User $owner, Closure $meanwhile): ?Throwable
{
    unscoped(fn () => CaptureSession::factory()->create(['user_id' => $owner->id, 'workspace_id' => $owner->current_workspace_id]));
    $owner->forceFill(['deletes_at' => now()->subMinute(), 'deletion_requested_at' => now()->subDays(7)])->save();
    [$ran, $threw] = [false, null];
    CaptureSession::forceDeleted(function () use ($meanwhile, &$ran, &$threw): void {
        if ($ran) {
            return;
        }
        $ran = true;
        try {
            $meanwhile();
        } catch (Throwable $e) {
            $threw = $e;
        }
    });
    expect(Artisan::call('echoledger:erase-accounts'))->toBe(0)->and($ran)->toBeTrue();

    return $threw;
}

/** The code in the last email that carries one. */
function deletionCode(): string
{
    return (string) Mail::queued(EmailCodeMail::class)->last()?->code;
}

/** A code that is not [$code]. */
function deletionOtherCode(string $code): string
{
    return $code === '000000' ? '111111' : '000000';
}

/** A person with no password and no two-step whose app asked for the code by email. @return array{0: User, 1: string, 2: string} them, the app's token, the code */
function askedToLeaveByCode(object $test, array $with = []): array
{
    $user = Fx::user([...$with, 'has_password' => false]);
    [, $token] = $test->enroll($user);
    $test->asToken($token)->postJson('/api/account/proof-code')->assertStatus(202);

    return [$user, $token, deletionCode()];
}

describe('GET /api/account', function () {
    it('describes the device\'s person and the workspace it acts in', function () {
        $user = Fx::user(['name' => 'Farah Khan', 'email' => 'farah@example.test']);
        $user->forceFill(['google_id' => 'google-sub-1'])->save();
        accountsEnrolTotp($user);
        [$device, $token] = $this->enroll($user->fresh());

        $this->asToken($token)->getJson('/api/account')->assertOk()->assertExactJson([
            'name' => 'Farah Khan', 'email' => 'farah@example.test', 'email_verified' => true, 'two_factor' => true, 'google' => true,
            'created_at' => $user->created_at->toAtomString(),
            'workspace' => ['id' => $device->workspace_id, 'name' => 'Personal', 'role' => 'owner'],
            'deletes_at' => null,
            // Since v1.6.
            'super_admin' => false,
            'workspaces' => [['id' => $device->workspace_id, 'name' => 'Personal', 'role' => 'owner', 'current' => true]],
            // Since 2.0.0-l.
            'avatar_url' => null, 'avatar_version' => null, 'has_password' => true, 'pending_email' => null, 'pending_email_expires_at' => null,
            'passkeys_available' => true,
            // Since 2.0.0-r §6 (BE-06): the initials' colour (the person's id's until chosen) and the interface language.
            'avatar_color' => $user->avatarColor(), 'language' => 'en',
            // Since 2.0.0-am: Keep recordings for and What to delete (STO-A).
            'retention' => app(RetentionChoice::class)->payload($user->fresh(), $device->workspace_id),
        ]);
    });
});

describe('DELETE /api/account', function () {
    it('schedules the deletion for 7 days after the password, signs out everywhere and emails the date', function () {
        $user = Fx::user(['email' => 'leaving@example.test']);
        [, $token] = $this->enroll($user);
        Device::factory()->create(['user_id' => $user->id]);

        $this->asToken($token)->deleteJson('/api/account', ['password' => 'wrong-password-1'])->assertStatus(422)->assertJsonPath('code', 'invalid_credentials');
        expect($user->fresh()->deletes_at)->toBeNull();

        $response = $this->asToken($token)->deleteJson('/api/account', ['password' => 'password'])->assertStatus(202);
        $deletesAt = $user->fresh()->deletes_at;
        expect($response->json())->toBe(['deletes_at' => $deletesAt->toAtomString()])
            ->and(abs($deletesAt->diffInHours(now()->addDays(7))))->toBeLessThan(1)
            ->and(PersonalAccessToken::findToken($token))->toBeNull()
            // Since v1.6 signed-out rows stay listed (no token); the account's erasure removes them.
            ->and(unscoped(fn () => Device::query()->where('user_id', $user->id)->whereNull('signed_out_at')->count()))->toBe(0)
            ->and(AuditEvent::query()->where('event', 'account_deletion_requested')->where('user_id', $user->id)->exists())->toBeTrue();
        Mail::assertQueued(DeletionScheduledMail::class, fn (DeletionScheduledMail $mail): bool => $mail->hasTo('leaving@example.test'));
    });

    it('takes a two-step code instead of the password', function () {
        $user = Fx::user();
        [$secret] = accountsEnrolTotp($user);
        [, $token] = $this->enroll($user->fresh());

        $this->asToken($token)->deleteJson('/api/account', ['otp' => '000000'])->assertStatus(422)->assertJsonPath('code', 'invalid_otp');
        $this->asToken($token)->deleteJson('/api/account', ['otp' => accountsTotp($user, $secret)])->assertStatus(202);
        $this->asToken($token)->deleteJson('/api/account', [])->assertUnauthorized();
    });

    it('needs the password or a code, and locks after five wrong ones (429)', function () {
        $user = Fx::user();
        [, $token] = $this->enroll($user);

        $this->asToken($token)->deleteJson('/api/account', [])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
        foreach (range(1, 5) as $i) {
            $this->asToken($token)->deleteJson('/api/account', ['password' => 'wrong-'.$i])->assertStatus(422);
        }
        $this->asToken($token)->deleteJson('/api/account', ['password' => 'password'])->assertStatus(429)->assertJsonPath('code', 'too_many_attempts')->assertHeader('Retry-After');
        expect($user->fresh()->deletes_at)->toBeNull();
    });

    it('refuses the only owner of a workspace with other members (409 owner_of_team), not a co-owner', function () {
        $owner = Fx::user();
        $team = Workspace::query()->findOrFail($owner->current_workspace_id);
        $member = Fx::user();
        app(Workspaces::class)->addMember($team, $member);
        [, $token] = $this->enroll($owner);

        $this->asToken($token)->deleteJson('/api/account', ['password' => 'password'])->assertStatus(409)->assertJsonPath('code', 'owner_of_team');

        app(Workspaces::class)->setRole($team, $member, WorkspaceRole::Owner);
        $this->asToken($token)->deleteJson('/api/account', ['password' => 'password'])->assertStatus(202);
    });

    it('takes the code sent to its address from an account with no password and no two-step', function () {
        [$user, $token, $code] = askedToLeaveByCode($this, ['email' => 'no.password@example.test']);

        // Nothing given is answered as before, an empty code included: the apps know these two fields.
        foreach ([[], ['email_code' => ''], ['email_code' => null]] as $nothing) {
            $empty = $this->asToken($token)->deleteJson('/api/account', $nothing)->assertStatus(422)->assertJsonPath('code', 'validation_failed');
            expect(array_keys($empty->json('errors')))->toBe(['password', 'otp']);
        }
        $this->asToken($token)->deleteJson('/api/account', ['email_code' => deletionOtherCode($code)])->assertStatus(422)->assertJsonPath('code', 'invalid_code');
        expect($user->fresh()->deletes_at)->toBeNull();

        $response = $this->asToken($token)->deleteJson('/api/account', ['email_code' => $code])->assertStatus(202);
        $deletesAt = $user->fresh()->deletes_at;
        expect($response->json())->toBe(['deletes_at' => $deletesAt->toAtomString()])
            ->and(abs($deletesAt->diffInHours(now()->addDays(7))))->toBeLessThan(1)
            ->and(PersonalAccessToken::findToken($token))->toBeNull();
        Mail::assertQueued(DeletionScheduledMail::class, fn (DeletionScheduledMail $mail): bool => $mail->hasTo('no.password@example.test'));
    });

    it('never takes an email code in place of a password or a two-step code, also one sent before they were there', function () {
        [$chose, $token, $code] = askedToLeaveByCode($this);
        $chose->forceFill(['password' => 'chosen-since-then-1'])->save();
        $this->asToken($token)->deleteJson('/api/account', ['email_code' => $code])->assertStatus(422)->assertJsonPath('code', 'invalid_code');
        expect($chose->fresh()->deletes_at)->toBeNull();
        $this->asToken($token)->deleteJson('/api/account', ['password' => 'chosen-since-then-1'])->assertStatus(202);

        [$guarded, $token, $code] = askedToLeaveByCode($this);
        [$secret] = accountsEnrolTotp($guarded);
        $this->asToken($token)->deleteJson('/api/account', ['email_code' => $code])->assertStatus(422)->assertJsonPath('code', 'invalid_otp')->assertJsonPath('accepts', ['otp']);
        $this->asToken($token)->deleteJson('/api/account', ['otp' => $code])->assertStatus(422)->assertJsonPath('code', 'invalid_otp');
        expect($guarded->fresh()->deletes_at)->toBeNull();
        $this->asToken($token)->deleteJson('/api/account', ['otp' => accountsTotp($guarded, $secret), 'email_code' => $code])->assertStatus(202);
    });

    it('takes only this account\'s own code for this: not somebody else\'s, not one to sign in with, not an old one', function () {
        $user = Fx::user(['email' => 'no.password@example.test', 'has_password' => false]);
        [, $token] = $this->enroll($user);
        [, , $theirs] = askedToLeaveByCode($this);
        $this->asToken($token)->deleteJson('/api/account', ['email_code' => $theirs])->assertStatus(422)->assertJsonPath('code', 'invalid_code');

        $this->flushHeaders()->postJson('/api/auth/code', ['email' => 'no.password@example.test'])->assertStatus(202);
        $signIn = Mail::queued(EmailCodeMail::class)->last();
        expect($signIn->hasTo('no.password@example.test'))->toBeTrue()->and($signIn->purpose)->toBe('sign_in');
        $this->asToken($token)->deleteJson('/api/account', ['email_code' => $signIn->code])->assertStatus(422)->assertJsonPath('code', 'invalid_code');

        $this->asToken($token)->postJson('/api/account/proof-code')->assertStatus(202);
        $this->travel(AccountProof::CODE_MINUTES + 1)->minutes();
        $this->asToken($token)->deleteJson('/api/account', ['email_code' => deletionCode()])->assertStatus(422)->assertJsonPath('code', 'invalid_code');
        expect($user->fresh()->deletes_at)->toBeNull();
    });

    it('counts wrong email codes together with wrong passwords: after five the right one waits as well (429)', function () {
        [$user, $token, $code] = askedToLeaveByCode($this);
        foreach (range(1, 4) as $_) {
            $this->asToken($token)->deleteJson('/api/account', ['email_code' => deletionOtherCode($code)])->assertStatus(422)->assertJsonPath('code', 'invalid_code');
        }
        // A password that comes with a code is judged as before, and the code is left alone.
        $this->asToken($token)->deleteJson('/api/account', ['password' => 'wrong-password-1', 'email_code' => $code])->assertStatus(422)->assertJsonPath('code', 'invalid_credentials');

        $this->asToken($token)->deleteJson('/api/account', ['email_code' => $code])->assertStatus(429)->assertJsonPath('code', 'too_many_attempts')->assertHeader('Retry-After');
        expect($user->fresh()->deletes_at)->toBeNull();

        $this->travel(16)->minutes();
        $this->asToken($token)->postJson('/api/account/proof-code')->assertStatus(202);
        $this->asToken($token)->deleteJson('/api/account', ['email_code' => deletionCode()])->assertStatus(202);
    });

    it('refuses the only owner of a team after the right email code too (409), and a code works once', function () {
        [$owner, $token, $code] = askedToLeaveByCode($this);
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($owner->current_workspace_id), Fx::user());

        $this->asToken($token)->deleteJson('/api/account', ['email_code' => $code])->assertStatus(409)->assertJsonPath('code', 'owner_of_team');
        $this->asToken($token)->deleteJson('/api/account', ['email_code' => $code])->assertStatus(422)->assertJsonPath('code', 'invalid_code');
        expect($owner->fresh()->deletes_at)->toBeNull();
    });
});

describe('the 7 days', function () {
    it('shows only "Keep my account" on the console, which cancels the deletion', function () {
        $user = Fx::user();
        $user->forceFill(['deletion_requested_at' => now(), 'deletes_at' => now()->addDays(7)])->save();
        $this->actingAs($user, 'web');

        $this->get('/app')->assertRedirect(AccountBeingDeleted::getUrl());
        $this->get('/app/settings')->assertRedirect(AccountBeingDeleted::getUrl());
        $this->get('/app/sessions')->assertRedirect(AccountBeingDeleted::getUrl());
        $this->get(AccountBeingDeleted::getUrl())->assertOk()->assertSee('Keep my account');

        Livewire::test(AccountBeingDeleted::class)->callAction(TestAction::make('keepAccount')->schemaComponent('deletion-actions', schema: 'content'))
            ->assertRedirect();
        expect($user->fresh()->deletes_at)->toBeNull()
            ->and(AuditEvent::query()->where('event', 'account_deletion_cancelled')->exists())->toBeTrue();
        $this->actingAs($user->fresh(), 'web')->get('/app')->assertOk();
    });

    it('says so when the account is being erased at this moment, and keeps nothing', function () {
        $user = Fx::user();
        $user->forceFill(['deletion_requested_at' => now()->subDays(7), 'deletes_at' => now()->subMinute()])->save();
        $this->actingAs($user, 'web');
        AccountDeletion::erasing($user->id)->get(); // the hourly run is at this account

        Livewire::test(AccountBeingDeleted::class)->callAction(TestAction::make('keepAccount')->schemaComponent('deletion-actions', schema: 'content'))
            ->assertNotified('Your account is being deleted')->assertNoRedirect();
        expect($user->fresh()->deletes_at)->not->toBeNull();
    });
});

describe('/account/delete', function () {
    it('explains and sends a guest to the console sign-in, then back', function () {
        $this->get('/account/delete')->assertOk()->assertSee('Delete your account')->assertSee('Sign in to continue');
        $this->get('/account/delete?sign_in=1')->assertRedirect(route('filament.app.auth.login'));
        expect(session('url.intended'))->toBe(url('/account/delete?sign_in=1'));
    });

    it('confirms with the password and the box, then says when', function () {
        $user = Fx::user(['email' => 'phone.user@example.test']);
        $this->actingAs($user, 'web');
        $this->get('/account/delete')->assertOk()->assertSee('phone.user@example.test')->assertSee('name="password"', false)->assertSee('viewport', false);

        $this->post('/account/delete', ['password' => 'password'])->assertSessionHasErrors('understood');
        $this->post('/account/delete', ['password' => 'nope-nope-1', 'understood' => '1'])->assertStatus(422)->assertSee('That password is wrong');
        expect($user->fresh()->deletes_at)->toBeNull();

        $this->post('/account/delete', ['password' => 'password', 'understood' => '1'])->assertOk()->assertSee('Your account will be deleted');
        expect($user->fresh()->deletes_at)->not->toBeNull();
        $this->assertGuest('web');
    });

    it('lets an account made with Google confirm with that Google account, which it has no password for', function () {
        fakeGoogle(id: 'google-sub-9', email: 'made.with.google@example.test');
        $user = Fx::user(['email' => 'made.with.google@example.test', 'password' => Str::password(40)]);
        $user->forceFill(['google_id' => 'google-sub-9'])->save();
        $this->actingAs($user, 'web');

        $page = $this->get('/account/delete')->assertOk()->assertSee('Confirm with Google')->assertSee('name="password"', false);
        expect($page->getContent())->toContain(e(route('auth.google.redirect', ['intent' => 'confirm'])));

        // Nothing is confirmed without Google or the password.
        $this->post('/account/delete', ['understood' => '1'])->assertStatus(422);
        expect($user->fresh()->deletes_at)->toBeNull();

        $this->get('/auth/google/redirect?intent=confirm')->assertRedirect();
        $this->get('/auth/google/callback')->assertRedirect(route('account.delete'));
        $this->get('/account/delete')->assertOk()->assertSee('Confirmed with your Google account')->assertDontSee('name="password"', false);
        expect(AuditEvent::query()->where('event', 'google_confirmed')->where('user_id', $user->id)->exists())->toBeTrue();

        $this->post('/account/delete', ['understood' => '1'])->assertOk()->assertSee('Your account will be deleted');
        expect($user->fresh()->deletes_at)->not->toBeNull();
        $this->assertGuest('web');
    });

    it('counts only the linked Google account, for a few minutes, and never instead of a two-step code', function () {
        $user = Fx::user(['email' => 'linked@example.test']);
        $user->forceFill(['google_id' => 'google-sub-linked'])->save();
        $this->actingAs($user, 'web');

        // Another Google account is refused.
        fakeGoogle(id: 'google-sub-someone-else', email: 'someone@example.test');
        $this->get('/auth/google/redirect?intent=confirm');
        $this->get('/auth/google/callback')->assertRedirect(route('account.delete'));
        $this->get('/account/delete')->assertSee('That is not the Google account linked to this account')->assertSee('name="password"', false);
        $this->post('/account/delete', ['understood' => '1'])->assertStatus(422);
        expect($user->fresh()->deletes_at)->toBeNull();

        // The linked one counts for 5 minutes.
        fakeGoogle(id: 'google-sub-linked', email: 'linked@example.test');
        $this->get('/auth/google/redirect?intent=confirm');
        $this->get('/auth/google/callback')->assertRedirect(route('account.delete'));
        $this->travel(GoogleSignIn::CONFIRMED_MINUTES + 1)->minutes();
        $this->get('/account/delete')->assertSee('name="password"', false);
        $this->post('/account/delete', ['understood' => '1'])->assertStatus(422);
        expect($user->fresh()->deletes_at)->toBeNull();

        // With two-step sign-in the code is still asked for: Google never stands in for it.
        [$secret] = accountsEnrolTotp($user);
        $this->get('/auth/google/redirect?intent=confirm');
        $this->get('/auth/google/callback');
        $this->get('/account/delete')->assertSee('name="code"', false)->assertDontSee('Confirm with Google')->assertDontSee('Confirmed with your Google account');
        $this->post('/account/delete', ['understood' => '1'])->assertStatus(422);
        expect($user->fresh()->deletes_at)->toBeNull();
        $this->post('/account/delete', ['code' => accountsTotp($user, $secret), 'understood' => '1'])->assertOk();
        expect($user->fresh()->deletes_at)->not->toBeNull();
    });

    it('tells an app whose account was made with Google where to confirm with Google', function () {
        $user = Fx::user();
        $user->forceFill(['google_id' => 'google-sub-app'])->save();
        [, $token] = $this->enroll($user);

        $this->asToken($token)->deleteJson('/api/account', ['password' => 'wrong-password-1'])->assertStatus(422)
            ->assertJsonPath('code', 'invalid_credentials')->assertJsonPath('message', fn (string $m): bool => str_contains($m, route('account.delete')));
    });

    it('sends the owner of a team to the Workspace page', function () {
        $owner = Fx::user();
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($owner->current_workspace_id), Fx::user());
        $this->actingAs($owner, 'web');

        $this->post('/account/delete', ['password' => 'password', 'understood' => '1'])->assertStatus(422)->assertSee('Open the Workspace page');
        expect($owner->fresh()->deletes_at)->toBeNull();
    });

    it('emails an account with no password and no two-step a code when its button asks for one, never before, and takes it', function () {
        $user = Fx::user(['email' => 'no.password@example.test', 'has_password' => false]);
        $this->actingAs($user, 'web');
        $page = $this->get('/account/delete')->assertOk()->assertSee('Code from your email')->assertSee('We email the code to no.password@example.test when you ask for it.')
            ->assertSee('Email me a code')->assertDontSee('name="password"', false)->assertDontSee('Confirm with Google');
        expect((string) $page->getContent())->toMatch('~<form id="el-delete-code" method="post" action="[^"]*/account/delete/code">\s*<input type="hidden" name="_token"~')
            ->toContain('form="el-delete-code"');
        Mail::assertNotQueued(EmailCodeMail::class);

        $this->post('/account/delete/code')->assertRedirect(route('account.delete'));
        $this->get('/account/delete')->assertOk()->assertSee('Sent to no.password@example.test. It works for 10 minutes.')->assertSee('Send another code');
        Mail::assertQueued(EmailCodeMail::class, 1);
        Mail::assertQueued(EmailCodeMail::class, fn (EmailCodeMail $mail): bool => $mail->hasTo('no.password@example.test'));

        $code = deletionCode();
        $this->post('/account/delete', ['understood' => '1'])->assertStatus(422);
        $this->post('/account/delete', ['code' => $code])->assertSessionHasErrors('understood');
        $this->post('/account/delete', ['code' => deletionOtherCode($code), 'understood' => '1'])->assertStatus(422)
            ->assertSee('That code is wrong or has expired. Ask for a new one.')->assertSee('Email me a code');
        expect($user->fresh()->deletes_at)->toBeNull();

        $this->post('/account/delete', ['code' => $code, 'understood' => '1'])->assertOk()->assertSee('Your account will be deleted');
        expect(abs($user->fresh()->deletes_at->diffInHours(now()->addDays(7))))->toBeLessThan(1);
        $this->assertGuest('web');
    });

    it('sends five of these codes an hour at most, counted together with the console\'s, and says so', function () {
        $user = Fx::user(['has_password' => false]);
        $this->actingAs($user, 'web');
        foreach (range(1, 3) as $_) {
            expect(Limits::take('web-proof-code:'.$user->id, 5, 3600))->toBeTrue(); // asked for in the console
        }
        foreach (range(1, 3) as $_) {
            $this->post('/account/delete/code')->assertRedirect(route('account.delete'));
        }
        $this->get('/account/delete')->assertOk()->assertSee('Use the last code we sent, or try again in an hour.')->assertDontSee('Sent to');
        Mail::assertQueued(EmailCodeMail::class, 2);

        $this->travel(61)->minutes();
        $this->post('/account/delete/code')->assertRedirect(route('account.delete'));
        Mail::assertQueued(EmailCodeMail::class, 3);
    });

    it('emails no code to an account that has something else to confirm with, or is waiting for its deletion', function (Closure $make, int $status) {
        $user = Fx::user(['has_password' => false]);
        $make($user);
        $this->actingAs($user, 'web')->post('/account/delete/code')->assertStatus($status);
        Mail::assertNotQueued(EmailCodeMail::class);
    })->with([
        'a password' => [fn (User $user) => $user->forceFill(['has_password' => true])->save(), 302],
        'two-step sign-in' => [fn (User $user) => accountsEnrolTotp($user), 302],
        'waiting for its deletion' => [fn (User $user) => $user->forceFill(['deletion_requested_at' => now(), 'deletes_at' => now()->addDays(7)])->save(), 403],
    ]);

    it('takes no emailed code from an account that has a password or two-step by now', function (string $since) {
        $user = Fx::user(['has_password' => false]);
        $this->actingAs($user, 'web')->post('/account/delete/code')->assertRedirect(route('account.delete'));
        if ($since === 'two-step') {
            accountsEnrolTotp($user);
        } else {
            $user->forceFill(['has_password' => true])->save();
        }

        $this->get('/account/delete')->assertOk()->assertDontSee('Code from your email')->assertDontSee('Email me a code');
        $this->post('/account/delete', ['code' => deletionCode(), 'understood' => '1'])->assertStatus(422)->assertDontSee('Email me a code');
        expect($user->fresh()->deletes_at)->toBeNull();
    })->with(['two-step', 'a password']);

    it('locks the page after five wrong codes, for the right one too (429)', function () {
        $user = Fx::user(['has_password' => false]);
        $this->actingAs($user, 'web')->post('/account/delete/code')->assertRedirect(route('account.delete'));
        $code = deletionCode();
        foreach (range(1, 5) as $_) {
            $this->post('/account/delete', ['code' => deletionOtherCode($code), 'understood' => '1'])->assertStatus(422);
        }
        $this->post('/account/delete', ['code' => $code, 'understood' => '1'])->assertStatus(429)->assertSee('Too many failed sign-ins. Try again later.');
        expect($user->fresh()->deletes_at)->toBeNull();
    });

    it('puts Google first and the code beside it for an account made with Google, and needs no code once Google confirmed', function () {
        $user = Fx::user(['email' => 'made.with.google@example.test', 'has_password' => false]);
        $user->forceFill(['google_id' => 'google-sub-9'])->save();
        $this->actingAs($user, 'web');
        // Google sign-in is not set up on this server: the code alone.
        $this->get('/account/delete')->assertOk()->assertSee('Email me a code')->assertDontSee('Confirm with Google')->assertDontSee('name="password"', false);

        fakeGoogle(id: 'google-sub-9', email: 'made.with.google@example.test');
        $this->get('/account/delete')->assertOk()->assertSeeInOrder(['Confirm with Google', 'Code from your email', 'Email me a code'])->assertDontSee('name="password"', false);
        $this->get('/auth/google/redirect?intent=confirm')->assertRedirect();
        $this->get('/auth/google/callback')->assertRedirect(route('account.delete'));
        $this->get('/account/delete')->assertOk()->assertSee('Confirmed with your Google account')->assertDontSee('name="code"', false)->assertDontSee('Email me a code');

        $this->post('/account/delete', ['understood' => '1'])->assertOk()->assertSee('Your account will be deleted');
        expect($user->fresh()->deletes_at)->not->toBeNull();
        Mail::assertNotQueued(EmailCodeMail::class);
    });

    it('sends the owner of a team who has no password to the Workspace page after the code', function () {
        $owner = Fx::user(['has_password' => false]);
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($owner->current_workspace_id), Fx::user());
        $this->actingAs($owner, 'web')->post('/account/delete/code')->assertRedirect(route('account.delete'));

        $this->post('/account/delete', ['code' => deletionCode(), 'understood' => '1'])->assertStatus(422)->assertSee('Open the Workspace page');
        expect($owner->fresh()->deletes_at)->toBeNull();
    });

    it('is throttled per address (429)', function () {
        foreach (range(1, 30) as $_) {
            $this->get('/account/delete');
        }
        $this->get('/account/delete')->assertStatus(429);
    });
});

describe('echoledger:erase-accounts', function () {
    it('erases an account past its date with every file it owned, and leaves its teams and teammates\' recordings', function () {
        $disk = Storage::disk('recordings');
        $user = Fx::user(['email' => 'gone@example.test']);
        $personal = Workspace::query()->findOrFail($user->current_workspace_id);
        [$device, $token] = $this->enroll($user);

        // A recording with audio, a transcript and a screen; another one already in the undo bin.
        $session = $this->makeReadySession($device, Fixtures::audio(4000));
        $session->transcripts()->create(['kind' => 'final', 'provider' => 'assemblyai', 'status' => 'completed', 'text' => 'Hello', 'segments' => [Fixtures::segment()]]);
        $picture = screenPicture();
        $plain = tempnam(sys_get_temp_dir(), 'scr');
        file_put_contents($plain, $picture);
        [$screen] = app(ScreenStore::class)->add($session, $plain, ScreenStore::sniff($plain) ?? [], ['at_ms' => 5000, 'width' => 1280, 'height' => 720, 'trigger' => 'manual', 'sha256' => hash('sha256', $picture)]);
        @unlink($plain);
        $binned = $this->makeReadySession($device, Fixtures::audio(3000, 'BINNED'));
        $binned->delete();

        // A project with a file, and a team where they are a member, with a teammate's recording filed in their project.
        $project = Client::factory()->create(['user_id' => $user->id, 'name' => 'Acme']);
        $doc = tempnam(sys_get_temp_dir(), 'doc');
        file_put_contents($doc, 'PROJECT-FILE-SECRET');
        $file = app(ClientWorkspace::class)->storeFile($project, $doc, 'brief.txt', 'text/plain', 19, $user->id);
        @unlink($doc);
        $teamOwner = Fx::user();
        $team = Workspace::query()->findOrFail($teamOwner->current_workspace_id);
        app(Workspaces::class)->addMember($team, $user);
        $teamProject = unscoped(fn () => Client::factory()->create(['user_id' => $user->id, 'workspace_id' => $team->id, 'name' => 'Team project']));
        $theirs = unscoped(fn () => CaptureSession::factory()->create(['user_id' => $teamOwner->id, 'workspace_id' => $team->id, 'client_id' => $teamProject->id]));
        // A file they added to the team owner's project goes; the owner's own file there stays.
        $ownersProject = unscoped(fn () => Client::factory()->create(['user_id' => $teamOwner->id, 'workspace_id' => $team->id, 'name' => 'Owner project']));
        $storeIn = function (Client $in, string $text, int $by): ClientFile {
            $tmp = tempnam(sys_get_temp_dir(), 'doc');
            file_put_contents($tmp, $text);
            $stored = unscoped(fn () => app(ClientWorkspace::class)->storeFile($in, $tmp, 'notes.txt', 'text/plain', strlen($text), $by));
            @unlink($tmp);

            return $stored;
        };
        $addedToTeam = $storeIn($ownersProject, 'MEMBER-ADDED-SECRET', $user->id);
        $ownersFile = $storeIn($ownersProject, 'OWNER-FILE', $teamOwner->id);
        app(RequestLinks::class)->create($personal->id, $user->id, null, 'Send me files', null, 5, 50);
        $disk->put('exports/old.zip.elr', 'x');
        AccountExport::query()->create(['user_id' => $user->id, 'status' => 'ready', 'path' => 'exports/old.zip.elr', 'expires_at' => now()->addHour()]);

        $paths = unscoped(fn () => [
            ...Recording::query()->whereIn('capture_session_id', [$session->id, $binned->id])->pluck('stored_path')->all(),
            $screen->image_path, $screen->thumb_path, $file->path, $addedToTeam->path, 'exports/old.zip.elr',
        ]);
        expect($disk->exists((string) $ownersFile->path))->toBeTrue();
        foreach ($paths as $path) {
            expect($disk->exists((string) $path))->toBeTrue();
        }

        app(AccountDeletion::class)->schedule($user->fresh());
        // Not yet: the 7 days are not over.
        Artisan::call('echoledger:erase-accounts');
        expect(User::query()->find($user->id))->not->toBeNull();

        $this->travel(7)->days();
        $this->travel(1)->minutes();
        expect(Artisan::call('echoledger:erase-accounts'))->toBe(0);

        foreach ($paths as $path) {
            expect($disk->exists((string) $path))->toBeFalse("{$path} is still on the disk");
        }
        expect($disk->exists((string) $ownersFile->path))->toBeTrue();
        unscoped(function () use ($user, $personal, $team, $theirs, $session, $binned, $file, $addedToTeam, $ownersFile, $ownersProject): void {
            expect(User::query()->find($user->id))->toBeNull()
                ->and(Workspace::query()->find($personal->id))->toBeNull()
                ->and(Workspace::query()->find($team->id))->not->toBeNull()
                ->and(CaptureSession::withTrashed()->whereIn('id', [$session->id, $binned->id])->count())->toBe(0)
                ->and(Transcript::query()->where('capture_session_id', $session->id)->count())->toBe(0)
                ->and(Screen::query()->where('capture_session_id', $session->id)->count())->toBe(0)
                ->and(Client::query()->where('user_id', $user->id)->count())->toBe(0)
                ->and(ClientFile::query()->find($file->id))->toBeNull()
                ->and(ClientFile::query()->find($addedToTeam->id))->toBeNull()
                ->and(ClientFile::query()->find($ownersFile->id))->not->toBeNull()
                ->and(Client::query()->find($ownersProject->id))->not->toBeNull()
                ->and(Device::query()->where('user_id', $user->id)->count())->toBe(0)
                ->and(RequestLink::query()->where('user_id', $user->id)->count())->toBe(0)
                ->and(AccountExport::query()->count())->toBe(0)
                ->and(PersonalAccessToken::query()->count())->toBe(0);
            // The teammate's recording stays, back in the Inbox.
            $kept = CaptureSession::query()->find($theirs->id);
            expect($kept)->not->toBeNull()->and($kept->client_id)->toBeNull();
        });
        expect(AuditEvent::query()->where('event', 'account_erased')->whereNull('user_id')->value('meta'))->toMatchArray(['recordings' => 2, 'workspaces' => 1]);
        expect(json_encode(AuditEvent::query()->get()))->not->toContain('gone@example.test');
    });

    it('hands a team to its longest member when someone joined during the 7 days', function () {
        $owner = Fx::user();
        $team = Workspace::query()->findOrFail($owner->current_workspace_id);
        $owner->forceFill(['deletes_at' => now()->subMinute(), 'deletion_requested_at' => now()->subDays(7)])->save();
        $member = Fx::user();
        app(Workspaces::class)->addMember($team, $member);
        $kept = unscoped(fn () => CaptureSession::factory()->create(['user_id' => $member->id, 'workspace_id' => $team->id]));

        Artisan::call('echoledger:erase-accounts');

        expect(User::query()->find($owner->id))->toBeNull()
            ->and(Workspace::query()->findOrFail($team->id)->roleOf($member))->toBe(WorkspaceRole::Owner)
            ->and(unscoped(fn () => CaptureSession::query()->find($kept->id)))->not->toBeNull();
    });

    it('lets nobody join on the word of an account while it is being erased', function (string $with) {
        $owner = Fx::user();
        $team = Workspace::query()->findOrFail($owner->current_workspace_id);
        $late = Fx::user();
        $own = $late->current_workspace_id;
        $link = app(InviteLinks::class)->create($team, $owner, WorkspaceRole::Member, 7, null)['link'];
        app(Invitations::class)->invite($team, $owner, $late->email, WorkspaceRole::Member);
        $invitation = WorkspaceInvitation::query()->where('email', $late->email)->sole();
        $refused = whileErasing($owner, fn () => $with === 'link' ? app(InviteLinks::class)->join($link, $late) : app(Invitations::class)->accept($invitation, $late));

        expect($refused)->toBeInstanceOf(ApiError::class)->and($refused->getStatusCode())->toBe(410)
            ->and(User::query()->find($owner->id))->toBeNull()->and(Workspace::query()->find($team->id))->toBeNull()
            ->and($late->fresh()->current_workspace_id)->toBe($own)->and($late->workspaces()->count())->toBe(1);
    })->with(['link', 'invitation']);

    it('never deletes a workspace somebody else is in by the time it is reached', function () {
        $owner = Fx::user();
        $team = Workspace::query()->findOrFail($owner->current_workspace_id);
        $late = Fx::user();
        $kept = null;
        $failed = whileErasing($owner, function () use ($team, $late, &$kept): void {
            app(Workspaces::class)->addMember($team, $late);
            $kept = unscoped(fn () => CaptureSession::factory()->create(['user_id' => $late->id, 'workspace_id' => $team->id]));
        });

        expect($failed)->toBeNull()->and(User::query()->find($owner->id))->toBeNull()
            ->and(Workspace::query()->findOrFail($team->id)->roleOf($late))->toBe(WorkspaceRole::Owner)
            ->and(unscoped(fn () => CaptureSession::query()->find($kept->id)))->not->toBeNull();
    });

    it('is scheduled every hour', function () {
        $events = collect(app(Schedule::class)->events())->map(fn ($e): string => (string) $e->command);
        expect($events->first(fn (string $c): bool => str_contains($c, 'echoledger:erase-accounts')))->not->toBeNull()
            ->and($events->first(fn (string $c): bool => str_contains($c, 'echoledger:prune-exports')))->not->toBeNull();
    });
});
