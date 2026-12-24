<?php

declare(strict_types=1);

use App\Filament\Auth\Login;
use App\Models\AuditEvent;
use App\Services\Accounts\SignInGuard;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

// The console's password sign-in counts a try before checking it, and the sign-in's Failed event counts a wrong one:
// together they are one failure, so the lock is logged when the fifth wrong password closes the address.

beforeEach(function () {
    Filament::setCurrentPanel('app');
});

it('logs the console lock at the fifth wrong password, not the fourth', function () {
    $user = Fx::user(['email' => 'fifth-try@example.test']);
    $locks = fn (): int => AuditEvent::query()->where('event', 'sign_in_locked')->count();

    foreach (range(1, 4) as $i) {
        Livewire::test(Login::class)->fillForm(['email' => 'fifth-try@example.test', 'password' => 'wrong-password-'.$i])->call('authenticate');
    }
    expect($locks())->toBe(0)
        ->and(app(SignInGuard::class)->lockedFor('fifth-try@example.test'))->toBe(0);

    Livewire::test(Login::class)->fillForm(['email' => 'fifth-try@example.test', 'password' => 'wrong-password-5'])->call('authenticate');
    expect($locks())->toBe(1)
        ->and(app(SignInGuard::class)->lockedFor('fifth-try@example.test'))->toBeGreaterThan(0);

    // Refused while locked: no second log, and the right password does not get in either.
    Livewire::test(Login::class)->fillForm(['email' => 'fifth-try@example.test', 'password' => 'password'])->call('authenticate');
    expect($locks())->toBe(1)
        ->and(AuditEvent::query()->where('event', 'login_failed')->where('user_id', $user->id)->count())->toBe(5);
    $this->assertGuest();
});

it('logs the lock once when app failures and a console password make the fifth together', function () {
    Fx::user(['email' => 'mixed-tries@example.test']);
    foreach (range(1, 4) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])
            ->postJson('/api/auth/password', ['email' => 'mixed-tries@example.test', 'password' => 'wrong-password-'.$i, 'name' => 'Phone', 'platform' => 'android'])
            ->assertStatus(422);
    }
    expect(AuditEvent::query()->where('event', 'sign_in_locked')->count())->toBe(0);

    Livewire::test(Login::class)->fillForm(['email' => 'mixed-tries@example.test', 'password' => 'wrong-password-5'])->call('authenticate');

    expect(AuditEvent::query()->where('event', 'sign_in_locked')->count())->toBe(1);
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])
        ->postJson('/api/auth/password', ['email' => 'mixed-tries@example.test', 'password' => 'password', 'name' => 'Phone', 'platform' => 'android'])
        ->assertStatus(429)->assertJsonPath('code', 'too_many_attempts');
});

it('ends the request\'s hold on the count however the try settles', function () {
    Fx::user(['email' => 'hold@example.test']);
    $guard = app(SignInGuard::class);

    expect($guard->tryClaim('hold@example.test'))->toBeTrue()
        ->and($guard->holds('HOLD@example.test'))->toBeTrue();
    $guard->fail('hold@example.test');
    expect($guard->holds('hold@example.test'))->toBeFalse()
        ->and(RateLimiter::attempts('sign-in-failures:'.hash('sha256', 'hold@example.test')))->toBe(1);

    // Not held any more: the next failure counts on its own.
    $guard->fail('hold@example.test');
    expect(RateLimiter::attempts('sign-in-failures:'.hash('sha256', 'hold@example.test')))->toBe(2);

    $guard->tryClaim('hold@example.test');
    $guard->release('hold@example.test');
    expect($guard->holds('hold@example.test'))->toBeFalse()
        ->and(RateLimiter::attempts('sign-in-failures:'.hash('sha256', 'hold@example.test')))->toBe(2);
});
