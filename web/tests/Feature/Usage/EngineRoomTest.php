<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Settings;
use App\Models\Device;
use App\Models\SttGrant;
use App\Services\Accounts\WebProof;
use App\Services\SettingsRepository;
use App\Services\Usage\EngineRoom;
use App\Services\Usage\SttGrants;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\Feature\Admin\Support\AdminTestHelpers;

/**
 * How many live streams each engine has open now, for the whole account: captions, dictation, practices, Live Translate
 * and translated calls together. An engine takes only so many at the same time (Soniox 100) and refuses the next one at
 * its socket, so a start goes to the next engine before that, and a few places are kept for calls that are on.
 */
beforeEach(function () {
    app(SettingsRepository::class)->set(EngineRoom::SETTING, true);
    app(SettingsRepository::class)->set(EngineRoom::setting('soniox'), 10);
    app(SettingsRepository::class)->set(EngineRoom::RESERVE_SETTING, 2);
    $this->travelTo(now()->startOfMinute());
});

function roomGrant(string $provider, int $channels, bool $reports = true, int $seconds = 10800, string $kind = SttGrants::KIND_CAPTIONS): SttGrant
{
    return app(SttGrants::class)->note(Device::factory()->create(), $kind, 'live_captions', $provider, $channels, $seconds, $seconds + 60, $reports);
}

uses(AdminTestHelpers::class);

it('counts every kind of live stream of an engine together, and no other engine\'s', function () {
    roomGrant('soniox', 2);
    roomGrant('soniox', 1, kind: SttGrants::KIND_DICTATION);
    roomGrant('soniox', 1, kind: SttGrants::KIND_TRANSLATE);
    roomGrant('assemblyai', 2);

    expect(app(EngineRoom::class)->open('soniox'))->toBe(4)
        ->and(app(EngineRoom::class)->open('assemblyai'))->toBe(2);
});

it('gives the place back once the app has reported the stream, or it was charged, or its time is over', function () {
    $reported = roomGrant('soniox', 2);
    $charged = roomGrant('soniox', 2);
    roomGrant('soniox', 2, seconds: 600);
    expect(app(EngineRoom::class)->open('soniox'))->toBe(6);

    $reported->forceFill(['reported_at' => now()])->save();
    $charged->forceFill(['charged_at' => now()])->save();
    expect(app(EngineRoom::class)->open('soniox'))->toBe(2);

    // The engine itself ends the stream at its length; the minutes a late report may take are no open stream.
    $this->travel(600 + 60)->seconds();
    expect(app(EngineRoom::class)->open('soniox'))->toBe(0);
});

it('counts a stream of an app that never reports for a quarter of an hour only, so it cannot hold a place for hours', function () {
    roomGrant('soniox', 2, reports: false);
    $this->travel(EngineRoom::SILENT_APP_SECONDS - 1)->seconds();
    expect(app(EngineRoom::class)->open('soniox'))->toBe(2);

    $this->travel(1)->seconds();
    expect(app(EngineRoom::class)->open('soniox'))->toBe(0);
});

it('frees the places of an app that is gone after a quarter of an hour, also of one that reports every stream', function () {
    // A computer that was closed or switched off in the middle of its call: no report comes, and its grant runs for hours.
    $grant = roomGrant('soniox', 2);
    $this->travel(EngineRoom::SILENT_APP_SECONDS - 1)->seconds();
    expect(app(EngineRoom::class)->open('soniox'))->toBe(2);

    $this->travel(1)->seconds();
    expect($grant->fresh()->unsettled())->toBeTrue()
        ->and(app(EngineRoom::class)->open('soniox'))->toBe(0);
});

it('counts a long call to its end while its app is heard from, but never one that does not say when it ends', function () {
    $long = roomGrant('soniox', 2);
    $old = roomGrant('soniox', 2, reports: false);
    for ($minutes = 0; $minutes < 170; $minutes += 10) {
        $this->travel(10)->minutes();
        Device::query()->whereKey([$long->device_id, $old->device_id])->update(['last_seen_at' => now()]);
    }

    expect(app(EngineRoom::class)->open('soniox'))->toBe(2);
});

