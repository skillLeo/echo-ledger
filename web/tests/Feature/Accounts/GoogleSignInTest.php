<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Auth\EditProfile;
use App\Models\AuditEvent;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\Invitations;
use App\Services\Accounts\SignUp;
use App\Services\Accounts\WebProof;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/account_helpers.php';

beforeEach(function () {
    Filament::setCurrentPanel('app');
    Mail::fake();
});

it('offers nothing until API Credentials has a Google client', function () {
    expect($this->get('/app/login')->getContent())->not->toContain('Continue with Google');
    $this->get('/auth/google/redirect')->assertNotFound();
    $this->get('/auth/google/callback')->assertNotFound();
});

it('shows the button once configured and sends the browser to Google', function () {
    fakeGoogle();

    expect($this->get('/app/login')->getContent())->toContain('Continue with Google')->toContain(route('auth.google.redirect'));
    $this->get('/auth/google/redirect')->assertRedirect('https://accounts.google.com/o/oauth2/auth?client_id=1234-test');
});

it('signs a linked account in and records it', function () {
    $user = Fx::user(['email' => 'person@example.test']);
    $user->forceFill(['google_id' => 'google-sub-1'])->save();
    fakeGoogle();

    $this->get('/auth/google/callback?code=abc&state=xyz')->assertRedirect('/app');

    $this->assertAuthenticatedAs($user, 'web');
    expect(AuditEvent::query()->where('event', 'google_login')->where('user_id', $user->id)->exists())->toBeTrue()
        ->and(AuditEvent::query()->where('event', 'login')->exists())->toBeFalse();
});

it('still asks a linked account with two-step sign-in for its code', function () {
    $user = Fx::user(['email' => 'person@example.test']);
    $user->forceFill(['google_id' => 'google-sub-1'])->save();
    [$secret] = accountsEnrolTotp($user);
    fakeGoogle();

    $this->get('/auth/google/callback')->assertRedirect(route('auth.google.confirm'));
    $this->assertGuest('web');
    $this->get(route('auth.google.confirm'))->assertOk()->assertSee('two-step sign-in')->assertSee('name="code"', false)->assertDontSee('name="password"', false);

    $this->post(route('auth.google.confirm.store'), ['code' => '000000'])->assertOk()->assertSee('That code is wrong');
    $this->assertGuest('web');
    $this->post(route('auth.google.confirm.store'), ['code' => accountsTotp($user, $secret)])->assertRedirect('/app');
    $this->assertAuthenticatedAs($user, 'web');
});

it('links a Google account to an existing address only after its password, never silently', function () {
    $user = Fx::user(['email' => 'person@example.test']);
    fakeGoogle();

    $this->get('/auth/google/callback')->assertRedirect(route('auth.google.confirm'));
    $this->assertGuest('web');
    expect($user->fresh()->google_id)->toBeNull();
    $this->get(route('auth.google.confirm'))->assertOk()->assertSee('person@example.test')->assertSee('name="password"', false);

    $this->post(route('auth.google.confirm.store'), ['password' => 'not-the-password'])->assertOk()->assertSee('That password is wrong');
    expect($user->fresh()->google_id)->toBeNull();
    $this->assertGuest('web');

    $this->post(route('auth.google.confirm.store'), ['password' => 'password'])->assertRedirect('/app');
    expect($user->fresh()->google_id)->toBe('google-sub-1');
    $this->assertAuthenticatedAs($user->fresh(), 'web');
    expect(AuditEvent::query()->where('event', 'google_linked')->where('user_id', $user->id)->exists())->toBeTrue();
});

it('links an address with two-step sign-in after its code, and locks after five wrong tries', function () {
    $user = Fx::user(['email' => 'person@example.test']);
    [$secret] = accountsEnrolTotp($user);
    fakeGoogle();
    $this->get('/auth/google/callback');

    foreach (range(1, 5) as $_) {
        $this->post(route('auth.google.confirm.store'), ['code' => '111111'])->assertSee('That code is wrong');
    }
    $this->post(route('auth.google.confirm.store'), ['code' => accountsTotp($user, $secret)])->assertSee('Too many tries');
    expect($user->fresh()->google_id)->toBeNull()
        ->and(AuditEvent::query()->where('event', 'sign_in_locked')->exists())->toBeTrue();
    $this->assertGuest('web');
});

it('makes an account for a new Google address only when sign-up allows it', function (string $mode, bool $made) {
    app(SettingsRepository::class)->set('signup.mode', $mode);
    fakeGoogle(email: 'newcomer@example.test', name: 'New Comer');

    $response = googleSignUp($this);

    $user = User::query()->where('email', 'newcomer@example.test')->first();
    expect($user !== null)->toBe($made);
    if ($made) {
        $response->assertRedirect('/app');
        expect($user->google_id)->toBe('google-sub-1')->and($user->hasVerifiedEmail())->toBeTrue()->and($user->workspaces()->count())->toBe(1)
            ->and($user->adult_confirmed_at)->not->toBeNull();
        $this->assertAuthenticatedAs($user, 'web');
    } else {
        $response->assertStatus(422)->assertSee('No account uses this address');
        $this->assertGuest('web');
    }
})->with([
    'nobody' => [SignUp::NOBODY, false],
    'anyone' => [SignUp::ANYONE, true],
    'invited, without an invitation' => [SignUp::INVITED, false],
]);

