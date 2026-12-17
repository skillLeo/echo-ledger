<?php

declare(strict_types=1);

use App\Filament\Auth\Login as AppLogin;
use App\Models\CaptureSession;
use App\Models\User;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cookie;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

beforeEach(function () {
    Filament::setCurrentPanel('app');
});

dataset('admin urls', [
    'dashboard' => ['/app'],
    'sessions list' => ['/app/sessions'],
    'clients list' => ['/app/clients'],
    'client create' => ['/app/clients/create'],
    'devices list' => ['/app/devices'],
    'settings' => ['/admin/settings'],
    'api credentials' => ['/admin/api-credentials'],
    'settings' => ['/app/settings'],
]);

it('shows the landing page at the site root, whose Sign in leads to the admin console', function () {
    $this->get('/')->assertOk()->assertSee('Sign in')->assertSee('href="'.url('/app').'"', false);
});

it('redirects a guest from the console page to the login page', function (string $url) {
    $this->get($url)->assertRedirect(route('filament.app.auth.login'));
})->with('admin urls');

it('redirects guests from a session detail page to the login page', function () {
    $session = CaptureSession::factory()->create();

    $this->get('/app/sessions/'.$session->id)->assertRedirect(route('filament.app.auth.login'));
});

it('renders the email first, then the password and Keep me signed in for an account (since v1.6)', function () {
    $html = $this->get('/app/login')->assertOk()->getContent();
    expect($html)->toContain('wire:model="data.email"')->not->toContain('="data.password"')->toContain('EchoLedger')->toContain('Continue');

    $this->makeAdmin(['email' => 'owner@example.test'], twoFactor: false);
    $this->panelComponent(AppLogin::class)->fillForm(['email' => 'owner@example.test'])->call('authenticate')
        ->assertSet('step', AppLogin::STEP_PASSWORD)
        // Since Filament 5.12 a password field that can be shown binds with .fill (no update on each key or blur).
        ->assertSeeHtml('wire:model.fill="data.password"')->assertSeeHtml('wire:model="data.remember"')->assertSee('Email me a code instead');
});

it('offers a show and hide control on the password field', function () {
    $this->makeAdmin(['email' => 'owner@example.test'], twoFactor: false);
    $html = $this->panelComponent(AppLogin::class)->fillForm(['email' => 'owner@example.test'])->call('authenticate')->html();

    expect($html)
        ->toContain('aria-label="Show password"')
        ->toContain('aria-label="Hide password"')
        ->toContain("x-bind:type=\"isPasswordRevealed ? 'text' : 'password'\"");
    // The field is a real password input until the control is used.
    expect($html)->toMatch('/<input[^>]*id="form\.password"[^>]*type="password"/');
});

it('offers no registration path while sign-up is off, and a password reset (since v1.5)', function () {
    $html = $this->get('/app/login')->assertOk()->getContent();
    expect($html)->not->toContain('/app/register');
    $this->get('/app/register')->assertNotFound();

    $this->makeAdmin(['email' => 'owner@example.test'], twoFactor: false);
    expect($this->panelComponent(AppLogin::class)->fillForm(['email' => 'owner@example.test'])->call('authenticate')->html())->toContain('password-reset');
});

it('signs a super admin in with the right credentials', function () {
    $admin = $this->makeAdmin(['email' => 'owner@example.test'], twoFactor: false);

    $this->panelComponent(Login::class)
        ->fillForm(['email' => 'owner@example.test', 'password' => 'password'])
        ->call('authenticate')
        ->assertHasNoFormErrors()
        ->assertRedirect();

    $this->assertAuthenticatedAs($admin);
    $this->get('/app')->assertOk();
});

it('rejects a wrong password and stays signed out', function () {
    $this->makeAdmin(['email' => 'owner@example.test'], twoFactor: false);

    $this->panelComponent(Login::class)
        ->fillForm(['email' => 'owner@example.test', 'password' => 'not-the-password'])
        ->call('authenticate')
        ->assertHasFormErrors(['email']);

    $this->assertGuest();
});

it('rejects an unknown email with the same message as a wrong password', function () {
    $this->makeAdmin(['email' => 'owner@example.test'], twoFactor: false);

    $wrongPassword = $this->panelComponent(Login::class)
        ->fillForm(['email' => 'owner@example.test', 'password' => 'bad'])
        ->call('authenticate')
        ->assertHasFormErrors(['email']);
    $unknown = $this->panelComponent(Login::class)
        ->fillForm(['email' => 'nobody@example.test', 'password' => 'bad'])
        ->call('authenticate')
        ->assertHasFormErrors(['email']);

    expect($unknown->errors()->get('data.email'))->toBe($wrongPassword->errors()->get('data.email'));
    $this->assertGuest();
});

