<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Filament\Pages\LiveAssist\AssistSessions;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\UpgradeFlow;
use App\Models\AssistSession;
use App\Models\AssistUsage;
use App\Models\Device;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistTransport;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';

uses(ApiClient::class);

/*
 * What is left of the month's Call Assistant minutes while a call is on (docs/API_ASSIST.md "Plans"). Its own relay token
 * holds the rest of the AI budget, so that nothing else spends it meanwhile; but held is not used. Every place says the
 * month's minutes less what is used, the running call up to now: Plan & billing and Settings' overview, the sessions page,
 * the apps' meter and the card. What a token may use, and that a second call waits for the first, stays as it is.
 */

beforeEach(function () {
    assistRelaySetUp();
    Queue::fake();
    Filament::setCurrentPanel('app');
    // In the middle of a month, which starts again on 1 January.
    $this->travelTo(Carbon::parse('2026-12-15 08:00:00', 'UTC'));
});

/** [$device]'s own request to the API. */
function duringApi(object $test, Device $device): object
{
    return (fn () => $this->api(Fx::token($device)))->call($test);
}

/** Starts a call of [$device]'s person, or what [$with] says. */
function duringStart(object $test, Device $device, array $with = []): TestResponse
{
    return duringApi($test, $device)->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast', 'transports' => ['relay', 'http'], ...$with]);
}

/** An ended call of [$minutes] minutes, this morning. */
function duringEarlier(Device $device, int $minutes, bool $practice = false): AssistSession
{
    $at = now()->subHours(3);

    return AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id, 'mode' => 'fast', 'practice' => $practice,
        'platform' => 'desktop', 'status' => 'ended', 'started_at' => $at, 'last_token_at' => $at, 'ended_at' => $at->copy()->addMinutes($minutes), 'seconds_used' => $minutes * 60]);
}

/** Plan & billing's row of the Call Assistant for [$device]'s person. */
function duringMeter(Device $device): array
{
    SettingsContext::forget();

    return collect(UpgradeFlow::meters(new SettingsContext($device->user->fresh())))->firstWhere('id', 'plan.usage.live_assist');
}

/** A page of [$device]'s person's console as it reads. */
function duringPage(object $test, Device $device, string $url): string
{
    app('auth')->forgetGuards();
    SettingsContext::forget();
    $html = (string) $test->actingAs($device->user->fresh(), 'web')->get($url)->assertOk()->getContent();
    app('auth')->forgetGuards();

    return str_replace(["\u{2068}", "\u{2069}"], '', (string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES)));
}

it('says the real rest everywhere two minutes into a call, and that a call is running', function (string $plan, string $connection, int $earlier, string $left, string $percent, string $sessions, int $seconds) {
    app(SettingsRepository::class)->set('assist.connection', $connection);
    $device = assistPerson($plan);
    duringEarlier($device, $earlier);
    $id = duringStart($this, $device)->assertCreated()->json('session.id');
    $this->travel(2)->minutes();

    $meter = duringMeter($device);
    expect($meter['value'])->toBe($left)->and($meter['percent'].' %')->toBe($percent)->and($meter['tone'])->toBe('neutral')->and($meter['link'])->toBeNull()
        ->and($meter['line'])->toStartWith('Resets 1 Jan · A call is running now · Practice: ')->not->toContain('Used up')
        ->and($meter['label'])->toEndWith(', '.$left);
    foreach ([EditProfile::settingsUrl('plan'), '/app/settings'] as $url) {
        expect(duringPage($this, $device, $url))->toContain($left)->toContain('Resets 1 Jan · A call is running now · Practice: ')->not->toContain('Used up until')->not->toMatch('/\b0 of \d+ min left/');
    }
    expect(duringPage($this, $device, AssistSessions::getUrl(panel: 'app')))->toContain(oldNameNow($sessions));
    $sent = duringApi($this, $device)->getJson('/api/me/entitlements')->assertOk()->json('limits.assist_seconds');
    expect($sent['limit'] - $sent['used'])->toBe($seconds)
        ->and(duringApi($this, $device)->postJson("/api/assist/sessions/{$id}/token")->assertOk()->json('plan.seconds_left'))->toBe($seconds);

    // The next call gets what the page said, when this one is over.
    duringApi($this, $device)->postJson("/api/assist/sessions/{$id}/end")->assertOk();
    expect(duringMeter($device))->toMatchArray(['value' => $left])->and(duringMeter($device)['line'])->toStartWith('Resets 1 Jan · Practice: ');
    duringStart($this, $device)->assertCreated()->assertJsonPath('plan.seconds_left', $seconds);
})->with([
    'Free' => ['free', AssistTransport::RELAY, 5, '8 of 15 min left', '46 %', 'Live Assist: 8 min left', 480],
    'Pro' => ['pro', AssistTransport::RELAY, 33, '265 of 300 min left', '11 %', 'Live Assist: 4 h 25 min left', 15900],
    'Business' => ['business', AssistTransport::RELAY, 33, '565 of 600 min left', '5 %', 'Live Assist: 9 h 25 min left', 33900],
    'Pro in HTTP mode' => ['pro', AssistTransport::SHARED, 33, '265 of 300 min left', '11 %', 'Live Assist: 4 h 25 min left', 15900],
]);

