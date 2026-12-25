<?php

declare(strict_types=1);

use App\Exceptions\ApiExceptionRenderer;
use App\Http\Middleware\RecordAppVersion;
use App\Models\Device;
use App\Services\Storage\StorageAccount;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\Feature\Storage\Support\StorageFixtures as St;

/*
| 2.0.0-ao (docs/API.md "Conventions"): the apps send `X-App-Version` on every call. A device updated in place has its
| stored app version follow it (at most one write per device every ten minutes, only when it changed), and the
| storage-full answer follows the header at once: 507 storage_full from 2.2.0, the 403 its version knows before.
*/

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    Filament::setCurrentPanel('app');
    Mail::fake();
});
afterEach(fn () => Fx::cleanupDisks());

/** A clean device call: the token and, unless null, [$version] as the app's header. */
function asApp(object $test, string $token, ?string $version): object
{
    app('auth')->forgetGuards(); // the guard keeps the device it resolved for the whole application instance

    return $test->flushHeaders()->withToken($token)->withHeaders($version === null ? [] : ['X-App-Version' => $version]);
}

/** GET /api/config with [$version] as the app's header (null sends none). */
function configWithVersion(object $test, string $token, ?string $version): TestResponse
{
    return asApp($test, $token, $version)->getJson('/api/config')->assertOk();
}

/** An upload of 4 KB by the device behind [$token] with [$version] as the app's header. */
function uploadWithVersion(object $test, string $token, ?string $version): TestResponse
{
    return asApp($test, $token, $version)->postJson('/api/sessions', Fx::sessionPayload(['artifacts' => [Fx::artifact(['size_bytes' => 4096])]]));
}

/** Runs [$call] and counts the updates of a device's app version it made. */
function appVersionWrites(callable $call): int
{
    $writes = 0;
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (str_starts_with(plainSql(strtolower($query->sql)), 'update devices ') && str_contains($query->sql, 'app_version')) {
            $writes++;
        }
    });
    $call();

    return $writes;
}

it('updates the device\'s app version from the header of an app updated in place', function () {
    $device = Fx::device(null, ['app_version' => '2.1.0']);

    configWithVersion($this, Fx::token($device), '2.2.0');

    expect($device->fresh()->app_version)->toBe('2.2.0');
});

it('does not write when the header names the version already stored, or when there is no header', function () {
    $device = Fx::device(null, ['app_version' => '2.2.0']);
    $token = Fx::token($device);

    $writes = appVersionWrites(function () use ($token): void {
        configWithVersion($this, $token, '2.2.0');
        configWithVersion($this, $token, null);
    });

    expect($writes)->toBe(0)
        ->and(Cache::has(RecordAppVersion::cacheKey($device)))->toBeFalse()
        ->and($device->fresh()->app_version)->toBe('2.2.0');
});

it('writes a change at most once every ten minutes, while the storage answer follows the header at once', function () {
    $user = Fx::user();
    $device = Fx::device($user, ['app_version' => '2.1.0']);
    St::plan($user, 10);
    $token = Fx::token($device);

    configWithVersion($this, $token, '2.1.5');
    expect($device->fresh()->app_version)->toBe('2.1.5');

    // A second change within ten minutes is not written, but the answer already follows the header.
    $this->travel(5)->minutes();
    $writes = appVersionWrites(fn () => uploadWithVersion($this, $token, '2.2.0')->assertStatus(507)->assertJsonPath('code', 'storage_full'));
    expect($writes)->toBe(0)->and($device->fresh()->app_version)->toBe('2.1.5');

    // After ten minutes it is.
    $this->travel(6)->minutes();
    configWithVersion($this, $token, '2.2.0');
    expect($device->fresh()->app_version)->toBe('2.2.0');
});

it('ignores a header that is not a version', function (string $header) {
    $user = Fx::user();
    $device = Fx::device($user, ['app_version' => '2.1.0']);
    St::plan($user, 10);
    $token = Fx::token($device);

    configWithVersion($this, $token, $header);
    uploadWithVersion($this, $token, $header)->assertForbidden()->assertJsonPath('code', 'limit_reached');

    expect($device->fresh()->app_version)->toBe('2.1.0')
        ->and(Cache::has(RecordAppVersion::cacheKey($device)))->toBeFalse();
})->with([
    'word' => ['latest'],
    'one number' => ['3'],
    'prefixed' => ['v2.2.0'],
    'spaces' => ['2.2.0 beta'],
    'markup' => ['2.2.0<b>'],
    'too long' => ['2.2.0-'.str_repeat('a', 27)],
]);

it('takes a version with a suffix, up to 32 characters', function () {
    $device = Fx::device(null, ['app_version' => '2.1.0']);
    $version = '2.2.0-beta.1+'.str_repeat('a', 19);
    expect(strlen($version))->toBe(32);

    configWithVersion($this, Fx::token($device), $version);

    expect($device->fresh()->app_version)->toBe($version);
});

it('answers an upload at full storage by the header\'s version, not the stored one', function (string $stored, string $header, int $status, string $code) {
    $user = Fx::user();
    $device = Fx::device($user, ['app_version' => $stored]);
    St::plan($user, 10);

    uploadWithVersion($this, Fx::token($device), $header)->assertStatus($status)
        ->assertJson(['code' => $code, 'message' => StorageAccount::FULL_MESSAGE, 'limit' => 'storage_bytes']);
})->with([
    'updated to 2.2.0' => ['2.1.0', '2.2.0', 507, 'storage_full'],
    'still 2.1.0' => ['2.1.0', '2.1.0', 403, 'limit_reached'],
    'back to 2.1.0' => ['2.2.0', '2.1.0', 403, 'limit_reached'],
]);

it('leaves the console and browser pages as they were', function () {
    $person = Fx::user();
    $request = Request::create('/api/sessions', 'POST', server: ['HTTP_X_APP_VERSION' => '2.1.0']);
    $request->setUserResolver(fn () => $person);

    // A signed-in person in a browser is no device: the header neither writes nor changes the storage answer.
    $response = (new RecordAppVersion)->handle($request, fn (): Response => new Response('ok'));
    expect($response->getContent())->toBe('ok')
        ->and(ApiExceptionRenderer::knowsStorageFull($request))->toBeTrue()
        ->and(Device::query()->withoutGlobalScopes()->count())->toBe(0);

    // A request link's page: no one signed in.
    $visitor = Request::create('/api/sessions', 'POST', server: ['HTTP_X_APP_VERSION' => '2.1.0']);
    expect(ApiExceptionRenderer::knowsStorageFull($visitor))->toBeTrue();
});

it('never fails the call when the version cannot be kept', function () {
    $device = Fx::device(null, ['app_version' => '2.1.0']);
    $token = Fx::token($device);
    config(['logging.default' => 'null']); // the refused write is reported; keep it out of the shared log file
    DB::unprepared("CREATE TRIGGER refuse_app_version BEFORE UPDATE OF app_version ON devices BEGIN SELECT RAISE(ABORT, 'refused'); END");

    configWithVersion($this, $token, '2.2.0');

    expect($device->fresh()->app_version)->toBe('2.1.0');
})->skip(fn (): bool => ! onSqlite(), 'refuses the write with a trigger in SQLite\'s own words');
