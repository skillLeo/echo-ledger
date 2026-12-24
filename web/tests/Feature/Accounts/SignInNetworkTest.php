<?php

declare(strict_types=1);

use App\Exceptions\ApiError;
use App\Filament\Auth\Login;
use App\Services\Accounts\EmailCodes;
use App\Services\Accounts\SignInNetwork;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

// The apps' sign-in counts the same networks as the console (SignInNetwork): an IPv4 address as it is, an IPv6
// address by its /64, with one budget of lookups and wrong passwords for both.

beforeEach(function () {
    Filament::setCurrentPanel('app');
    Mail::fake();
});

/** The apps' password sign-in of [$email] from [$ip]. */
function signInNetworkApp(mixed $test, string $email, string $password, string $ip = '127.0.0.1'): mixed
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/api/auth/password', ['email' => $email, 'password' => $password, 'name' => 'Phone', 'platform' => 'android']);
}

/** Wrong passwords for person1… from [$ips] in turn, five a minute as the route allows. */
function signInNetworkWrongPasswords(mixed $test, int $count, array $ips, int $first = 1): void
{
    foreach (range($first, $first + $count - 1) as $n => $i) {
        if ($n > 0 && $n % 5 === 0) {
            $test->travel(61)->seconds();
        }
        signInNetworkApp($test, "person{$i}@example.test", 'wrong-password', $ips[$n % count($ips)])->assertStatus(422)
            ->assertJsonPath('code', 'invalid_credentials');
    }
    $test->travel(61)->seconds();
}

function signInNetworkPeople(int $count): void
{
    foreach (range(1, $count) as $i) {
        Fx::user(['email' => "person{$i}@example.test", 'password' => 'correct-password-123']);
    }
}

it('shares one network\'s wrong passwords between the apps and the console', function () {
    signInNetworkPeople(SignInNetwork::WRONG_PASSWORDS + 1);
    $half = intdiv(SignInNetwork::WRONG_PASSWORDS, 2);
    signInNetworkWrongPasswords($this, $half, ['127.0.0.1']);
    foreach (range($half + 1, SignInNetwork::WRONG_PASSWORDS) as $i) {
        Livewire::test(Login::class)->fillForm(['email' => "person{$i}@example.test", 'password' => 'wrong-password'])->call('authenticate')
            ->assertHasFormErrors(['email']);
    }

    $last = 'person'.(SignInNetwork::WRONG_PASSWORDS + 1).'@example.test';
    signInNetworkApp($this, $last, 'correct-password-123')->assertStatus(429)->assertJsonPath('code', 'too_many_attempts')->assertHeader('Retry-After');
    // The network's first wrong password was 2 minutes 2 seconds ago (signInNetworkWrongPasswords): 13 of its 15 minutes left.
    Livewire::test(Login::class)->fillForm(['email' => $last, 'password' => 'correct-password-123'])->call('authenticate')
        ->assertNotified('Too many failed sign-ins. Try again in 13 minutes.');

    $this->travel(16)->minutes();
    signInNetworkApp($this, $last, 'correct-password-123')->assertCreated();
});

it('counts two IPv6 addresses in one /64 as one network in the apps, and another /64 apart', function () {
    signInNetworkPeople(SignInNetwork::WRONG_PASSWORDS + 1);
    signInNetworkWrongPasswords($this, SignInNetwork::WRONG_PASSWORDS, ['2001:db8:1:2::1', '2001:db8:1:2:ffff::9']);
    $last = 'person'.(SignInNetwork::WRONG_PASSWORDS + 1).'@example.test';

    signInNetworkApp($this, $last, 'correct-password-123', '2001:db8:1:2::abcd')->assertStatus(429)->assertJsonPath('code', 'too_many_attempts');
    signInNetworkApp($this, $last, 'correct-password-123', '2001:db8:1:3::1')->assertCreated();
});

it('gives the place back when the apps\' password was right', function () {
    signInNetworkPeople(1);
    signInNetworkApp($this, 'person1@example.test', 'correct-password-123')->assertCreated();

    expect(RateLimiter::attempts(SignInNetwork::key('wrong-passwords', '127.0.0.1')))->toBe(0);
});

it('keys the apps\' per-minute sign-in limit by the /64 too', function () {
    signInNetworkPeople(6);
    foreach (range(1, 5) as $i) {
        signInNetworkApp($this, "person{$i}@example.test", 'wrong-password', "2001:db8:1:2::{$i}")->assertStatus(422);
    }

    signInNetworkApp($this, 'person6@example.test', 'correct-password-123', '2001:db8:1:2::6')->assertStatus(429);
    signInNetworkApp($this, 'person6@example.test', 'correct-password-123', '2001:db8:1:3::6')->assertCreated();
});

it('shares one network\'s hour of address lookups between the apps and the console', function () {
    Fx::user(['email' => 'person1@example.test', 'password' => 'correct-password-123']);
    $key = SignInNetwork::key('lookups', '127.0.0.1');
    foreach (range(1, SignInNetwork::LOOKUPS_PER_HOUR - 1) as $i) {
        RateLimiter::hit($key, 3600);
    }

    $this->postJson('/api/auth/start', ['email' => 'person1@example.test'])->assertOk();
    $this->postJson('/api/auth/start', ['email' => 'person1@example.test'])->assertStatus(429)->assertJsonPath('code', 'rate_limited');
    Livewire::test(Login::class)->fillForm(['email' => 'person1@example.test'])->call('authenticate')
        ->assertSet('step', Login::STEP_EMAIL)->assertNotified('Too many tries. Try again in 60 minutes.');
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->postJson('/api/auth/start', ['email' => 'person1@example.test'])->assertOk();
});

it('counts asking for a code as a lookup too, the same for an account and a new address', function () {
    Fx::user(['email' => 'person1@example.test', 'password' => 'correct-password-123']);
    $key = SignInNetwork::key('lookups', '127.0.0.1');
    $this->postJson('/api/auth/code', ['email' => 'person1@example.test'])->assertStatus(202);
    expect(RateLimiter::attempts($key))->toBe(1);

    foreach (range(2, SignInNetwork::LOOKUPS_PER_HOUR) as $i) {
        RateLimiter::hit($key, 3600);
    }
    $this->travel(61)->seconds();
    $this->postJson('/api/auth/code', ['email' => 'person1@example.test'])->assertStatus(429)->assertJsonPath('code', 'rate_limited');
    $this->postJson('/api/auth/code', ['email' => 'nobody.yet@example.test'])->assertStatus(429)->assertJsonPath('code', 'rate_limited');
});

it('counts the codes asked for by one network, an IPv6 address by its /64', function () {
    signInNetworkPeople(EmailCodes::PER_IP_HOUR + 1);
    $codes = app(EmailCodes::class);
    foreach (range(1, EmailCodes::PER_IP_HOUR) as $i) {
        $codes->send("person{$i}@example.test", null, "2001:db8:1:2::{$i}");
    }

    expect(fn () => $codes->send('person'.(EmailCodes::PER_IP_HOUR + 1).'@example.test', null, '2001:db8:1:2:aaaa::1'))
        ->toThrow(fn (ApiError $e) => expect($e->apiCode())->toBe('too_many_attempts'));
    $codes->send('person'.(EmailCodes::PER_IP_HOUR + 1).'@example.test', null, '2001:db8:1:3::1');
});
