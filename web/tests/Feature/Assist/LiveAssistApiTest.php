<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Filament\Admin\Pages\ApiCredentials;
use App\Jobs\MakeAssistReportJob;
use App\Models\AssistPrep;
use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Models\AssistUsage;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\Device;
use App\Models\Workspace;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistTransport;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';

uses(ApiClient::class);

/*
 * Live Assist's server API (v1.9 L1, docs/API_ASSIST.md 1.9.0-f): preps, sessions with the relay token, turns, the end
 * and its report. Everything is behind the live_assist flag, only the device's own person's, and another workspace's
 * ids answer 404.
 */

beforeEach(fn () => assistRelaySetUp());

describe('the flag', function () {
    it('hides every route from a person the live_assist flag is off for', function () {
        $device = assistPerson('pro', flag: false);
        $api = $this->api(Fx::token($device));
        $id = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

        foreach ([['GET', '/api/assist/preps'], ['POST', '/api/assist/preps'], ['GET', "/api/assist/preps/{$id}"], ['POST', "/api/assist/preps/{$id}/arm"],
            ['POST', '/api/assist/sessions'], ['GET', '/api/assist/sessions'], ['POST', "/api/assist/sessions/{$id}/token"], ['POST', "/api/assist/sessions/{$id}/turns"],
            ['POST', "/api/assist/sessions/{$id}/end"], ['GET', "/api/assist/sessions/{$id}/report"]] as [$method, $uri]) {
            $api->json($method, $uri, ['meeting_type' => 'general', 'platform' => 'desktop'])->assertNotFound()->assertJsonPath('code', 'not_found');
        }
        expect(AssistPrep::query()->withoutGlobalScopes()->count())->toBe(0)->and(AssistSession::query()->withoutGlobalScopes()->count())->toBe(0);
    });
});

describe('the relay pins', function () {
    it('sends the relay host\'s pins in the config while live_assist is on for the person, and never otherwise', function () {
        app(SettingsRepository::class)->set('relay.pins', ['sha256/AQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQE=', 'sha256/AgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgI=', 'not-a-pin']);
        $on = $this->api(Fx::token(assistPerson()))->getJson('/api/config')->assertOk();
        expect($on->json('relay_pins'))->toBe(['sha256/AQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQE=', 'sha256/AgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgI='])->and($on->json('ui_flags.live_assist'))->toBeTrue();

        $off = $this->api(Fx::token(assistPerson(flag: false)))->getJson('/api/config')->assertOk();
        expect($off->json())->not->toHaveKey('relay_pins')->and($off->json('ui_flags.live_assist'))->toBeFalse();
    });

    it('lets the super admin keep the relay pins next to its address, valid ones only', function () {
        Filament::setCurrentPanel('admin');
        $this->provesOnSignIn = true;
        $this->actingAs(Fx::superAdmin(), 'web');
        Livewire::test(ApiCredentials::class)
            ->set('data.relay_pins', ['sha256/AQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQE='])->call('save')->assertHasNoErrors();
        expect(app(SettingsRepository::class)->relayPins())->toBe(['sha256/AQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQE=']);
        Livewire::test(ApiCredentials::class)->assertSet('data.relay_pins', ['sha256/AQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQE='])
            ->set('data.relay_pins', ['sha256/short'])->call('save')->assertHasErrors();
        expect(app(SettingsRepository::class)->relayPins())->toBe(['sha256/AQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQEBAQE=']);
    });
});

describe('abilities', function () {
    it('needs library:read to read, sessions:write to write and stt:token to start or refresh', function () {
        $device = assistPerson();
        // One token per ability; each request names the token it is sent with.
        $as = fn (string $ability) => $this->api(Fx::token($device, [$ability]));

        $as('sessions:write')->getJson('/api/assist/preps')->assertForbidden();
        $as('library:read')->postJson('/api/assist/preps', ['meeting_type' => 'general'])->assertForbidden();
        $as('sessions:write')->postJson('/api/assist/sessions', ['platform' => 'desktop', 'practice' => true])->assertForbidden();
        $as('library:read')->postJson('/api/assist/sessions', ['platform' => 'desktop', 'practice' => true])->assertForbidden();
        expect(AssistSession::query()->withoutGlobalScopes()->count())->toBe(0);

        $as('library:read')->getJson('/api/assist/preps')->assertOk();
        $as('sessions:write')->postJson('/api/assist/preps', ['meeting_type' => 'general'])->assertCreated();
        $id = $as('stt:token')->postJson('/api/assist/sessions', ['platform' => 'desktop', 'practice' => true])->assertCreated()->json('session.id');
        $as('stt:token')->postJson("/api/assist/sessions/{$id}/token")->assertOk();
        $as('library:read')->postJson("/api/assist/sessions/{$id}/token")->assertForbidden();
        $as('stt:token')->postJson("/api/assist/sessions/{$id}/turns", ['turns' => []])->assertForbidden();
        $as('library:read')->postJson("/api/assist/sessions/{$id}/end")->assertForbidden();
        $as('sessions:write')->postJson("/api/assist/sessions/{$id}/end")->assertOk();
    });
});