it('counts one stream of Live Translate for a device, however many keys it holds', function () {
    $device = Device::factory()->create();
    // The phone fetches its next key while its stream still runs on the one before.
    foreach ([$device, $device, Device::factory()->create()] as $holder) {
        app(SttGrants::class)->note($holder, SttGrants::KIND_TRANSLATE, 'watch_translate', 'soniox', 1, 600, 18600, true);
    }
    roomGrant('soniox', 2);

    expect(app(EngineRoom::class)->open('soniox'))->toBe(4);
});

it('takes a new start up to the limit less the reserve, and a call that is on up to the limit itself', function () {
    $room = app(EngineRoom::class);
    for ($i = 0; $i < 4; $i++) {
        roomGrant('soniox', 2);
    }

    expect($room->take('soniox', 2))->toBeNull()
        ->and($place = $room->take('soniox', 2, goesOn: true))->toBeString()
        ->and($room->take('soniox', 1, goesOn: true))->toBeNull();

    $room->giveBack('soniox', $place);
    expect($room->take('soniox', 1, goesOn: true))->toBeString();
});

it('never gives the last places to two starts in the same second: a place counts from when it is taken, not from its grant', function () {
    $room = app(EngineRoom::class);
    $places = array_filter(array_map(fn (): ?string => $room->take('soniox', 2), range(1, 7)));

    expect($places)->toHaveCount(4)->and($room->open('soniox'))->toBe(8);
});

it('lets as many calls start at the same time as the number in Admin leaves: a call has two sides', function (int $limit, int $calls) {
    app(SettingsRepository::class)->set(EngineRoom::setting('soniox'), $limit);
    $room = app(EngineRoom::class);
    $started = 0;
    while ($started < 200 && $room->take('soniox', 2) !== null) {
        $started++;
    }

    expect($started)->toBe($calls);
})->with(['Soniox\'s first limit' => [10, 4], 'what the customers\' server takes of the 100' => [70, 34], 'all of them' => [100, 49]]);

it('counts a stream once when its place has become a grant', function () {
    $room = app(EngineRoom::class);
    $place = $room->take('soniox', 2);
    roomGrant('soniox', 2);
    $room->giveBack('soniox', $place);

    expect($room->open('soniox'))->toBe(2);
});

it('frees a place whose start was lost on the way after its time, without anyone giving it back', function () {
    $room = app(EngineRoom::class);
    $room->take('soniox', 2);
    $this->travel(EngineRoom::PLACE_SECONDS)->seconds();

    expect($room->open('soniox'))->toBe(0);
});

it('has no limit for an engine without a number: it counts only how many start in a minute', function () {
    for ($i = 0; $i < 20; $i++) {
        roomGrant('assemblyai', 2);
    }

    expect(app(EngineRoom::class)->limit('assemblyai'))->toBeNull()
        ->and(app(EngineRoom::class)->take('assemblyai', 2))->toBeString();
});

it('reads a number that makes no sense as the engine\'s own, and never lets the reserve close an engine', function (mixed $stored, int $limit) {
    app(SettingsRepository::class)->set(EngineRoom::setting('soniox'), $stored);
    app(SettingsRepository::class)->set(EngineRoom::RESERVE_SETTING, 500);

    expect(app(EngineRoom::class)->limit('soniox'))->toBe($limit)
        ->and(app(EngineRoom::class)->take('soniox', 2))->toBeString();
})->with([[0, 70], [-3, 70], ['many', 70], [null, 70], ['4', 4], [2, 2], [200, 200]]);

it('leaves 30 of the 100 streams of our account to a server for our own tests, which it cannot see', function () {
    expect(EngineRoom::DEFAULTS['soniox'])->toBe(70)->toBe(config('madad.MA-14a.limits.soniox.streams') - 30)
        ->and(SettingsRepository::DEFAULTS[EngineRoom::setting('soniox')])->toBe(70)
        ->and(config('madad.MA-06a.open_streams'))->toBeLessThan(70);
});

