<?php

declare(strict_types=1);

use App\Models\AssistSession;
use App\Services\Assist\AssistPlans;
use App\Services\SettingsRepository;
use App\Services\Usage\UsagePeriod;
use Illuminate\Support\Carbon;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| PR-H02 and PR-H09, the server's half for the apps: GET /api/me/entitlements gains limits.assist_seconds (the month's
| live Live Assist allowance in seconds, what is used of it and when it starts again), and GET /api/config gains
| support.whatsapp and support.whatsapp_url (config/support.php; both null when the setting is empty).
*/

uses(ApiClient::class);

beforeEach(function () {
    $this->person = Fx::user();
    $this->device = Fx::device($this->person);
    $this->token = Fx::token($this->device);
});

it('gives the month\'s live assist seconds, what is used of them and when they start again', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-18 10:00:00', 'UTC'));
    app(SettingsRepository::class)->set('display.timezone', 'Asia/Karachi');
    $allowance = app(AssistPlans::class)->allowance($this->device->workspace_id, false)['seconds'];
    expect($allowance)->toBeGreaterThan(600);

    AssistSession::query()->create(['workspace_id' => $this->device->workspace_id, 'user_id' => $this->person->id, 'mode' => 'fast', 'practice' => false,
        'platform' => 'android', 'status' => 'ended', 'started_at' => now()->subMinutes(20), 'ended_at' => now()->subMinutes(10), 'seconds_used' => 600]);
    // Practice has its own allowance: it never counts here.
    AssistSession::query()->create(['workspace_id' => $this->device->workspace_id, 'user_id' => $this->person->id, 'mode' => 'fast', 'practice' => true,
        'platform' => 'android', 'status' => 'ended', 'started_at' => now()->subMinutes(9), 'ended_at' => now()->subMinutes(5), 'seconds_used' => 240]);

    $this->api($this->token)->getJson('/api/me/entitlements')->assertOk()
        ->assertJsonPath('limits.assist_seconds.limit', $allowance)
        ->assertJsonPath('limits.assist_seconds.used', 600)
        ->assertJsonPath('limits.assist_seconds.resets_at', '2027-01-01T00:00:00+05:00');
});

it('starts minutes and Live Assist again at the same moment, in the console\'s time zone where their months are counted', function () {
    // 30 Nov 23:00 UTC: already December in Karachi, still November in New York.
    Carbon::setTestNow(Carbon::parse('2026-11-30 23:00:00', 'UTC'));
    app(SettingsRepository::class)->set('display.timezone', 'America/New_York');

    $limits = $this->api($this->token)->getJson('/api/me/entitlements')->assertOk()->json('limits');

    expect($limits['monthly_minutes']['resets_at'])->toBe('2026-12-01T00:00:00-05:00')
        ->and($limits['assist_seconds']['resets_at'])->toBe($limits['monthly_minutes']['resets_at'])
        ->and(Carbon::parse($limits['monthly_minutes']['resets_at'])->equalTo(UsagePeriod::current(app(SettingsRepository::class))['end']))->toBeTrue();
});

it('sends no limit for the super admin, with the seconds really used, and keeps a customer\'s', function () {
    // Mid-month, so the session that began 4 h ago is still in this month.
    Carbon::setTestNow(Carbon::parse('2026-12-18 10:00:00', 'UTC'));
    $admin = Fx::superAdmin();
    $device = Fx::device($admin);
    AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $admin->id, 'mode' => 'fast', 'practice' => false,
        'platform' => 'android', 'status' => 'ended', 'started_at' => now()->subHours(4), 'ended_at' => now()->subMinutes(5), 'seconds_used' => 3 * 3600 + 900]);

    $this->api(Fx::token($device))->getJson('/api/me/entitlements')->assertOk()
        ->assertJsonPath('limits.assist_seconds.limit', null)
        ->assertJsonPath('limits.assist_seconds.used', 3 * 3600 + 900);

    $allowance = app(AssistPlans::class)->allowance($this->device->workspace_id, false)['seconds'];
    $this->api($this->token)->getJson('/api/me/entitlements')->assertOk()
        ->assertJsonPath('limits.assist_seconds.limit', $allowance)
        ->assertJsonPath('limits.assist_seconds.used', 0);
});

it('never says more was used than the allowance', function () {
    // Mid-month, so the session that began 5 minutes ago is still in this month.
    Carbon::setTestNow(Carbon::parse('2026-12-18 10:00:00', 'UTC'));
    $allowance = app(AssistPlans::class)->allowance($this->device->workspace_id, false)['seconds'];
    AssistSession::query()->create(['workspace_id' => $this->device->workspace_id, 'user_id' => $this->person->id, 'mode' => 'fast', 'practice' => false,
        'platform' => 'android', 'status' => 'ended', 'started_at' => now()->subMinutes(5), 'ended_at' => now(), 'seconds_used' => $allowance + 500]);

    $this->api($this->token)->getJson('/api/me/entitlements')->assertOk()
        ->assertJsonPath('limits.assist_seconds.used', $allowance);
});

it('counts only this person\'s sessions', function () {
    $other = Fx::device(Fx::user());
    AssistSession::query()->create(['workspace_id' => $other->workspace_id, 'user_id' => $other->user_id, 'mode' => 'fast', 'practice' => false,
        'platform' => 'android', 'status' => 'ended', 'started_at' => now()->subMinutes(5), 'ended_at' => now(), 'seconds_used' => 300]);

    $this->api($this->token)->getJson('/api/me/entitlements')->assertOk()->assertJsonPath('limits.assist_seconds.used', 0);
});

it('gives the WhatsApp support number and its wa.me link in the config', function () {
    $this->api($this->token)->getJson('/api/config')->assertOk()
        ->assertJsonPath('support.whatsapp', '+92 310 1111571')
        ->assertJsonPath('support.whatsapp_url', 'https://wa.me/923101111571');
});

it('gives another number as digits only in the link', function () {
    config(['support.whatsapp' => '+44 (20) 7946-0018']);

    $this->api($this->token)->getJson('/api/config')->assertOk()
        ->assertJsonPath('support.whatsapp', '+44 (20) 7946-0018')
        ->assertJsonPath('support.whatsapp_url', 'https://wa.me/442079460018');
});

it('gives both as null when the setting is empty', function (?string $empty) {
    config(['support.whatsapp' => $empty]);

    $this->api($this->token)->getJson('/api/config')->assertOk()
        ->assertJsonPath('support', ['whatsapp' => null, 'whatsapp_url' => null]);
})->with(['empty' => [''], 'spaces' => ['   '], 'null' => [null], 'no digits' => ['call us']]);