describe('preps', function () {
    it('saves a prep with its defaults, keeps its words encrypted and lists it by status', function () {
        $api = $this->api(Fx::token(assistPerson()));

        $prep = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview', 'title' => 'Interview at Acme', 'counterpart' => 'Sara Khan',
            'goals' => 'Land the role', 'scheduled_at' => '2026-12-01T10:00:00Z'])->assertCreated()
            ->assertJsonPath('hint_level', 'natural')->assertJsonPath('mode', 'balanced')->assertJsonPath('language_help', 'off')
            ->assertJsonPath('status', 'scheduled')->assertJsonPath('title', 'Interview at Acme')->json();
        expect((string) DB::table('assist_preps')->where('id', $prep['id'])->value('goals'))->not->toContain('Land the role');
        expect($api->postJson('/api/assist/preps', ['meeting_type' => 'boss'])->assertCreated()->json('hint_level'))->toBe('natural');

        $api->patchJson("/api/assist/preps/{$prep['id']}", ['mode' => 'fast', 'goals' => null, 'language_help' => 'roman_urdu'])->assertOk()
            ->assertJsonPath('mode', 'fast')->assertJsonPath('goals', null)->assertJsonPath('language_help', 'roman_urdu');
        expect($api->getJson('/api/assist/preps?status=scheduled')->assertOk()->json('data'))->toHaveCount(1);
        // Since 1.10.2 the list leaves out an empty draft.
        expect($api->getJson('/api/assist/preps')->json('data'))->toHaveCount(1);

        $api->postJson('/api/assist/preps', ['meeting_type' => 'party'])->assertStatus(422);
        $api->postJson('/api/assist/preps', ['meeting_type' => 'general', 'goals' => str_repeat('a', 4001)])->assertStatus(422);
    });

    it('attaches the workspace\'s project files, arms a prep and deletes it with its words', function () {
        $device = assistPerson();
        $api = $this->api(Fx::token($device));
        $project = Fx::client($device->user);
        $file = ClientFile::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'client_id' => $project->id,
            'name' => 'Scope.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10, 'status' => 'ready', 'text' => str_repeat('word ', 100)]);
        $id = $api->postJson('/api/assist/preps', ['meeting_type' => 'existing_client', 'project_id' => $project->id])->assertCreated()->json('id');

        $api->postJson("/api/assist/preps/{$id}/documents", ['file_ids' => [$file->id]])->assertOk()
            ->assertJsonPath('documents.0.file_id', $file->id)->assertJsonPath('documents.0.tokens', 125);
        $this->freezeTime();
        $api->postJson("/api/assist/preps/{$id}/arm")->assertOk()->assertJsonPath('armed_until', now()->addMinutes(10)->toAtomString());
        expect($api->getJson("/api/assist/preps/{$id}")->json('status'))->toBe('armed');
        $this->travel(11)->minutes();
        expect($api->getJson("/api/assist/preps/{$id}")->json('status'))->toBe('cancelled');
        $api->deleteJson("/api/assist/preps/{$id}/documents/{$file->id}")->assertNoContent();
        $api->deleteJson("/api/assist/preps/{$id}/documents/{$file->id}")->assertNotFound();

        $api->deleteJson("/api/assist/preps/{$id}")->assertNoContent();
        $api->getJson("/api/assist/preps/{$id}")->assertNotFound();
    });
});