it('makes an account for an invited Google address and joins the workspace', function () {
    app(SettingsRepository::class)->set('signup.mode', SignUp::INVITED);
    $owner = Fx::user();
    $workspace = Workspace::query()->findOrFail($owner->current_workspace_id);
    app(Invitations::class)->invite($workspace, $owner, 'newcomer@example.test', WorkspaceRole::Member);
    fakeGoogle(email: 'newcomer@example.test');

    googleSignUp($this)->assertRedirect('/app');

    $user = User::query()->where('email', 'newcomer@example.test')->firstOrFail();
    expect($workspace->roleOf($user))->toBe(WorkspaceRole::Member);
});

/*
 * Since 28 December 2026 EchoLedger is for people of 18 and over. Google says nothing about age, so a new Google address is
 * asked for one tick before its account is made; an account that is there signs in as before and is asked nothing.
 */
it('asks a new Google address for the tick "I am 18 or older" and makes no account without it', function () {
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    fakeGoogle(email: 'newcomer@example.test', name: 'New Comer');

    $this->get('/auth/google/callback')->assertRedirect(route('auth.google.adult'));
    $this->get(route('auth.google.adult'))->assertOk()->assertSee('Create your account')->assertSee('newcomer@example.test')->assertSee('I am 18 or older');
    $this->post(route('auth.google.adult.store'))->assertStatus(422)->assertSee('You must be 18 or older to make an account.');
    expect(User::query()->count())->toBe(0);
    $this->assertGuest('web');

    // The same page takes the tick afterwards, and once: nothing waits any more.
    $this->post(route('auth.google.adult.store'), ['adult' => '1'])->assertRedirect('/app');
    expect(User::query()->sole()->adult_confirmed_at)->not->toBeNull();
    auth('web')->logout();
    $this->post(route('auth.google.adult.store'), ['adult' => '1'])->assertRedirect(Filament::getPanel('app')->getLoginUrl());
    expect(User::query()->count())->toBe(1);
    $this->assertGuest('web');
});

it('goes back to the sign-in when no new Google address waits, or it waited more than 10 minutes', function () {
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    $login = Filament::getPanel('app')->getLoginUrl();
    $this->get(route('auth.google.adult'))->assertRedirect($login);
    $this->post(route('auth.google.adult.store'), ['adult' => '1'])->assertRedirect($login);

    fakeGoogle(email: 'newcomer@example.test');
    $this->get('/auth/google/callback')->assertRedirect(route('auth.google.adult'));
    $this->travel(11)->minutes();
    $this->get(route('auth.google.adult'))->assertRedirect($login);
    $this->post(route('auth.google.adult.store'), ['adult' => '1'])->assertRedirect($login);
    expect(User::query()->count())->toBe(0);
});

it('forgets the new Google address once its person goes back to the sign-in, so nobody after them makes its account', function (string $page) {
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    fakeGoogle(email: 'newcomer@example.test');
    $this->get('/auth/google/callback')->assertRedirect(route('auth.google.adult'));
    $this->get(route('auth.google.adult'))->assertOk()->assertSee('href="'.url('/app/login').'"', false);

    $this->get($page)->assertOk();

    $this->post(route('auth.google.adult.store'), ['adult' => '1'])->assertRedirect(Filament::getPanel('app')->getLoginUrl());
    expect(User::query()->count())->toBe(0);
})->with(['Cancel' => ['/app/login'], 'the sign-up page' => ['/app/register']]);

it('checks every gate again after the tick: sign-up that closed meanwhile, and an address that got an account', function () {
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    fakeGoogle(email: 'newcomer@example.test');
    $this->get('/auth/google/callback')->assertRedirect(route('auth.google.adult'));
    app(SettingsRepository::class)->set('signup.mode', SignUp::NOBODY);
    $this->post(route('auth.google.adult.store'), ['adult' => '1'])->assertStatus(422)->assertSee('No account uses this address');
    expect(User::query()->count())->toBe(0);

    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    $this->get('/auth/google/callback')->assertRedirect(route('auth.google.adult'));
    $other = Fx::user(['email' => 'newcomer@example.test']);
    // Linked only after that account's password, as from Google itself.
    $this->post(route('auth.google.adult.store'), ['adult' => '1'])->assertRedirect(route('auth.google.confirm'));
    expect($other->fresh()->google_id)->toBeNull();
    $this->assertGuest('web');
});

