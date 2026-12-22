<?php

declare(strict_types=1);

use App\Models\AssistSession;
use App\Models\AssistUsage;
use App\Models\Device;
use App\Services\Assist\AssistTransport;
use App\Services\Assist\RelayHealth;
use App\Services\Assist\RelayToken;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Workspaces\Workspaces;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';

uses(ApiClient::class);

/*
 * Show on my phone, the server's part (V23-33, docs/API_ASSIST.md 1.10.5): `POST /api/assist/companion` gives the
 * person's own phone a token to follow their running session read-only. The same person and workspace as the session,
 * `role: "companion"` and the phone's own audience (an older relay refuses it outright), 15 minutes at most; the session
 * itself is left as it is (no claim, no token time, no usage). Only while ca_phone_view is on for the person, which the
 * phone's refreshes need too, and only to a relay that says it knows the phone's view (409 companion_not_offered).
 */

/** The relay's health report, as a relay of contract 1.10.5 gives it: the phone's view among its features. */
function companionRelay(array $report = ['contract' => '1.10.5', 'features' => ['companion']]): void
{
    app(RelayHealth::class)->record(['ok' => true, 'version' => '1.0.2', ...$report]);
}

/** ca_phone_view on for [$device]'s person, and for whoever had it already. */
function phoneViewOn(Device $device): void
{
    $flags = app(InterfaceFlags::class);
    $current = $flags->rules()[InterfaceFlags::CA_PHONE_VIEW] ?? null;
    $flags->set(InterfaceFlags::CA_PHONE_VIEW, false, 0, [], [...array_map('intval', $current?->user_ids ?? []), $device->user_id]);
}

/** A person's computer with a running Call Assistant session, and their phone in the same workspace ([$api]: the test's API client). */
function companionWorld(Closure $api, string $plan = 'pro', array $start = ['platform' => 'desktop', 'mode' => 'fast']): array
{
    $desktop = assistPerson($plan);
    phoneViewOn($desktop);
    $id = (string) $api(Fx::token($desktop))->postJson('/api/assist/sessions', $start)->assertCreated()->json('session.id');
    $phone = Fx::device($desktop->user, ['workspace_id' => $desktop->workspace_id, 'name' => 'Pixel 9']);

    return [$desktop, $phone, $id];
}

beforeEach(function () {
    assistRelaySetUp();
    companionRelay();
});

it('gives the person\'s phone a companion token for their running session: same person, workspace and session, 15 minutes at most', function () {
    [$desktop, $phone, $id] = companionWorld($this->api(...));
    $session = AssistSession::query()->withoutGlobalScopes()->findOrFail($id);
    $this->travel(30)->seconds();

    $response = $this->api(Fx::token($phone))->postJson('/api/assist/companion')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $claims = relayClaims((string) $response->json('relay.token'));

    expect($response->json('session_id'))->toBe($id)
        ->and($response->json('relay.url'))->toBe('wss://relay.example.com'.RelayToken::PATH)
        ->and($claims['role'])->toBe('companion')
        ->and($claims['sid'])->toBe($id)
        ->and($claims['sub'])->toBe((string) $session->user_id)
        ->and($claims['ws'])->toBe((string) $session->workspace_id)
        // Its own audience with the role, both or neither (1.10.5): never the session's own token's audience.
        ->and($claims['iss'])->toBe(RelayToken::ISSUER)->and($claims['aud'])->toBe('assist-relay-companion')->not->toBe(RelayToken::AUDIENCE)
        ->and($claims['exp'] - $claims['iat'])->toBeLessThanOrEqual(900)->toBeGreaterThan(0)
        ->and($response->json('relay.expires_at'))->toBe(now()->setTimestamp($claims['exp'])->toAtomString())
        // Nothing to spend: the relay reads none of it for the phone, and an older relay would have nothing to run on.
        ->and($claims['modes'])->toBe([])->and($claims['models'])->toBe([])
        ->and($claims['budget'])->toBe(['seconds_left' => 0, 'cents_left' => 0])
        ->and($claims)->not->toHaveKeys(['deeper_left', 'grace_left_secs', 'screen_looks_left', 'tiers', 'features']);

    // Named, the same session; and a second token is a new one.
    $again = $this->api(Fx::token($phone))->postJson('/api/assist/companion', ['session_id' => $id])->assertOk();
    expect(relayClaims((string) $again->json('relay.token'))['jti'])->not->toBe($claims['jti']);
});

