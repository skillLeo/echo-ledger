<?php

declare(strict_types=1);

use App\Models\Device;
use Illuminate\Console\Scheduling\Schedule;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
| A device's token stops working once the device is Expired: 90 days without a call, as the devices list shows it. The
| app then signs in again. Those tokens are removed every day.
*/

/** @return array{0: Device, 1: string} a device last seen [$daysAgo] days ago (null: never, made that long ago) */
function deviceSeen(object $test, ?int $daysAgo, ?int $madeDaysAgo = null): array
{
    [$device, $token] = $test->enroll();
    $device->forceFill([
        'last_seen_at' => $daysAgo === null ? null : now()->subDays($daysAgo),
        'created_at' => now()->subDays($madeDaysAgo ?? max(1, $daysAgo ?? 1)),
    ])->saveQuietly();

    return [$device->fresh(), $token];
}

it('keeps a device seen in the last 90 days working, and notes the call', function () {
    [$device, $token] = deviceSeen($this, 89);

    $this->asToken($token)->getJson('/api/config')->assertOk();
    expect($device->fresh()->last_seen_at->isToday())->toBeTrue();
});

it('refuses the token of a device 90 days without a call, or never seen in 90 days', function (?int $seen, int $made) {
    [, $token] = deviceSeen($this, $seen, $made);

    $this->asToken($token)->getJson('/api/config')->assertUnauthorized();
})->with([
    'last call 91 days ago' => [91, 200],
    'never called, made 91 days ago' => [null, 91],
]);

it('removes the tokens of Expired devices only, every day', function () {
    [$old] = deviceSeen($this, 91);
    [$recent, $token] = deviceSeen($this, 3);

    expect(Device::pruneExpiredTokens())->toBe(1)
        ->and(PersonalAccessToken::query()->where('tokenable_id', $old->id)->exists())->toBeFalse()
        ->and(PersonalAccessToken::query()->where('tokenable_id', $recent->id)->exists())->toBeTrue();
    $this->asToken($token)->getJson('/api/config')->assertOk();

    $event = collect(app(Schedule::class)->events())->first(fn ($e): bool => $e->description === 'prune-expired-device-tokens');
    expect($event)->not->toBeNull()->and($event->expression)->toBe('0 0 * * *');
});
