<?php

declare(strict_types=1);

use App\Filament\Auth\Login;
use App\Http\Middleware\EnsureFreshStaffSignIn;
use App\Models\AuditEvent;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The admin panel opens on a sign-in from the last 12 hours (staff always give their two-step code to sign in). A browser
 * that "Keep me signed in" brought back signs in again first; the console stays open to it.
 */

/** A request that brings [$staff] back with the "Keep me signed in" cookie alone, as a browser after its session ended. */
function freshSignInRemembered($test, User $staff)
{
    $token = Str::random(60);
    $staff->forceFill(['remember_token' => $token])->save();

    return $test->withCookie(Auth::guard('web')->getRecallerName(), $staff->id.'|'.$token.'|'.$staff->getAuthPassword());
}

/** The notices the sign-in page put up, as "title · body". */
function freshSignInNotices(): array
{
    app(NotificationMailbox::class)->flush();
    $notices = new Notifications;
    $notices->mount();
    $notices->pullNotificationsFromSession();

    return $notices->notifications->map(fn ($n): string => trim($n->getTitle().' · '.$n->getBody(), ' ·'))->values()->all();
}

it('opens the admin panel after a sign-in, and asks for a new one after 12 hours', function () {
    $this->freezeTime();
    $staff = Fx::superAdmin();
    Auth::guard('web')->login($staff, true);

    $this->get('/admin')->assertOk();
    $this->travel(EnsureFreshStaffSignIn::HOURS)->hours();
    $this->get('/admin')->assertOk();

    $this->travel(2)->minutes();
    $this->get('/admin')->assertRedirect('/app/login');
    $this->assertGuest('web');
    Filament::setCurrentPanel('app');
    Livewire::test(Login::class);
    expect(freshSignInNotices())->toBe(['Sign in again to open the admin panel · The admin panel needs a sign-in with your two-step code from the last 12 hours.']);
});

it('asks a browser that "Keep me signed in" brought back to sign in again before the admin panel opens', function () {
    $staff = Fx::superAdmin();

    freshSignInRemembered($this, $staff)->get('/admin')->assertRedirect('/app/login');
    $this->assertGuest('web');
});

it('signs out only the browser it asks: "Keep me signed in" still brings the person\'s other browsers back to the console', function () {
    $staff = Fx::superAdmin(['consent_seen_at' => now()]);
    freshSignInRemembered($this, $staff)->get('/admin')->assertRedirect('/app/login');
    $token = $staff->remember_token;
    expect($staff->fresh()->remember_token)->toBe($token)
        ->and(AuditEvent::query()->where('user_id', $staff->id)->pluck('event')->all())->toContain('logout');

    // Another browser, with its own "Keep me signed in" cookie and no session.
    Auth::forgetGuards();
    $this->flushSession();
    $this->withCookie(Auth::guard('web')->getRecallerName(), $staff->id.'|'.$token.'|'.$staff->getAuthPassword())->get('/app')->assertSuccessful();
    $this->assertAuthenticatedAs($staff, 'web');
});

it('leaves the console open to a browser that "Keep me signed in" brought back', function () {
    $staff = Fx::superAdmin(['consent_seen_at' => now()]);

    freshSignInRemembered($this, $staff)->get('/app')->assertSuccessful();
    $this->assertAuthenticatedAs($staff, 'web');
});

it('asks a session that noted no sign-in, one from before this check, to sign in again', function () {
    $staff = Fx::superAdmin();
    $this->actingAs($staff);
    session()->forget(EnsureFreshStaffSignIn::SESSION);

    $this->get('/admin')->assertRedirect('/app/login');
    $this->assertGuest('web');
});

it('refuses an action of the admin panel instead of opening the sign-in page', function () {
    $staff = Fx::superAdmin();

    freshSignInRemembered($this, $staff)->withHeaders(['X-Livewire' => 'true'])->get('/admin')->assertForbidden();
    $this->assertGuest('web');
});