describe('another workspace', function () {
    it('gives the documents\' text on the single read only, to the prep\'s person only (1.9.0-m)', function () {
        $device = assistPerson('pro');
        $api = $this->api(Fx::token($device));
        $project = Fx::client($device->user, 'Acme');
        $jd = ClientFile::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'client_id' => $project->id,
            'name' => 'JD.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10, 'status' => 'ready', 'text' => 'Senior Laravel developer, Lahore.']);
        $prep = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview', 'project_id' => $project->id])->json('id');

        $attached = $api->postJson("/api/assist/preps/{$prep}/documents", ['file_ids' => [$jd->id]])->assertOk();
        expect($attached->json('documents.0'))->toBe(['file_id' => $jd->id, 'name' => 'JD.pdf', 'tokens' => 9]);
        expect($api->getJson("/api/assist/preps/{$prep}")->assertOk()->json('documents'))
            ->toBe([['file_id' => $jd->id, 'name' => 'JD.pdf', 'tokens' => 9, 'text' => 'Senior Laravel developer, Lahore.']]);
        // Never in a list, nor after a change.
        expect($api->getJson('/api/assist/preps')->json('data.0.documents.0'))->not->toHaveKey('text')
            ->and($api->patchJson("/api/assist/preps/{$prep}", ['title' => 'x'])->json('documents.0'))->not->toHaveKey('text');
        // Another person: the same 404 as an unknown id, and not a word of it.
        $other = $this->api(Fx::token(assistPerson('pro')))->getJson("/api/assist/preps/{$prep}")->assertNotFound();
        expect((string) $other->getContent())->not->toContain('Laravel developer');
    });

    it('answers 404 for a teammate\'s project and its files in the same workspace (projects are private)', function () {
        $alice = assistPerson();
        $bob = Fx::user();
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($alice->workspace_id), $bob);
        $bobProject = Client::query()->withoutGlobalScopes()->create(['workspace_id' => $alice->workspace_id, 'user_id' => $bob->id, 'name' => 'BOB-PROJECT', 'color' => '#8B5CF6']);
        $bobFile = ClientFile::query()->create(['workspace_id' => $alice->workspace_id, 'user_id' => $bob->id, 'client_id' => $bobProject->id,
            'name' => 'Bob.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10, 'status' => 'ready', 'text' => 'x']);
        $api = $this->api(Fx::token($alice));
        $prep = $api->postJson('/api/assist/preps', ['meeting_type' => 'general'])->json('id');

        $api->postJson('/api/assist/preps', ['meeting_type' => 'general', 'project_id' => $bobProject->id])->assertNotFound();
        $api->patchJson("/api/assist/preps/{$prep}", ['project_id' => $bobProject->id])->assertNotFound();
        $api->postJson("/api/assist/preps/{$prep}/documents", ['file_ids' => [$bobFile->id]])->assertNotFound();
        expect(AssistPrep::query()->withoutGlobalScopes()->find($prep)->client_id)->toBeNull();
    });

    it('answers 404 for another person\'s prep, session, project, file and recording', function () {
        $bob = assistPerson();
        $bobApi = $this->api(Fx::token($bob));
        $bobPrep = $bobApi->postJson('/api/assist/preps', ['meeting_type' => 'general', 'title' => 'BOB-SECRET'])->json('id');
        $bobSession = $bobApi->postJson('/api/assist/sessions', ['platform' => 'desktop', 'practice' => true])->json('session.id');
        $bobProject = Fx::client($bob->user, 'BOB-PROJECT');
        $bobFile = ClientFile::query()->create(['workspace_id' => $bob->workspace_id, 'user_id' => $bob->user_id, 'client_id' => $bobProject->id,
            'name' => 'Bob.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10, 'status' => 'ready', 'text' => 'x']);
        $bobRecording = Fx::session($bob->user, $bob, ['status' => SessionStatus::Recording]);

        $alice = $this->api(Fx::token(assistPerson()));
        $myPrep = $alice->postJson('/api/assist/preps', ['meeting_type' => 'general', 'title' => 'Mine'])->json('id');
        foreach ([
            ['GET', "/api/assist/preps/{$bobPrep}", []], ['PATCH', "/api/assist/preps/{$bobPrep}", ['title' => 'x']], ['DELETE', "/api/assist/preps/{$bobPrep}", []],
            ['POST', "/api/assist/preps/{$bobPrep}/arm", []], ['POST', "/api/assist/preps/{$bobPrep}/documents", ['file_ids' => [$bobFile->id]]],
            ['POST', "/api/assist/preps/{$myPrep}/documents", ['file_ids' => [$bobFile->id]]],
            ['PATCH', "/api/assist/preps/{$myPrep}", ['project_id' => $bobProject->id]],
            ['GET', "/api/assist/sessions/{$bobSession}", []], ['POST', "/api/assist/sessions/{$bobSession}/token", []],
            ['POST', "/api/assist/sessions/{$bobSession}/turns", ['turns' => [['client_ref' => 'a', 'channel' => 'other', 'start_ms' => 0, 'end_ms' => 1, 'text' => 'x']]]],
            ['POST', "/api/assist/sessions/{$bobSession}/end", []], ['GET', "/api/assist/sessions/{$bobSession}/report", []],
            ['DELETE', "/api/assist/sessions/{$bobSession}", []], ['POST', "/api/assist/sessions/{$bobSession}/suggestions/s1/action", ['action' => 'used']],
            ['POST', '/api/assist/sessions', ['platform' => 'desktop', 'prep_id' => $bobPrep]],
            ['POST', '/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast', 'recording_session_id' => $bobRecording->id]],
        ] as [$method, $uri, $body]) {
            $answer = $alice->json($method, $uri, $body);
            expect($answer->status())->toBe(404, "{$method} {$uri}")
                ->and((string) $answer->getContent())->not->toContain('BOB-SECRET')->not->toContain('BOB-PROJECT');
        }
        expect($alice->getJson('/api/assist/preps')->json('data'))->toHaveCount(1)
            ->and($alice->getJson('/api/assist/sessions')->json('data'))->toBe([])
            ->and(AssistSession::query()->withoutGlobalScopes()->find($bobSession)->status)->toBe('active');
    });
});

describe('starting a session', function () {
    it('starts a live session with a relay token the relay accepts, from the relay setting', function () {
        $device = assistPerson('pro');
        $recording = Fx::session($device->user, $device, ['status' => SessionStatus::Recording]);
        // Without the captions' provider a session with a running recording still starts: the recording has its own.
        app(CredentialVault::class)->forget('soniox', 'api_key');
        $this->freezeTime();

        $answer = $this->api(Fx::token($device))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'balanced', 'recording_session_id' => $recording->id])
            ->assertCreated()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('session.mode', 'balanced')->assertJsonPath('session.practice', false)->assertJsonPath('session.auto_saved', false)
            ->assertJsonPath('relay.url', 'wss://relay.example.com/v1/assist')->assertJsonPath('stt', null)
            ->assertJsonPath('plan.modes', ['fast', 'balanced'])->assertJsonPath('plan.seconds_left', 18000);
        $claims = relayClaims($answer->json('relay.token'));

        expect($claims)->toMatchArray([
            'iss' => 'echoledger', 'aud' => 'assist-relay', 'sub' => (string) $device->user_id, 'ws' => (string) $device->workspace_id,
            'sid' => $answer->json('session.id'), 'plan' => 'pro', 'modes' => ['fast', 'balanced'],
            'models' => ['claude-haiku-5-5', 'openai/gpt-oss-120b', 'claude-sonnet-5-5'],
            // A tenth of the month's $15 left is the Light line (assist.light_from, 0.9).
            'budget' => ['seconds_left' => 18000, 'cents_left' => 1500, 'light_at_cents' => 150], 'practice' => false, 'iat' => now()->getTimestamp(),
        ])->and($claims['exp'] - $claims['iat'])->toBe(900)
            ->and($claims['jti'])->toMatch('/^[0-9A-Z]{26}$/')
            ->and($answer->json('relay.expires_at'))->toBe(now()->addSeconds(900)->toAtomString());
        expect(AssistSession::query()->withoutGlobalScopes()->find($answer->json('session.id'))->capture_session_id)->toBe($recording->id);
    });

    it('gives a Practice session the fast mode on every plan, Free included, within the Practice time', function (string $plan, string $claim) {
        $device = assistPerson($plan);

        $answer = $this->api(Fx::token($device))->postJson('/api/assist/sessions', ['platform' => 'android', 'practice' => true, 'mode' => 'max'])
            ->assertCreated()->assertJsonPath('session.mode', 'fast')->assertJsonPath('session.practice', true)->assertJsonPath('plan.modes', ['fast']);

        expect(relayClaims($answer->json('relay.token')))->toMatchArray(['plan' => $claim, 'modes' => ['fast'], 'practice' => true,
            'models' => ['claude-haiku-5-5', 'openai/gpt-oss-120b']]);
    })->with([['free', 'free'], ['pro', 'pro'], ['business', 'ultra']]);

    it('refuses a mode the plan leaves out, naming the lowest plan (Free\'s live session is in AssistFreeLiveTest)', function () {
        $this->api(Fx::token(assistPerson('free')))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'deep'])
            ->assertForbidden()->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('feature', 'assist_mode')->assertJsonPath('lowest_plan', 'business');
        $this->api(Fx::token(assistPerson('pro')))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'deep'])
            ->assertForbidden()->assertJsonPath('feature', 'assist_mode')->assertJsonPath('mode', 'deep')->assertJsonPath('lowest_plan', 'business');
        $ultra = $this->api(Fx::token(assistPerson('business')))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'max'])->assertCreated();
        expect(relayClaims($ultra->json('relay.token'))['modes'])->toBe(['fast', 'balanced', 'deep', 'max']);
        expect(AssistSession::query()->withoutGlobalScopes()->count())->toBe(1);
    });

    it('starts from a prep: auto-saved, the prep\'s mode, and the prep is done', function () {
        $api = $this->api(Fx::token(assistPerson('pro')));
        $prep = $api->postJson('/api/assist/preps', ['meeting_type' => 'existing_client', 'mode' => 'fast', 'language_help' => 'urdu'])->json('id');
        $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'prep_id' => $prep])->assertCreated()
            ->assertJsonPath('session.auto_saved', true)->assertJsonPath('session.mode', 'fast')
            // Since 1.10.11 no captions key of its own (its captions come from POST /api/stt/token).
            ->assertJsonPath('stt', null);
        expect($api->getJson("/api/assist/preps/{$prep}")->json('status'))->toBe('done');
    });

    it('allows one assist session at a time, live or Practice, and ends one whose app stopped refreshing its token', function () {
        $device = assistPerson('pro');
        $api = $this->api(Fx::token($device));
        $practice = $api->postJson('/api/assist/sessions', ['platform' => 'android', 'practice' => true])->assertCreated()->json('session.id');
        // A second Practice, and a live session next to Practice, would spend the month's allowance twice. The answer
        // names the session on, so the app can end it and start again (1.9.0-k).
        $api->postJson('/api/assist/sessions', ['platform' => 'android', 'practice' => true])->assertStatus(409)->assertJsonPath('code', 'session_active')
            ->assertJsonPath('session_id', $practice)->assertJsonPath('practice', true)->assertJsonPath('device_id', $device->id);
        $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertStatus(409)->assertJsonPath('code', 'session_active');
        // From another device of the same person too.
        $this->api(Fx::token(Fx::device($device->user, ['workspace_id' => $device->workspace_id])))
            ->postJson('/api/assist/sessions', ['platform' => 'desktop', 'practice' => true])->assertStatus(409);
        $api->postJson("/api/assist/sessions/{$practice}/end")->assertOk();

        $first = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated()->json('session.id');
        $api->postJson('/api/assist/sessions', ['platform' => 'android', 'mode' => 'fast'])->assertStatus(409)->assertJsonPath('code', 'session_active');
        $api->postJson('/api/assist/sessions', ['platform' => 'android', 'practice' => true])->assertStatus(409);

        $this->travel(21)->minutes();
        $api->postJson('/api/assist/sessions', ['platform' => 'android', 'mode' => 'fast'])->assertCreated();
        $stale = AssistSession::query()->withoutGlobalScopes()->find($first);
        // It ended where its last token did, so the time after counts for nothing.
        expect($stale->status)->toBe('ended')->and($stale->seconds_used)->toBe(900);
    });

    it('allows one session per person across all their workspaces, and asks the captions\' provider nothing when refusing', function () {
        $device = assistPerson('pro');
        $live = $this->api(Fx::token($device))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated()->json('session.id');
        // The same person in a second workspace, signed in there on another device.
        $user = $device->user->fresh();
        $team = app(Workspaces::class)->createFor($user, 'Second team');
        app(Workspaces::class)->switchTo($user, $team);
        $there = Fx::device($user->fresh(), ['workspace_id' => $team->id]);
        Http::swap(new HttpFactory);
        Http::fake(['api.soniox.com/*' => Http::response(['api_key' => 'temp:abc', 'expires_at' => '2026-12-01T10:10:00Z'])]);

        $this->api(Fx::token($there))->postJson('/api/assist/sessions', ['platform' => 'android', 'practice' => true])
            ->assertStatus(409)->assertJsonPath('code', 'session_active')->assertJsonPath('session_id', $live)
            ->assertJsonPath('practice', false)->assertJsonPath('device_id', $device->id);
        Http::assertNothingSent();
        expect(AssistSession::query()->withoutGlobalScopes()->where('user_id', $user->id)->count())->toBe(1);
    });

    it('ends the person\'s own session in another of their workspaces, so a new one can start (1.9.0-l)', function () {
        $device = assistPerson('pro');
        $live = $this->api(Fx::token($device))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertCreated()->json('session.id');
        $user = $device->user->fresh();
        $team = app(Workspaces::class)->createFor($user, 'Second team');
        app(Workspaces::class)->switchTo($user, $team);
        $there = $this->api(Fx::token(Fx::device($user->fresh(), ['workspace_id' => $team->id])));

        $named = $there->postJson('/api/assist/sessions', ['platform' => 'android', 'practice' => true])->assertStatus(409)->json('session_id');
        $there->postJson("/api/assist/sessions/{$named}/end")->assertOk()->assertExactJson(['report' => 'queued']);
        expect(AssistSession::query()->withoutGlobalScopes()->find($live)->status)->toBe('ended');
        $there->postJson('/api/assist/sessions', ['platform' => 'android', 'practice' => true])->assertCreated();
        // Still only the person's: their other workspace's session stays out of reach for everything else.
        $there->getJson("/api/assist/sessions/{$live}")->assertNotFound();
        // Once ended, the other workspace's session is as out of reach as any other there.
        $there->postJson("/api/assist/sessions/{$live}/end")->assertNotFound();
    });

    it('answers 404 to ending someone else\'s session, whatever the workspace', function () {
        $bob = assistPerson('pro');
        $bobSession = $this->api(Fx::token($bob))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'practice' => true])->json('session.id');
        $alice = assistPerson('pro');
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($bob->workspace_id), $alice->user);
        $aliceThere = Fx::device($alice->user->fresh(), ['workspace_id' => $bob->workspace_id]);

        foreach ([$alice, $aliceThere] as $device) {
            $this->api(Fx::token($device))->postJson("/api/assist/sessions/{$bobSession}/end")->assertNotFound();
        }
        expect(AssistSession::query()->withoutGlobalScopes()->find($bobSession)->status)->toBe('active');
    });

    it('without a relay, runs HTTP mode under Automatic, and refuses an app that knows only the relay in plain words, creating nothing', function () {
        app(SettingsRepository::class)->set('relay.url', null);
        app(SettingsRepository::class)->set('assist.connection', AssistTransport::AUTOMATIC);
        $api = $this->api(Fx::token(assistPerson()));
        $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'practice' => true])
            ->assertStatus(426)->assertJsonPath('code', 'app_update_required')->assertJsonPath('message', 'Live Assist needs the latest version of the app.');
        expect(AssistSession::query()->withoutGlobalScopes()->count())->toBe(0);

        $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'practice' => true, 'transports' => ['relay', 'http']])
            ->assertCreated()->assertJsonPath('transport', 'http')->assertJsonPath('relay', null);
    });

    it('refuses Practice, and a live session without a recording, while the captions cannot be given, and creates nothing', function () {
        $device = assistPerson('pro');
        $api = $this->api(Fx::token($device));
        app(CredentialVault::class)->forget('soniox', 'api_key');

        $api->postJson('/api/assist/sessions', ['platform' => 'android', 'practice' => true])
            ->assertStatus(503)->assertJsonPath('code', 'provider_not_configured')->assertJsonPath('message', 'Live captions are not set up on the server yet.');
        $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])
            ->assertStatus(503)->assertJsonPath('message', 'Live captions are not set up on the server yet.');
        expect(AssistSession::query()->withoutGlobalScopes()->count())->toBe(0);

        // With a running recording it starts without captions: the recording has its own.
        $recording = Fx::session($device->user, $device, ['status' => SessionStatus::Recording]);
        $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast', 'recording_session_id' => $recording->id])
            ->assertCreated()->assertJsonPath('stt', null);
    });

    it('gives no Soniox key on a start or a token refresh, and asks Soniox for none (1.10.11)', function () {
        $api = $this->api(Fx::token(assistPerson('pro')));
        $prep = $api->postJson('/api/assist/preps', ['meeting_type' => 'existing_client', 'mode' => 'fast', 'language_help' => 'urdu'])->json('id');
        Http::swap(new HttpFactory);
        Http::fake();

        // A key no app read opened any number of streams nothing counted: the provider only has to be set up.
        $start = $api->postJson('/api/assist/sessions', ['platform' => 'android', 'practice' => true, 'prep_id' => $prep])->assertCreated()->assertJsonPath('stt', null);
        $api->postJson('/api/assist/sessions/'.$start->json('session.id').'/token')->assertOk()->assertJsonPath('stt', null);
        expect($start->getContent())->not->toContain('temp:');
        Http::assertNothingSent();
        $api->getJson('/api/assist/sessions/'.$start->json('session.id'))->assertJsonPath('status', 'active');
    });
});