it('signs the person in when the button was pressed twice and the first press made the account meanwhile', function () {
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    fakeGoogle(email: 'newcomer@example.test');
    $this->get('/auth/google/callback')->assertRedirect(route('auth.google.adult'));
    // The other press saves its account after this one has looked for it: this one's insert meets it, goes back, and finds it.
    $first = null;
    $theFirstPress = function (): User {
        $user = Fx::user(['email' => 'newcomer@example.test']);
        $user->forceFill(['google_id' => 'google-sub-1'])->saveQuietly();

        return $user;
    };
    $met = false;
    User::creating(function (User $user) use (&$met, $theFirstPress): void {
        if (! $met && $user->google_id === 'google-sub-1') {
            $met = true;
            $theFirstPress();
        }
    });
    Event::listen(function (TransactionRolledBack $event) use (&$first, $theFirstPress): void {
        $first ??= $theFirstPress();
    });

    $this->post(route('auth.google.adult.store'), ['adult' => '1'])->assertRedirect('/app');

    $this->assertAuthenticatedAs($first, 'web');
    expect(User::query()->count())->toBe(1);
});

it('asks an account that is there for no tick, also one from before the tick', function () {
    $user = Fx::user(['email' => 'person@example.test']);
    $user->forceFill(['google_id' => 'google-sub-1'])->save();
    fakeGoogle();

    $this->get('/auth/google/callback')->assertRedirect('/app');

    $this->assertAuthenticatedAs($user, 'web');
    expect($user->fresh()->adult_confirmed_at)->toBeNull();
});

it('refuses a Google address Google has not verified', function () {
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    Fx::user(['email' => 'person@example.test']);
    fakeGoogle(verified: false);

    $this->get('/auth/google/callback')->assertStatus(422)->assertSee('not verified');
    $this->assertGuest('web');
    expect(User::query()->count())->toBe(1);
});

it('links and unlinks from the profile, never a Google account another account uses', function () {
    $user = Fx::user();
    $other = Fx::user();
    $other->forceFill(['google_id' => 'google-sub-taken'])->save();
    $this->actingAs($user, 'web');
    // Since QA-H03 a link needs "Confirm it's you" first (Accounts/WebAccountProofTest).
    WebProof::remember();

    fakeGoogle(id: 'google-sub-taken');
    $this->get('/auth/google/redirect?intent=link')->assertRedirect();
    $this->get('/auth/google/callback')->assertRedirect(url('/app/settings/security'));
    expect($user->fresh()->google_id)->toBeNull();

    fakeGoogle(id: 'google-sub-mine');
    $this->get('/auth/google/redirect?intent=link');
    $this->get('/auth/google/callback')->assertRedirect(url('/app/settings/security'));
    expect($user->fresh()->google_id)->toBe('google-sub-mine');

    $this->actingAs($user->fresh(), 'web');
    Livewire::test(EditProfile::class, ['subpage' => 'security'])->assertSee('Google sign-in')->assertSee('Connected')
        ->callAction('unlinkGoogle', ['proof' => 'password'])->assertNotified('Google unlinked');
    expect($user->fresh()->google_id)->toBeNull()
        ->and(AuditEvent::query()->where('event', 'google_unlinked')->exists())->toBeTrue();
});

it('throttles the Google routes per address (429)', function () {
    fakeGoogle();
    foreach (range(1, 20) as $_) {
        $this->get('/auth/google/redirect');
    }

    $this->get('/auth/google/redirect')->assertStatus(429)->assertHeader('Retry-After');
});

/*
 * Since the follow-up review: a Google sign-up passes every gate the email sign-up does, with its words: sign-up open to
 * the address (above), the allowed domains, no throwaway or reserved address, and the new accounts a day from one
 * network; one it makes counts towards them.
 */
it('makes no account from Google for an address the email sign-up refuses', function (array $settings, string $email) {
    app(SettingsRepository::class)->setMany(['signup.mode' => SignUp::ANYONE, ...$settings]);
    fakeGoogle(email: $email);

    $this->get('/auth/google/callback')->assertStatus(422)->assertSee('This email address cannot be used to sign up. Use your usual email address.');
    $this->assertGuest('web');
    expect(User::query()->where('email', $email)->exists())->toBeFalse();
})->with([
    'outside the allowed domains' => [['signup.allowed_domains' => ['company.example']], 'person@example.test'],
    'a throwaway address' => [[], 'person@mailinator.com'],
]);

it('makes no account from Google once the network made today\'s accounts, and counts the ones it makes', function () {
    app(SettingsRepository::class)->setMany(['signup.mode' => SignUp::ANYONE, 'signup.per_ip_day' => 1]);
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.40']);
    fakeGoogle('google-sub-first', 'first@example.test');
    googleSignUp($this)->assertRedirect('/app');
    auth('web')->logout();

    fakeGoogle('google-sub-second', 'second@example.test');
    googleSignUp($this)->assertStatus(422)->assertSee('Too many new accounts from this network today. Try again tomorrow.');
    $this->assertGuest('web');
    expect(User::query()->where('email', 'second@example.test')->exists())->toBeFalse()
        ->and(User::query()->where('email', 'first@example.test')->exists())->toBeTrue();
    // The Google one counted for the email sign-up as well.
    $this->postJson('/api/auth/code', ['email' => 'third@example.test'])->assertStatus(429)->assertJsonPath('code', 'sign_up_limit');
});