it('requires both fields', function () {
    $this->panelComponent(Login::class)
        ->fillForm(['email' => '', 'password' => ''])
        ->call('authenticate')
        ->assertHasFormErrors(['email' => 'required', 'password' => 'required']);
});

it('rejects a malformed email address', function () {
    $this->panelComponent(Login::class)
        ->fillForm(['email' => 'not-an-email', 'password' => 'secret'])
        ->call('authenticate')
        ->assertHasFormErrors(['email' => 'email']);
});

it('refuses a regular, non-admin account even with the correct password', function () {
    $this->makeRegularUser(['email' => 'staff@example.test']);

    $this->panelComponent(Login::class)
        ->fillForm(['email' => 'staff@example.test', 'password' => 'password'])
        ->call('authenticate')
        ->assertHasFormErrors(['email']);

    $this->assertGuest();
});

it('does not reveal to a non-admin account that its password was correct', function () {
    $this->makeRegularUser(['email' => 'staff@example.test']);

    $correct = $this->panelComponent(Login::class)
        ->fillForm(['email' => 'staff@example.test', 'password' => 'password'])
        ->call('authenticate');
    $wrong = $this->panelComponent(Login::class)
        ->fillForm(['email' => 'staff@example.test', 'password' => 'wrong'])
        ->call('authenticate');

    expect($correct->errors()->get('data.email'))->toBe($wrong->errors()->get('data.email'));
});

it('denies a signed-in non-admin account access to the console', function () {
    $this->actingAs($this->makeRegularUser());

    $this->get('/app')->assertForbidden();
    $this->get('/app/sessions')->assertForbidden();
    $this->get('/admin/settings')->assertForbidden();
});

it('throttles repeated login attempts, even when the next password is right', function () {
    $this->makeAdmin(['email' => 'owner@example.test'], twoFactor: false);

    $login = $this->panelComponent(Login::class);
    foreach (range(1, 5) as $attempt) {
        $login->fillForm(['email' => 'owner@example.test', 'password' => 'wrong-'.$attempt])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);
    }

    $login->fillForm(['email' => 'owner@example.test', 'password' => 'password'])
        ->call('authenticate')
        ->assertNotified();

    $this->assertGuest();
});

it('only sets the remember-me cookie when the box is ticked', function () {
    $admin = $this->makeAdmin(['email' => 'owner@example.test', 'remember_token' => null], twoFactor: false);
    $recaller = auth()->guard('web')->getRecallerName();

    $this->panelComponent(Login::class)
        ->fillForm(['email' => 'owner@example.test', 'password' => 'password', 'remember' => false])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    expect(Cookie::hasQueued($recaller))->toBeFalse();
    expect($admin->fresh()->remember_token)->toBeNull();

    auth()->logout();
    Cookie::flushQueuedCookies();

    $this->panelComponent(Login::class)
        ->fillForm(['email' => 'owner@example.test', 'password' => 'password', 'remember' => true])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    expect(Cookie::hasQueued($recaller))->toBeTrue();
    expect($admin->fresh()->remember_token)->not->toBeEmpty();
});

it('sends an already signed-in admin straight to the console from the login page', function () {
    $this->signInAsAdmin();

    $this->get('/app/login')->assertRedirect();
});

it('signs the admin out and protects the console afterwards', function () {
    $admin = $this->signInAsAdmin();
    $this->get('/app')->assertOk();

    $this->post(route('filament.app.auth.logout'))->assertRedirect();

    $this->assertGuest();
    $this->get('/app')->assertRedirect(route('filament.app.auth.login'));
    expect(User::query()->find($admin->id))->not->toBeNull();
});

it('offers Settings and Sign out in the account menu', function () {
    $this->signInAsAdmin(['name' => 'Farah Khan']);

    $html = $this->get('/app')->assertOk()->getContent();

    expect($html)->toContain(route('filament.app.auth.profile'))
        ->toMatch('/<form[^>]*action="'.preg_quote(route('filament.app.auth.logout'), '/').'"[^>]*method="post"/i')
        ->toContain('Sign out');
});

it('rejects logout over GET', function () {
    $this->signInAsAdmin();

    $this->get('/app/logout')->assertStatus(405);
});