/*
 * The computer sleeps, the app is closed or its network is gone at the end of a call: the server hears nothing more, not even
 * End. Such a session ends where its last token ran out (AssistRecords::goneAt()), whoever finds it: the job of every 5
 * minutes, its app when it wakes up, a delete, or the person's next start.
 */
describe('a session whose app went away', function () {
    beforeEach(function () {
        // In the middle of a month, so the hours after it count in the same month.
        $this->travelTo(Carbon::parse('2026-12-15 08:00:00', 'UTC'));
        Queue::fake();
        $this->begin = fn (Device $device, array $with = []): string => (string) $this->api(Fx::token($device))
            ->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast', ...$with])->assertCreated()->json('session.id');
        $this->left = fn (Device $device, bool $practice = false): int => app(AssistPlans::class)->left($device->workspace_id, $device->user_id, $practice)['seconds_left'];
        // How often its report was asked for.
        $this->reports = fn (string $id): int => Queue::pushed(MakeAssistReportJob::class, fn (MakeAssistReportJob $job): bool => $job->sessionId === $id)->count();
    });

    it('is ended by the job where its last token ran out, and its report is asked for', function (array $with) {
        $device = assistPerson('pro');
        $id = ($this->begin)($device, $with);
        $this->travel(13)->minutes();
        $this->api(Fx::token($device))->postJson("/api/assist/sessions/{$id}/token")->assertOk();
        $this->travel(9)->hours();

        Artisan::call('assist:sweep');

        // The 13 minutes up to its last token and the 15 that one was good for, of the month's 5 hours.
        $session = assistSessionOf($id);
        expect($session->status)->toBe('ended')->and($session->ended_at->toDateTimeString())->toBe('2026-12-15 08:28:00')
            ->and($session->seconds_used)->toBe(28 * 60)->and($session->report_status)->toBe('queued')->and(($this->reports)($id))->toBe(1)
            ->and(($this->left)($device, $session->practice))->toBe((300 - 28) * 60);
        ($this->begin)($device, $with);
    })->with(['a call' => [[]], 'Practice' => [['practice' => true]]]);

    it('is never a call that is on, for hours and with a gap in its network', function () {
        [$steady, $gaps, $silent] = [assistPerson('pro'), assistPerson('pro'), assistPerson('pro')];
        [$first, $second, $third] = [($this->begin)($steady), ($this->begin)($gaps), ($this->begin)($silent)];
        $token = fn (Device $device, string $id) => $this->api(Fx::token($device))->postJson("/api/assist/sessions/{$id}/token")->assertOk();

        // Three hours. The apps ask for a new token every 13 minutes; one without a network at that moment asks later, here
        // after 19. The job comes every 5 minutes, and also right before each of the late ones.
        foreach (range(1, 180) as $minute) {
            $this->travel(1)->minutes();
            if ($minute % 5 === 0 || $minute % 19 === 0) {
                Artisan::call('assist:sweep');
            }
            if ($minute % 13 === 0) {
                $token($steady, $first);
            }
            if ($minute % 19 === 0) {
                $token($gaps, $second);
            }
        }

        // Both are ended by their apps, now, with all three hours. The third one's app never came back after the start.
        foreach ([[$steady, $first], [$gaps, $second]] as [$device, $id]) {
            $this->api(Fx::token($device))->postJson("/api/assist/sessions/{$id}/end")->assertOk()->assertExactJson(['report' => 'queued']);
            expect(assistSessionOf($id)->ended_at->toDateTimeString())->toBe('2026-12-15 11:00:00')->and(assistSessionOf($id)->seconds_used)->toBe(3 * 3600)
                ->and(($this->reports)($id))->toBe(1)->and(($this->left)($device))->toBe(2 * 3600);
        }
        expect(assistSessionOf($third)->status)->toBe('ended')->and(assistSessionOf($third)->seconds_used)->toBe(900);
    });

    it('is no call in HTTP mode whose lines still come, though it gets no new token', function () {
        [$talks, $stops, $silent, $relayed] = array_map(fn (): Device => assistPerson('pro'), range(1, 4));
        $fourth = ($this->begin)($relayed);
        app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
        [$first, $second, $third] = array_map(fn (Device $device): string => ($this->begin)($device, ['transports' => ['http']]), [$talks, $stops, $silent]);
        $line = fn (int $minute): array => ['channel' => 'me', 'text' => "This is minute {$minute}.", 'start_ms' => $minute * 60000, 'end_ms' => $minute * 60000 + 900];
        $says = fn (Device $device, string $id, int $minute): string => $this->api(Fx::token($device))
            ->postJson("/api/assist/sessions/{$id}/live", ['type' => 'turn_final', 'turn_id' => "m-{$minute}", ...$line($minute)])->assertOk()->streamedContent();

        // Nobody gets a new token. The first one says something every 19 minutes, the second one twice, the third one nothing. The
        // job comes every 5 minutes, and also right before each line.
        foreach (range(1, 76) as $minute) {
            $this->travel(1)->minutes();
            if ($minute % 5 === 0 || $minute % 19 === 0) {
                Artisan::call('assist:sweep');
            }
            if ($minute % 19 === 0) {
                $says($talks, $first, $minute);
            }
            if ($minute === 19 || $minute === 38) {
                $says($stops, $second, $minute);
            }
            if ($minute === 19) {
                // The relay has cut this one off by now: a line that comes late does not keep it on.
                $this->api(Fx::token($relayed))->postJson("/api/assist/sessions/{$fourth}/turns", ['turns' => [['client_ref' => 'm-19', ...$line(19)]]])->assertOk();
            }
        }
        $now = fn (string $id): array => [assistSessionOf($id)->status, assistSessionOf($id)->seconds_used];
        expect(array_map($now, [$first, $second, $third, $fourth]))->toBe([['active', null], ['ended', 38 * 60], ['ended', 900], ['ended', 900]]);

        // The first one is on, so the next start asks about it, and its end counts all of it.
        $api = $this->api(Fx::token($talks));
        $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'transports' => ['http']])->assertStatus(409)->assertJsonPath('code', 'session_active')->assertJsonPath('session_id', $first);
        $api->postJson("/api/assist/sessions/{$first}/end")->assertOk();
        expect($now($first))->toBe(['ended', 76 * 60]);
    });

    it('is one without a token for more than 20 minutes, to the second', function (bool $known, int $lasts, int $seconds) {
        $id = ($this->begin)(assistPerson('pro'));
        if (! $known) {
            AssistSession::query()->withoutGlobalScopes()->whereKey($id)->update(['last_token_at' => null]);
        }
        config(['assist.token_ttl_seconds' => $lasts]);

        $this->travel(1200)->seconds();
        Artisan::call('assist:sweep');
        expect(assistSessionOf($id)->status)->toBe('active')->and(($this->reports)($id))->toBe(0);

        $this->travel(1)->seconds();
        Artisan::call('assist:sweep');
        expect(assistSessionOf($id)->status)->toBe('ended')->and(assistSessionOf($id)->seconds_used)->toBe($seconds)->and(($this->reports)($id))->toBe(1);
    })->with([
        'it ends where the token ran out' => [true, 900, 900],
        'from its start when no token is known' => [false, 900, 900],
        'never later than now' => [true, 3600, 1201],
    ]);

    it('counts minutes, not the hours of a sleep, when it is ended or deleted after it', function (string $method, string $path, int $reports) {
        [$asleep, $awake] = [assistPerson('pro'), assistPerson('pro')];
        $old = ($this->begin)($asleep);
        $this->travel(9)->hours();
        $on = ($this->begin)($awake);
        $this->travel(754)->seconds();

        // A call that is on ends now, as before.
        foreach ([[$asleep, $old, 900], [$awake, $on, 754]] as [$device, $id, $seconds]) {
            $this->api(Fx::token($device))->json($method, "/api/assist/sessions/{$id}{$path}")->assertSuccessful();
            expect(assistSessionOf($id)->seconds_used)->toBe($seconds)->and(($this->reports)($id))->toBe($reports)
                ->and(($this->left)($device))->toBe(5 * 3600 - $seconds);
            // Nine hours are more than the month has: the next start would be refused until the 1st.
            ($this->begin)($device);
        }
    })->with(['ended by its app' => ['POST', '/end', 1], 'deleted by its person' => ['DELETE', '', 0]]);

    it('answers an app that comes back after the job as after every end, and stays as it is', function (string $transport, string $connection) {
        app(SettingsRepository::class)->set('assist.connection', $connection);
        $device = assistPerson('pro');
        $id = ($this->begin)($device, ['transports' => [$transport]]);
        $this->travel(9)->hours();
        Artisan::call('assist:sweep');

        $api = $this->api(Fx::token($device));
        $turns = [['client_ref' => 't1', 'channel' => 'me', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'Good morning.']];
        foreach (['token' => [], 'live' => ['type' => 'context_update'], 'turns' => ['turns' => $turns], 'end' => []] as $route => $body) {
            $api->postJson("/api/assist/sessions/{$id}/{$route}", $body)->assertStatus(409)->assertJsonPath('code', 'session_ended');
        }
        $api->getJson("/api/assist/sessions/{$id}")->assertOk()->assertJsonPath('status', 'ended')->assertJsonPath('ended_at', '2026-12-15T08:15:00+00:00')->assertJsonPath('seconds', 900);
        expect(($this->reports)($id))->toBe(1);
        ($this->begin)($device, ['transports' => [$transport]]);
    })->with(['over the relay' => ['relay', AssistTransport::RELAY], 'over HTTP' => ['http', AssistTransport::SHARED]]);

    it('does not wait for another one that cannot be ended', function () {
        $ids = array_map(fn (): string => ($this->begin)(assistPerson('pro')), range(1, 3));
        $statuses = fn (): array => array_map(fn (string $id): string => assistSessionOf($id)->status, $ids);
        $this->travel(9)->hours();
        $fails = true;
        AssistSession::updating(function (AssistSession $session) use (&$fails, $ids): void {
            if ($fails && $session->id === $ids[1]) {
                throw new RuntimeException('This one cannot be saved.');
            }
        });
        Exceptions::fake();

        expect(Artisan::call('assist:sweep'))->toBe(0)->and($statuses())->toBe(['ended', 'active', 'ended'])->and(array_map($this->reports, $ids))->toBe([1, 0, 1]);
        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'This one cannot be saved.');

        // The next run tries it again. It ends where it would have ended the first time.
        $fails = false;
        $this->travel(5)->minutes();
        Artisan::call('assist:sweep');
        expect($statuses())->toBe(['ended', 'ended', 'ended'])->and(assistSessionOf($ids[1])->seconds_used)->toBe(900)->and(array_map($this->reports, $ids))->toBe([1, 1, 1]);
    });
});