it('leaves the session as it is: no claim on the budget, no token time and no usage row', function () {
    [$desktop, $phone, $id] = companionWorld($this->api(...));
    // The row as stored: the claim on the budget, its time, the token time, the state.
    $row = fn (): array => array_map(strval(...), AssistSession::query()->withoutGlobalScopes()->findOrFail($id)->only(['claimed_cents', 'claimed_at', 'last_token_at', 'status', 'updated_at']));
    $before = $row();
    $usage = AssistUsage::query()->withoutGlobalScopes()->count();
    $this->travel(2)->minutes();
    companionRelay();

    $this->api(Fx::token($phone))->postJson('/api/assist/companion')->assertOk();
    $this->api(Fx::token($phone))->postJson('/api/assist/companion', ['session_id' => $id])->assertOk();

    expect($row())->toBe($before)
        ->and(AssistUsage::query()->withoutGlobalScopes()->count())->toBe($usage);
});

it('answers 404 while ca_phone_view is off for the person, and while live_assist is', function () {
    [$desktop, $phone] = companionWorld($this->api(...));
    app(InterfaceFlags::class)->set(InterfaceFlags::CA_PHONE_VIEW, false, 0, [], []);
    $this->api(Fx::token($phone))->postJson('/api/assist/companion')->assertNotFound()->assertJsonPath('code', 'not_found');
    expect(InterfaceFlags::CA_PHONE_VIEW)->toBe('ca_phone_view');

    $other = assistPerson(flag: false);
    phoneViewOn($other);
    $this->api(Fx::token($other))->postJson('/api/assist/companion')->assertNotFound()->assertJsonPath('code', 'not_found');
});

it('stops the phone\'s refreshes too once ca_phone_view is turned off for the person', function () {
    [$desktop, $phone, $id] = companionWorld($this->api(...));
    $api = $this->api(Fx::token($phone));
    $first = $api->postJson('/api/assist/companion')->assertOk();
    expect(relayClaims((string) $first->json('relay.token'))['sid'])->toBe($id);

    // About two minutes before the token ends the phone asks for its next one (token_refresh): no more once it is off.
    $this->travel(13)->minutes();
    companionRelay();
    $api->postJson('/api/assist/companion', ['session_id' => $id])->assertOk();
    app(InterfaceFlags::class)->set(InterfaceFlags::CA_PHONE_VIEW, false, 0, [], []);
    $api->postJson('/api/assist/companion', ['session_id' => $id])->assertNotFound()->assertJsonPath('code', 'not_found');
    $api->postJson('/api/assist/companion')->assertNotFound();

    // On for everyone, it works again; off for everyone, it stops again.
    app(InterfaceFlags::class)->set(InterfaceFlags::CA_PHONE_VIEW, true, 100, [], []);
    $api->postJson('/api/assist/companion', ['session_id' => $id])->assertOk();
    app(InterfaceFlags::class)->set(InterfaceFlags::CA_PHONE_VIEW, false, 0, [], []);
    $api->postJson('/api/assist/companion', ['session_id' => $id])->assertNotFound();
    expect(AssistSession::query()->withoutGlobalScopes()->findOrFail($id)->status)->toBe('active');
});

it('starts off for everyone, and is one of the ui_flags the apps read', function () {
    $device = assistPerson();
    expect(app(InterfaceFlags::class)->active(InterfaceFlags::CA_PHONE_VIEW, $device->user))->toBeFalse()
        ->and(InterfaceFlags::names())->toContain('ca_phone_view')
        ->and(InterfaceFlags::LABELS)->toHaveKey('ca_phone_view')
        ->and(InterfaceFlags::hasOptIn('ca_phone_view'))->toBeFalse();
    $this->api(Fx::token($device))->getJson('/api/config')->assertOk()->assertJsonPath('ui_flags.ca_phone_view', false);
    phoneViewOn($device);
    $this->api(Fx::token($device))->getJson('/api/config')->assertOk()->assertJsonPath('ui_flags.ca_phone_view', true);
})->skip(fn (): bool => flagsOnRun(), FLAGS_ON_RUN);