it('never opens more than the number of a server for our own tests, whatever Admin says', function (bool $on) {
    app(SettingsRepository::class)->setMany([EngineRoom::SETTING => $on, EngineRoom::setting('soniox') => 100]);
    config(['echoledger.soniox_streams_at_most' => '30']);
    $room = app(EngineRoom::class);
    expect($room->on())->toBeTrue()->and($room->limit('soniox'))->toBe(30)->and($room->limit('assemblyai'))->toBeNull();

    $calls = array_filter(array_map(fn (): ?string => $room->take('soniox', 2), range(1, 60)));
    expect($calls)->toHaveCount(14)
        ->and($room->take('soniox', 2, goesOn: true))->toBeString()
        ->and($room->take('soniox', 1, goesOn: true))->toBeNull()
        ->and($room->open('soniox'))->toBe(30);

    // A lower number in Admin still counts.
    app(SettingsRepository::class)->set(EngineRoom::setting('soniox'), 20);
    expect($room->limit('soniox'))->toBe(20);
})->with(['the count is on' => true, 'the count is off' => false]);

it('lets nothing through at a server for our own tests whose number makes no sense, and has no such number by itself', function (mixed $number, ?int $cap) {
    expect(config('echoledger.soniox_streams_at_most'))->toBeNull();
    config(['echoledger.soniox_streams_at_most' => $number]);
    $room = app(EngineRoom::class);

    expect($room->cap('soniox'))->toBe($cap)->and($room->cap('assemblyai'))->toBeNull()
        ->and($room->take('soniox', 1) === null)->toBe($cap === 0);
})->with([['thirty', 0], ['-1', 0], ['0', 0], ['', null], [null, null], ['30', 30]]);

it('counts nothing and holds nobody back while it is off, which it is until somebody turns it on', function () {
    expect(SettingsRepository::DEFAULTS[EngineRoom::SETTING])->toBeFalse();
    app(SettingsRepository::class)->set(EngineRoom::SETTING, false);
    for ($i = 0; $i < 9; $i++) {
        roomGrant('soniox', 2);
    }

    expect(app(EngineRoom::class)->take('soniox', 2))->toBe(EngineRoom::NOT_COUNTED)
        ->and(app(EngineRoom::class)->open('soniox'))->toBe(18, 'Admin can still see how many are open');
});

it('remembers for a minute which engine refused a device, for that device only', function () {
    $room = app(EngineRoom::class);
    [$one, $other] = Device::factory()->count(2)->create()->all();
    $room->refused($one, 'soniox');

    expect($room->refusedLately($one, 'soniox'))->toBeTrue()
        ->and($room->refusedLately($one, 'assemblyai'))->toBeFalse()
        ->and($room->refusedLately($other, 'soniox'))->toBeFalse();

    $this->travel(EngineRoom::REFUSED_SECONDS)->seconds();
    expect($room->refusedLately($one, 'soniox'))->toBeFalse();
});

it('lets the start go on as today when the count itself cannot be asked', function () {
    // The wait for the count is real time.
    $this->travelBack();
    $room = app(EngineRoom::class);
    $lock = Cache::lock(EngineRoom::lockKey('soniox'), 60);
    expect($lock->get())->toBeTrue();

    try {
        expect($room->take('soniox', 2))->toBe(EngineRoom::NOT_COUNTED);
        $room->giveBack('soniox', EngineRoom::NOT_COUNTED);
        // A server for our own tests never takes a stream that it could not count.
        config(['echoledger.soniox_streams_at_most' => 30]);
        expect($room->take('soniox', 2))->toBeNull();
    } finally {
        $lock->release();
    }
});

it('takes the numbers from the Admin page, once the admin has confirmed who they are, and an empty one for AssemblyAI means no such limit', function () {
    $this->signInAsAdmin();
    app(SettingsRepository::class)->set(EngineRoom::SETTING, false);
    $page = Livewire::test(Settings::class)
        ->assertSet('data.count_open_streams', false)->assertSet('data.open_streams_soniox', 10)
        ->assertSet('data.open_streams_assemblyai', null)->assertSet('data.open_streams_reserve', 2)
        ->set('data.count_open_streams', true)->set('data.open_streams_soniox', 100)->set('data.open_streams_reserve', 4)
        ->call('save');
    $room = app(EngineRoom::class);
    expect($room->on())->toBeFalse()->and($room->limit('soniox'))->toBe(10);

    WebProof::remember();
    $page->call('save')->assertHasNoErrors();
    expect($room->on())->toBeTrue()->and($room->limit('soniox'))->toBe(100)->and($room->limit('assemblyai'))->toBeNull()->and($room->reserve())->toBe(4);
});