describe('the budget', function () {
    it('refuses a start once the month\'s assist time is used, with the fallback the apps show', function () {
        // In the middle of a month, so the hours before it count in the same month.
        $this->travelTo(Carbon::parse('2026-12-15 08:00:00', 'UTC'));
        $free = assistPerson('free');
        AssistSession::query()->create(['workspace_id' => $free->workspace_id, 'user_id' => $free->user_id, 'mode' => 'fast', 'practice' => true,
            'platform' => 'desktop', 'status' => 'ended', 'started_at' => now()->subMinutes(40), 'ended_at' => now()->subMinutes(10), 'seconds_used' => 1800]);
        $this->api(Fx::token($free))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'practice' => true])
            ->assertStatus(402)->assertJsonPath('code', 'budget_exhausted')->assertJsonPath('fallback', 'none');

        $pro = assistPerson('pro');
        AssistSession::query()->create(['workspace_id' => $pro->workspace_id, 'user_id' => $pro->user_id, 'mode' => 'fast', 'practice' => false,
            'platform' => 'desktop', 'status' => 'ended', 'started_at' => now()->subHours(11), 'ended_at' => now()->subHour(), 'seconds_used' => 36000]);
        $this->api(Fx::token($pro))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])
            ->assertStatus(402)->assertJsonPath('fallback', 'captions_only');
    });

    it('refuses a start once the month\'s model budget is spent, and counts what is left into the token', function () {
        $device = assistPerson('pro');
        $api = $this->api(Fx::token($device));
        $id = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->json('session.id');
        AssistUsage::query()->create(['assist_session_id' => $id, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id,
            'suggestion_id' => 's-1', 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'mode' => 'fast', 'kind' => 'answer', 'cost_usd' => 10.25, 'occurred_at' => now()]);

        // A refresh never refuses: the relay steps down to captions when nothing is left.
        expect(relayClaims($api->postJson("/api/assist/sessions/{$id}/token")->assertOk()->json('relay.token'))['budget']['cents_left'])->toBe(475);
        $api->postJson("/api/assist/sessions/{$id}/end")->assertOk();
        AssistUsage::query()->where('suggestion_id', 's-1')->update(['cost_usd' => 15.00]);
        $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->assertStatus(402)->assertJsonPath('fallback', 'captions_only');
    });
});

