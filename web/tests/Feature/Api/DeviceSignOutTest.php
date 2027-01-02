<?php

declare(strict_types=1);

use App\Models\AuditEvent;
use App\Models\Device;
use App\Models\Plan;
use App\Models\Workspace;
use App\Services\PairingService;
use App\Services\SettingsRepository;
use App\Services\System\PlatformNotices;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| POST /api/devices/sign-out (docs/API.md): "Sign out" on a phone or a computer ends its sign-in here too. The app has
| signed out already when it sends this, perhaps days ago and without internet: a late message ends only the sign-in its
| own key belongs to.
*/

require_once dirname(__DIR__).'/Database/Support/meeting_saves.php';

uses(ApiClient::class);

beforeEach(function () {
    saveForEverybody($this);
    $this->ana = Fx::user();
    $this->laptop = Fx::device($this->ana, ['platform' => 'macos', 'name' => 'Laptop', 'install_id' => 'laptop-install-01']);
    $this->key = Fx::token($this->laptop);
});

afterEach(fn () => putBackWhatWasThere($this));

/** The same install signs in again, as [$person]: the new key. */
function laptopSignsInAgain(object $test, mixed $person = null): string
{
    $person ??= $test->ana;
    [, $token] = DB::transaction(fn () => app(PairingService::class)->createDevice((int) $person->current_workspace_id, $person->id,
        ['name' => 'Laptop', 'platform' => 'macos', 'install_id' => 'laptop-install-01'], null, null, 'password'));

    return $token->plainTextToken;
}

function laptopRow(object $test): Device
{
    return Device::query()->withoutGlobalScopes()->findOrFail($test->laptop->id);
}

it('ends the sign-in of the device that asks: its key is dead at once, its row stays as "Signed out by you"', function () {
    $recording = Fx::session($this->ana, $this->laptop);

    $this->api($this->key)->postJson('/api/devices/sign-out')->assertNoContent();

    $this->api($this->key)->getJson('/api/config')->assertUnauthorized();
    expect(laptopRow($this)->status())->toBe(Device::SIGNED_OUT)->and(laptopRow($this)->signed_out_by)->toBe('self')
        ->and($recording->fresh()->device_id)->toBe($this->laptop->id)
        ->and(AuditEvent::query()->where('event', 'device_signed_out')->where('user_id', $this->ana->id)->count())->toBe(1);
});

it('leaves the person\'s other devices and everybody else signed in', function () {
    $phone = Fx::token(Fx::device($this->ana));
    $stranger = Fx::token(Fx::device());

    $this->api($this->key)->postJson('/api/devices/sign-out')->assertNoContent();

    $this->api($phone)->getJson('/api/config')->assertOk();
    $this->api($stranger)->getJson('/api/config')->assertOk();
});

it('takes no device to sign out from the message: only the one the key belongs to', function () {
    $phone = Fx::device($this->ana);

    $this->api($this->key)->postJson('/api/devices/sign-out', ['id' => $phone->id, 'device_id' => $phone->id])->assertNoContent();

    expect($phone->fresh()->signed_out_at)->toBeNull()->and(laptopRow($this)->signed_out_at)->not->toBeNull();
});

it('gives the place in the plan back', function () {
    $code = app(PairingService::class)->createCode($this->ana);
    Plan::query()->whereKey(Workspace::query()->findOrFail($this->ana->current_workspace_id)->plan_id)->update(['max_devices' => 1]);
    $signIn = fn () => $this->api()->postJson('/api/devices/register', ['pairing_code' => $code, 'name' => 'New phone', 'platform' => 'android', 'install_id' => 'phone-install-001']);
    $signIn()->assertForbidden()->assertJsonPath('code', 'device_limit_reached');

    $this->api($this->key)->postJson('/api/devices/sign-out')->assertNoContent();

    $signIn()->assertCreated();
});