it('answers 409 session_not_live with no running session: none started, ended, or left without a token for long', function () {
    $desktop = assistPerson();
    phoneViewOn($desktop);
    $phone = Fx::device($desktop->user, ['workspace_id' => $desktop->workspace_id]);
    $this->api(Fx::token($phone))->postJson('/api/assist/companion')->assertStatus(409)->assertJsonPath('code', 'session_not_live');

    // Ended by the computer.
    $id = (string) $this->api(Fx::token($desktop))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated()->json('session.id');
    $this->api(Fx::token($phone))->postJson('/api/assist/companion')->assertOk();
    $this->api(Fx::token($desktop))->postJson("/api/assist/sessions/{$id}/end", ['reason' => 'user'])->assertOk();
    $this->api(Fx::token($phone))->postJson('/api/assist/companion', ['session_id' => $id])->assertStatus(409)->assertJsonPath('code', 'session_not_live');
    $this->api(Fx::token($phone))->postJson('/api/assist/companion')->assertStatus(409)->assertJsonPath('code', 'session_not_live');

    // The computer stopped refreshing its token: past the server's cut-off the session is over for the phone.
    [, $quietPhone, $quiet] = companionWorld($this->api(...));
    $this->travel((int) config('assist.abandoned_after_seconds', 1200) + 1)->seconds();
    companionRelay();
    $this->api(Fx::token($quietPhone))->postJson('/api/assist/companion')->assertStatus(409)->assertJsonPath('code', 'session_not_live');
    $this->api(Fx::token($quietPhone))->postJson('/api/assist/companion', ['session_id' => $quiet])->assertStatus(409)->assertJsonPath('code', 'session_not_live');
});

it('never gives a token for someone else\'s session, or the person\'s own in another workspace (tenant isolation)', function () {
    [$desktop, $phone, $id] = companionWorld($this->api(...));

    // Another person, even a teammate in the same workspace: their phone gets nothing for this session.
    $teammate = assistPerson();
    phoneViewOn($teammate);
    $teammatePhone = Fx::device($teammate->user, ['workspace_id' => $desktop->workspace_id]);
    $this->api(Fx::token($teammatePhone))->postJson('/api/assist/companion', ['session_id' => $id])->assertForbidden()->assertJsonPath('code', 'wrong_session');
    $this->api(Fx::token($teammatePhone))->postJson('/api/assist/companion')->assertStatus(409)->assertJsonPath('code', 'session_not_live');
    // A stranger in another workspace.
    $stranger = assistPerson();
    phoneViewOn($stranger);
    $this->api(Fx::token($stranger))->postJson('/api/assist/companion', ['session_id' => $id])->assertForbidden()->assertJsonPath('code', 'wrong_session');

    // The same person's phone signed in to another of their workspaces: not this session's workspace.
    $other = app(Workspaces::class)->createFor($desktop->user, 'Second team');
    $elsewhere = Fx::device($desktop->user, ['workspace_id' => $other->id]);
    $this->api(Fx::token($elsewhere))->postJson('/api/assist/companion', ['session_id' => $id])->assertForbidden()->assertJsonPath('code', 'wrong_session');
    $this->api(Fx::token($elsewhere))->postJson('/api/assist/companion')->assertStatus(409)->assertJsonPath('code', 'session_not_live');

    // An id nobody has answers the same, so it tells nothing; a malformed one is refused before any lookup.
    $this->api(Fx::token($phone))->postJson('/api/assist/companion', ['session_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'])->assertForbidden()->assertJsonPath('code', 'wrong_session');
    $this->api(Fx::token($phone))->postJson('/api/assist/companion', ['session_id' => 'not-an-id'])->assertStatus(422);
    $this->api(Fx::token($phone))->postJson('/api/assist/companion', ['session_id' => $id])->assertOk();
});