describe('a session', function () {
    it('takes turns once each, refreshes its token, ends with a report, and refuses all three after the end', function () {
        $api = $this->api(Fx::token(assistPerson('pro')));
        $id = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast'])->json('session.id');
        $turns = [
            ['client_ref' => 't1', 'channel' => 'other', 'start_ms' => 81200, 'end_ms' => 86400, 'text' => 'What is your notice period?', 'language' => 'en', 'is_question' => true],
            ['client_ref' => 't2', 'channel' => 'me', 'start_ms' => 87000, 'end_ms' => 90000, 'text' => 'One month.'],
        ];

        $api->postJson("/api/assist/sessions/{$id}/turns", ['turns' => $turns])->assertOk()->assertExactJson(['accepted' => 2]);
        $api->postJson("/api/assist/sessions/{$id}/turns", ['turns' => $turns])->assertOk()->assertExactJson(['accepted' => 0]);
        expect(AssistTurn::query()->where('assist_session_id', $id)->count())->toBe(2)
            ->and((string) DB::table('assist_turns')->where('client_ref', 't1')->value('text'))->not->toContain('notice period');
        $first = relayClaims($api->postJson("/api/assist/sessions/{$id}/token")->assertOk()->json('relay.token'));
        $second = relayClaims($api->postJson("/api/assist/sessions/{$id}/token")->assertOk()->json('relay.token'));
        expect($second['jti'])->not->toBe($first['jti'])->and($second['sid'])->toBe($id);
        $api->getJson("/api/assist/sessions/{$id}/report")->assertNotFound()->assertJsonPath('code', 'report_not_ready');
        $api->postJson("/api/assist/sessions/{$id}/suggestions/sug-1/action", ['action' => 'used'])->assertNoContent();
        $api->postJson("/api/assist/sessions/{$id}/suggestions/sug-1/action", ['action' => 'eaten'])->assertStatus(422);

        $api->postJson("/api/assist/sessions/{$id}/end")->assertOk()->assertExactJson(['report' => 'queued']);
        foreach (["/api/assist/sessions/{$id}/end", "/api/assist/sessions/{$id}/token", "/api/assist/sessions/{$id}/turns"] as $uri) {
            $api->postJson($uri, ['turns' => $turns])->assertStatus(409)->assertJsonPath('code', 'session_ended');
        }
        $report = $api->getJson("/api/assist/sessions/{$id}/report")->assertOk();
        expect($report->json('qa.0'))->toMatchArray(['at_ms' => 81200, 'question' => 'What is your notice period?', 'answer' => 'One month.'])
            ->and($report->json('turns'))->toBe(2);
        expect($api->getJson('/api/assist/sessions')->json('data.0'))->toMatchArray(['id' => $id, 'status' => 'ended', 'report' => 'ready']);
    });

    it('deletes a session with every word of it', function () {
        $api = $this->api(Fx::token(assistPerson('pro')));
        $id = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'practice' => true])->json('session.id');
        $api->postJson("/api/assist/sessions/{$id}/turns", ['turns' => [['client_ref' => 'a', 'channel' => 'other', 'start_ms' => 0, 'end_ms' => 10, 'text' => 'Hello']]]);

        $api->deleteJson("/api/assist/sessions/{$id}")->assertNoContent();
        $api->getJson("/api/assist/sessions/{$id}")->assertNotFound();
        expect(AssistTurn::query()->where('assist_session_id', $id)->count())->toBe(0);
    });
});