it('works where every other call is refused: a suspended account, maintenance, an app that is too old', function (Closure $make, int $status, string $code) {
    $make($this);
    $this->api($this->key)->getJson('/api/library')->assertStatus($status)->assertJsonPath('code', $code);

    $this->api($this->key)->postJson('/api/devices/sign-out')->assertNoContent();

    expect(laptopRow($this)->signed_out_at)->not->toBeNull()->and($this->laptop->tokens()->count())->toBe(0);
})->with([
    'suspended' => [fn (object $test) => $test->ana->forceFill(['suspended_at' => now()])->save(), 403, 'account_suspended'],
    'maintenance' => [fn () => app(SettingsRepository::class)->set(PlatformNotices::MAINTENANCE, ['on' => true, 'message' => 'Moving.', 'until' => null]), 503, 'maintenance'],
    'too old' => [function (object $test): void {
        $test->laptop->forceFill(['app_version' => '1.0.0'])->save();
        app(SettingsRepository::class)->setMany([PlatformNotices::VERSIONS => ['macos' => '2.0.0'], PlatformNotices::REFUSE_OLDER => true]);
    }, 426, 'update_required'],
]);

it('answers a key that is over with 401, as every address does, and changes nothing', function () {
    $this->api($this->key)->postJson('/api/devices/sign-out')->assertNoContent();
    $at = laptopRow($this)->signed_out_at;
    $this->travel(1)->hours();

    $this->api($this->key)->postJson('/api/devices/sign-out')->assertUnauthorized();
    $this->api()->postJson('/api/devices/sign-out')->assertUnauthorized();

    expect(laptopRow($this)->signed_out_at->equalTo($at))->toBeTrue()
        ->and(AuditEvent::query()->where('event', 'device_signed_out')->count())->toBe(1);
});

it('does not count the message as a visit: a device nobody uses still runs out after 90 days', function () {
    $this->laptop->forceFill(['last_seen_at' => $seen = now()->subDays(80)->startOfSecond()])->save();

    $this->api($this->key)->postJson('/api/devices/sign-out')->assertNoContent();

    expect(laptopRow($this)->last_seen_at->equalTo($seen))->toBeTrue();
});

describe('a message that comes late', function () {
    it('never ends the new sign-in of the same device', function () {
        $new = laptopSignsInAgain($this);

        $this->api($this->key)->postJson('/api/devices/sign-out')->assertUnauthorized();

        $this->api($new)->getJson('/api/config')->assertOk();
        expect(laptopRow($this)->signed_out_at)->toBeNull();
    });

    it('never ends it either when both meet: the key was still good when the message came in', function () {
        $new = null;
        $happened = meanwhile('/^select .* from personal_access_tokens/', function () use (&$new): void {
            $new = laptopSignsInAgain($this);
        });

        $this->api($this->key)->postJson('/api/devices/sign-out');

        expect($happened())->toBe(1)->and(laptopRow($this)->signed_out_at)->toBeNull();
        $this->api($new)->getJson('/api/config')->assertOk();
        expect(AuditEvent::query()->where('event', 'device_signed_out')->count())->toBe(0);
    });

    it('ends the first person\'s sign-in, not that of the next person on the same computer', function () {
        $ben = Fx::user();
        $bens = laptopSignsInAgain($this, $ben);

        $this->api($this->key)->postJson('/api/devices/sign-out')->assertNoContent();

        $this->api($bens)->getJson('/api/config')->assertOk();
        expect(laptopRow($this)->signed_out_at)->not->toBeNull()
            ->and(Device::query()->withoutGlobalScopes()->where('user_id', $ben->id)->sole()->signed_out_at)->toBeNull();
    });

    it('has nothing left to do when the device was removed from the list at that moment', function () {
        $happened = meanwhile('/^select .* from workspaces .*where .*id.* limit 1 for update$|^select id from workspaces/', fn () => Device::query()->withoutGlobalScopes()->findOrFail($this->laptop->id)->delete());

        $this->api($this->key)->postJson('/api/devices/sign-out')->assertNoContent();

        expect($happened())->toBe(1)->and(Device::query()->withoutGlobalScopes()->whereKey($this->laptop->id)->exists())->toBeFalse();
    });
});