it('answers 409 companion_not_offered from a relay that does not say it knows the phone\'s view, as an older one', function () {
    [$desktop, $phone, $id] = companionWorld($this->api(...));
    $api = $this->api(Fx::token($phone));

    // A relay before 1.10.4 reports its version only.
    app(RelayHealth::class)->record(['ok' => true, 'version' => '1.0.2']);
    $api->postJson('/api/assist/companion')->assertStatus(409)->assertJsonPath('code', 'companion_not_offered');
    // A newer contract without the feature (the phone's view turned off there), or the feature with an older contract.
    foreach ([['contract' => '1.10.3'], ['contract' => '1.9.9'], ['features' => ['screen_help']], ['contract' => 'later'], ['features' => 'companion'],
        ['contract' => '1.10.5'], ['contract' => '2.0.0', 'features' => ['screen_help']], ['contract' => '1.10.3', 'features' => ['companion']]] as $report) {
        companionRelay($report);
        $api->postJson('/api/assist/companion')->assertStatus(409)->assertJsonPath('code', 'companion_not_offered');
    }
    // No report at all, and the relay asked now answers as an old one: the same.
    cache()->flush();
    $api->postJson('/api/assist/companion')->assertStatus(409)->assertJsonPath('code', 'companion_not_offered');

    foreach (['1.10.5', '1.10.12', '1.11.0', '2.0.0', null] as $contract) {
        $report = ['contract' => $contract, 'features' => ['screen_help', 'companion']];
        companionRelay($report);
        expect(relayClaims((string) $api->postJson('/api/assist/companion')->assertOk()->json('relay.token'))['role'])->toBe('companion');
    }
    expect(AssistSession::query()->withoutGlobalScopes()->findOrFail($id)->status)->toBe('active');
});

it('answers 409 companion_not_offered from a relay of contract 1.10.4, which refuses the phone\'s audience at auth', function () {
    [$desktop, $phone, $id] = companionWorld($this->api(...));
    $api = $this->api(Fx::token($phone));

    // 1.10.4 knows the phone's view but takes only the session's own audience: the contract it names decides, whatever
    // its features say.
    foreach ([['contract' => '1.10.4'], ['contract' => '1.10.4', 'features' => ['companion']]] as $report) {
        companionRelay($report);
        $api->postJson('/api/assist/companion')->assertStatus(409)->assertJsonPath('code', 'companion_not_offered');
    }
    // Its own health check says the same.
    cache()->flush();
    Http::swap(new HttpFactory);
    Http::fake(['relay.example.com/healthz' => Http::response(['status' => 'ok', 'version' => '0.1.0', 'contract' => '1.10.4', 'features' => ['companion']])]);
    $api->postJson('/api/assist/companion')->assertStatus(409)->assertJsonPath('code', 'companion_not_offered');

    // From 1.10.5 on, the phone's token is minted.
    companionRelay(['contract' => '1.10.5', 'features' => ['companion']]);
    expect(relayClaims((string) $api->postJson('/api/assist/companion')->assertOk()->json('relay.token')))
        ->toMatchArray(['aud' => 'assist-relay-companion', 'role' => 'companion', 'sid' => $id]);
});

it('reads the contract and features from the relay\'s own health check when the last report is old', function () {
    [$desktop, $phone] = companionWorld($this->api(...));
    cache()->flush();
    Http::swap(new HttpFactory);
    Http::fake(['relay.example.com/healthz' => Http::response(['status' => 'ok', 'version' => '1.0.3', 'contract' => '1.10.5', 'features' => ['companion']])]);

    $this->api(Fx::token($phone))->postJson('/api/assist/companion')->assertOk();
    expect(app(RelayHealth::class)->recent())->toMatchArray(['ok' => true, 'contract' => '1.10.5', 'features' => ['companion']]);
});

it('answers 409 companion_not_offered from a relay whose last health check failed, whatever it said it takes', function () {
    [$desktop, $phone] = companionWorld($this->api(...));

    app(RelayHealth::class)->record(['ok' => false, 'version' => '1.0.3', 'contract' => '1.10.5', 'features' => ['companion'], 'error' => 'The relay answered HTTP 500.']);
    $this->api(Fx::token($phone))->postJson('/api/assist/companion')->assertStatus(409)->assertJsonPath('code', 'companion_not_offered');
    companionRelay();
    $this->api(Fx::token($phone))->postJson('/api/assist/companion')->assertOk();
});