it('says used up once the minutes or the AI money really are, also while the call runs on', function (bool $money) {
    $device = assistPerson('free');
    $id = duringStart($this, $device)->assertCreated()->json('session.id');
    $this->travel($money ? 2 : 13)->minutes();
    duringApi($this, $device)->postJson("/api/assist/sessions/{$id}/token")->assertOk();
    expect(duringMeter($device)['value'])->toBe($money ? '13 of 15 min left' : '2 of 15 min left');

    if ($money) {
        assistSpend($id, 0.25);
    } else {
        $this->travel(2)->minutes();
    }
    $meter = duringMeter($device);
    expect($meter['value'])->toBe('0 of 15 min left')->and($meter['line'])->toStartWith('Used up until 1 Jan. Captions keep working. · Practice: ')
        ->and($meter['percent'])->toBe(100)->and($meter['tone'])->toBe('danger');
    duringApi($this, $device)->postJson("/api/assist/sessions/{$id}/end")->assertOk();
    duringStart($this, $device)->assertStatus(402)->assertJsonPath('code', 'budget_exhausted');
})->with(['the 15 minutes' => false, 'the AI money' => true]);

it('says the real rest of Practice while a practice runs, and that it is on', function () {
    $device = assistPerson('pro');
    duringEarlier($device, 10, practice: true);
    $id = duringStart($this, $device, ['practice' => true])->assertCreated()->json('session.id');
    $this->travel(20)->minutes();
    duringApi($this, $device)->postJson("/api/assist/sessions/{$id}/token")->assertOk();

    expect(duringMeter($device))->toMatchArray(['value' => '300 of 300 min left', 'line' => 'Resets 1 Jan · Practice: 4 hours 30 minutes left · On now'])
        ->and(duringPage($this, $device, AssistSessions::getUrl(panel: 'app')))->toContain('Practice: 4 h 30 min left');

    duringApi($this, $device)->postJson("/api/assist/sessions/{$id}/end")->assertOk();
    expect(duringMeter($device)['line'])->toBe('Resets 1 Jan · Practice: 4 hours 30 minutes left');
});

it('counts a call up to now while its app may come back, and then to where its token ran out, as the next call gets it', function () {
    $device = assistPerson('pro');
    duringStart($this, $device)->assertCreated();
    $apps = fn (): int => intdiv(duringApi($this, $device)->getJson('/api/me/entitlements')->json('limits.assist_seconds.limit') - duringApi($this, $device)->getJson('/api/me/entitlements')->json('limits.assist_seconds.used'), 60);

    // For 20 minutes nobody knows whether the app comes back: the call counts on, the page says so, and a second one waits.
    foreach ([10 => 290, 16 => 284, 20 => 280] as $minute => $left) {
        $this->travelTo(Carbon::parse('2026-12-15 08:00:00', 'UTC')->addMinutes($minute));
        expect(duringMeter($device)['value'])->toBe("{$left} of 300 min left")->and(duringMeter($device)['line'])->toStartWith('Resets 1 Jan · A call is running now · ')->and($apps())->toBe($left);
        duringStart($this, $device)->assertStatus(409)->assertJsonPath('code', 'session_active');
    }

    // Then it is over where its token ran out, 15 minutes long, also before the job has ended it.
    $this->travel(1)->seconds();
    expect(duringMeter($device)['value'])->toBe('285 of 300 min left')->and(duringMeter($device)['line'])->toStartWith('Resets 1 Jan · Practice: ')->and($apps())->toBe(285)
        ->and(AssistSession::query()->withoutGlobalScopes()->sole()->status)->toBe('active');
    Artisan::call('assist:sweep');
    expect(AssistSession::query()->withoutGlobalScopes()->sole()->status)->toBe('ended')->and(duringMeter($device)['value'])->toBe('285 of 300 min left');
    duringStart($this, $device)->assertCreated()->assertJsonPath('plan.seconds_left', 285 * 60);
});

it('leaves the hold itself as it is: nothing else spends what the running call may', function () {
    $device = assistPerson('pro');
    duringEarlier($device, 33);
    duringStart($this, $device)->assertCreated();
    $this->travel(2)->minutes();
    $plans = app(AssistPlans::class);

    expect($plans->left($device->workspace_id, $device->user_id, false)['cents_left'])->toBe(0);
    duringMeter($device);
    expect($plans->left($device->workspace_id, $device->user_id, false)['cents_left'])->toBe(0)
        ->and(AssistUsage::query()->count())->toBe(0);
    duringStart($this, $device, ['platform' => 'android'])->assertStatus(409)->assertJsonPath('code', 'session_active');
    duringStart($this, $device, ['practice' => true])->assertStatus(409)->assertJsonPath('code', 'session_active');
});

it('reads in Urdu', function () {
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $device = assistPerson('pro');
    $device->user->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    duringEarlier($device, 33);
    duringStart($this, $device)->assertCreated();
    $this->travel(2)->minutes();
    app()->setLocale('ur');

    $page = duringPage($this, $device, EditProfile::settingsUrl('plan'));
    app()->setLocale('en');
    // The day first, then the call: the other way round it reads as if the call began again on that day.
    expect($page)->toContain('300 میں سے 265 منٹ باقی')->toContain('1 جنوری کو دوبارہ شروع ہوگا · ایک کال ابھی جاری ہے · ')->not->toContain('A call is running now');
});
