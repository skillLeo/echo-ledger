<?php

declare(strict_types=1);

use App\Models\AuditEvent;
use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * echoledger:sign-out-everyone: for an incident, every account signed out of every browser, device and connected app.
 * A dry run without --apply; with it, it asks first and writes one audit line.
 */

/** Two people, each with a browser, a device and its token, a remember-me token, and one connected app. */
function signOutEveryoneSeed(): array
{
    config(['session.driver' => 'database']);
    $now = now();
    $client = (string) Str::uuid();
    DB::table('oauth_clients')->insert(['id' => $client, 'name' => 'Claude', 'redirect_uris' => '["https://example.test/cb"]', 'grant_types' => '["authorization_code","refresh_token"]', 'revoked' => false, 'created_at' => $now, 'updated_at' => $now]);
    $tokens = [];
    foreach (['a', 'b'] as $i => $letter) {
        $user = Fx::user();
        $user->forceFill(['remember_token' => Str::random(60)])->save();
        $tokens[] = Fx::token(Fx::device($user));
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $user->id, 'ip_address' => '192.0.2.'.($i + 1), 'user_agent' => 'test', 'payload' => '', 'last_activity' => $now->getTimestamp()]);
        DB::table('oauth_access_tokens')->insert(['id' => str_repeat($letter, 80), 'user_id' => $user->id, 'client_id' => $client, 'scopes' => '["mcp:use"]', 'revoked' => false, 'created_at' => $now, 'updated_at' => $now, 'expires_at' => $now->copy()->addHour()]);
        DB::table('oauth_refresh_tokens')->insert(['id' => str_repeat($letter, 79).'r', 'access_token_id' => str_repeat($letter, 80), 'revoked' => false, 'expires_at' => $now->copy()->addDays(30)]);
        DB::table('connected_apps')->insert(['user_id' => $user->id, 'client_id' => $client, 'created_at' => $now, 'updated_at' => $now]);
    }

    return $tokens;
}

it('only counts without --apply, and changes nothing when the question is answered no', function () {
    $tokens = signOutEveryoneSeed();

    $this->artisan('echoledger:sign-out-everyone')
        ->expectsOutput('Browser sessions: 2')
        ->expectsOutput('Remember-me tokens: 2')
        ->expectsOutput('Signed-in devices: 2')
        ->expectsOutput('Connected apps: 2')
        ->expectsOutput('Connector tokens: 2')
        ->expectsOutputToContain('Nothing changed')
        ->assertExitCode(0);
    $this->artisan('echoledger:sign-out-everyone', ['--apply' => true])
        ->expectsConfirmation('Sign every account out of every browser, device and connected app now?', 'no')
        ->expectsOutput('Nothing changed.')
        ->assertExitCode(1);

    expect(DB::table('sessions')->count())->toBe(2)
        ->and(PersonalAccessToken::query()->count())->toBe(2)
        ->and(User::query()->whereNotNull('remember_token')->count())->toBe(2)
        ->and(AuditEvent::query()->where('event', 'signed_out_everyone')->exists())->toBeFalse();
    $this->withToken($tokens[0])->getJson('/api/security')->assertOk();
});

it('signs every account out everywhere at once and writes one audit line', function () {
    $tokens = signOutEveryoneSeed();
    $recordings = DB::table('capture_sessions')->count();

    $this->artisan('echoledger:sign-out-everyone', ['--apply' => true])
        ->expectsConfirmation('Sign every account out of every browser, device and connected app now?', 'yes')
        ->expectsOutputToContain('Everyone signed out: 2 browsers, 2 devices, 2 connected apps')
        ->assertExitCode(0);

    expect(DB::table('sessions')->count())->toBe(0)
        ->and(User::query()->whereNotNull('remember_token')->count())->toBe(0)
        ->and(Device::query()->withoutGlobalScopes()->whereNull('signed_out_at')->count())->toBe(0)
        ->and(Device::query()->withoutGlobalScopes()->where('signed_out_by', 'admin')->count())->toBe(2)
        ->and(PersonalAccessToken::query()->count())->toBe(0)
        ->and(DB::table('oauth_access_tokens')->where('revoked', false)->count())->toBe(0)
        ->and(DB::table('oauth_refresh_tokens')->where('revoked', false)->count())->toBe(0)
        ->and(DB::table('connected_apps')->whereNull('disconnected_at')->count())->toBe(0)
        ->and(DB::table('capture_sessions')->count())->toBe($recordings)
        ->and(AuditEvent::query()->where('event', 'signed_out_everyone')->count())->toBe(1);
    foreach ($tokens as $token) {
        app('auth')->forgetGuards();
        $this->withToken($token)->getJson('/api/security')->assertUnauthorized();
    }
});