it('asks the relay once at a time: while another request checks it, the last report decides, or none refuses', function () {
    [$desktop, $phone] = companionWorld($this->api(...));
    $api = $this->api(Fx::token($phone));
    Http::swap(new HttpFactory);
    Http::fake(['relay.example.com/healthz' => Http::response(['status' => 'ok', 'version' => '1.0.3', 'contract' => '1.10.5', 'features' => ['companion']])]);
    $probes = fn (): int => Http::recorded(fn (ClientRequest $request): bool => str_contains($request->url(), '/healthz'))->count();
    $checking = Cache::lock(RelayHealth::lockKey('relay.example.com'), 10);

    // The last report is two minutes old and another worker is asking the relay now: this one reads that report.
    $this->travel(2)->minutes();
    expect($checking->get())->toBeTrue();
    $api->postJson('/api/assist/companion')->assertOk();
    expect($probes())->toBe(0);
    // No report at all: refused, still without asking.
    cache()->forget('assist.relay_health.'.sha1('relay.example.com'));
    $api->postJson('/api/assist/companion')->assertStatus(409)->assertJsonPath('code', 'companion_not_offered');
    expect($probes())->toBe(0);

    // The other worker is done: this one asks, once, and the next reads its fresh report.
    $checking->release();
    $api->postJson('/api/assist/companion')->assertOk();
    $api->postJson('/api/assist/companion')->assertOk();
    expect($probes())->toBe(1);
});

it('answers 409 companion_not_offered for a session on HTTP mode, which has no relay to follow', function () {
    app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
    $desktop = assistPerson();
    phoneViewOn($desktop);
    $id = (string) $this->api(Fx::token($desktop))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast', 'transports' => ['http']])->assertCreated()->json('session.id');
    expect(AssistSession::query()->withoutGlobalScopes()->findOrFail($id)->transport)->toBe('http');
    $phone = Fx::device($desktop->user, ['workspace_id' => $desktop->workspace_id]);

    $this->api(Fx::token($phone))->postJson('/api/assist/companion')->assertStatus(409)->assertJsonPath('code', 'companion_not_offered');
    // No relay set up at all: still the session's mode that answers, not the relay's setup.
    app(SettingsRepository::class)->set('relay.url', '');
    $this->api(Fx::token($phone))->postJson('/api/assist/companion')->assertStatus(409)->assertJsonPath('code', 'companion_not_offered');
});

it('answers 503 provider_not_configured while the relay is not set up, after whose session it is', function () {
    [$desktop, $phone, $id] = companionWorld($this->api(...));
    app(SettingsRepository::class)->set('relay.url', '');

    $this->api(Fx::token($phone))->postJson('/api/assist/companion')->assertStatus(503)->assertJsonPath('code', 'provider_not_configured');
    // Someone else's session is refused as such, however the relay is set up.
    $stranger = assistPerson();
    phoneViewOn($stranger);
    $this->api(Fx::token($stranger))->postJson('/api/assist/companion', ['session_id' => $id])->assertForbidden()->assertJsonPath('code', 'wrong_session');
});

it('needs the stt:token ability, as the session\'s own token does', function () {
    [$desktop, $phone] = companionWorld($this->api(...));
    $this->api(Fx::token($phone, ['library:read', 'sessions:write']))->postJson('/api/assist/companion')->assertForbidden();
    $this->api(Fx::token($phone, ['stt:token']))->postJson('/api/assist/companion')->assertOk();
});

it('limits how often one person asks, on all their devices together', function () {
    [$desktop, $phone] = companionWorld($this->api(...));
    $tablet = Fx::device($desktop->user, ['workspace_id' => $desktop->workspace_id]);
    $limit = (int) config('assist.companion_per_minute', 30);
    foreach (range(1, $limit) as $i) {
        $this->api(Fx::token($i % 2 === 0 ? $phone : $tablet))->postJson('/api/assist/companion')->assertOk();
    }
    $this->api(Fx::token($phone))->postJson('/api/assist/companion')->assertStatus(429)->assertJsonPath('code', 'rate_limited')->assertHeader('Retry-After');

    // Someone else is not held back by it.
    [, $otherPhone] = companionWorld($this->api(...));
    $this->api(Fx::token($otherPhone))->postJson('/api/assist/companion')->assertOk();
});
