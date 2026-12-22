<?php

declare(strict_types=1);

use App\Exceptions\ApiError;
use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\ClientFile;
use App\Models\Device;
use App\Models\UsageLedgerEntry;
use App\Models\Workspace;
use App\Services\Assist\PrepLimits;
use App\Services\Assist\PrepVoice;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\Workspaces\PlanLimits;
use App\Services\Workspaces\Workspaces;
use App\Stt\Audio\AudioPrep;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/prep_helpers.php';

uses(ApiClient::class);

/*
 * Words spoken into a field of Get ready (docs/API_ASSIST.md "Get ready", POST …/voice-words): heard as a voice
 * note is, with its refusals and the month's count, but nothing is added to the prep. And the prep list the apps open
 * Get ready from: what has something in it, in the order the person needs it.
 */

beforeEach(function () {
    assistRelaySetUp();
    Storage::fake('recordings');
});

/** @return array{0: mixed, 1: string, 2: Device} */
function wordsPrep(object $test, string $plan = 'pro'): array
{
    $device = assistPerson($plan);
    $api = (fn () => $this->api(Fx::token($device)))->call($test);
    $id = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview'])->assertCreated()->json('id');
    $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'job', 'text' => 'Sales Executive at Mehran Foods.'])->assertCreated();

    return [$api, $id, $device];
}

function speakWords(mixed $api, string $id, ?UploadedFile $audio = null): mixed
{
    return $api->post("/api/assist/preps/{$id}/voice-words", ['audio' => $audio ?? prepAudio('words.m4a', 'audio')], ['Accept' => 'application/json']);
}

/** @return array<string, mixed> the prep as stored, for what voice-words must leave as it is */
function wordsPrepRow(string $id): array
{
    return AssistPrep::query()->withoutGlobalScopes()->findOrFail($id)->only(['voice_notes_added', 'items_version', 'updated_at', 'prep_status']);
}

describe('voice words', function () {
    it('gives the words back and adds nothing to the prep, deleting the audio and counting the month and its minutes', function () {
        $voice = fakePrepVoice();
        [$api, $id, $device] = wordsPrep($this);
        $before = wordsPrepRow($id);
        $this->travel(5)->minutes();

        $answer = speakWords($api, $id)->assertOk();

        expect($answer->json())->toBe(['text' => 'Main ne Qureshi Textiles mein 2 saal sales ki. Notice period ek mahina hai.']);
        expect(AssistPrepItem::query()->withoutGlobalScopes()->where('assist_prep_id', $id)->count())->toBe(1, 'no bubble')
            ->and(wordsPrepRow($id))->toEqual($before, 'none of the prep\'s voice notes, no change to what Get ready was built from')
            ->and(app(PrepLimits::class)->voiceNotesThisMonth($device->user_id))->toBe(1, 'one of the month\'s');
        // The audio is gone and nothing was stored.
        expect($voice->paths)->toHaveCount(1)->and(file_exists($voice->paths[0]))->toBeFalse()
            ->and(Storage::disk('recordings')->allFiles())->toBe([]);
        // Its minutes are transcription minutes, as a voice note's.
        $row = UsageLedgerEntry::query()->withoutGlobalScopes()->where('report_id', 'like', 'prep-voice-words/%')->sole();
        expect($row->use_case)->toBe('voice_note')->and($row->billed_ms)->toBe(42000)->and($row->user_id)->toBe($device->user_id)
            ->and($row->device_id)->toBe($device->id)->and($row->model)->toBe('prep-voice-words');
        expect(app(PlanLimits::class)->minutesUsed($device->workspace_id))->toEqualWithDelta(0.7, 0.001);

        // A voice note after it still has all of the prep's.
        expect($api->getJson("/api/assist/preps/{$id}")->json('voice_notes_added'))->toBe(0);
    });

    it('leaves the prep\'s own voice notes to its bubbles, and stops at the month\'s like a voice note', function () {
        $voice = fakePrepVoice();
        [$api, $id, $device] = wordsPrep($this, 'free');

        // Free: 3 voice notes a prep, 10 a month. Words spoken count only in the month.
        for ($i = 0; $i < 7; $i++) {
            speakWords($api, $id)->assertOk();
        }
        for ($i = 0; $i < 3; $i++) {
            $api->post("/api/assist/preps/{$id}/items/voice", ['section' => 'extra', 'audio' => prepAudio('v.m4a', 'audio')], ['Accept' => 'application/json'])->assertCreated();
        }
        $calls = count($voice->paths);

        speakWords($api, $id)->assertStatus(403)->assertJsonPath('code', 'limit_reached')->assertJsonPath('limit', 'voice_notes_month')
            ->assertJsonPath('value', 10)->assertJsonPath('lowest_plan', 'pro');
        expect($voice->paths)->toHaveCount($calls, 'refused before the engine was asked')
            ->and(app(PrepLimits::class)->voiceNotesThisMonth($device->user_id))->toBe(10)
            ->and($api->getJson("/api/assist/preps/{$id}")->json('voice_notes_added'))->toBe(3);
    });

    it('takes the month\'s last one once when two arrive together, and never one of the prep\'s', function () {
        $voice = fakePrepVoice();
        [$api, $id, $device] = wordsPrep($this, 'free');
        $prep = AssistPrep::query()->withoutGlobalScopes()->findOrFail($id);
        for ($i = 0; $i < 9; $i++) {
            app(PrepLimits::class)->reserveVoiceWords($prep);
        }
        $inner = null;
        $voice->whileHearing = function () use (&$inner, $prep, $voice): void {
            $voice->whileHearing = null;
            try {
                app(PrepLimits::class)->reserveVoiceWords($prep);
                $inner = 'taken';
            } catch (ApiError $e) {
                $inner = $e->apiCode();
            }
        };

        speakWords($api, $id)->assertOk();

        expect($inner)->toBe('limit_reached')->and(app(PrepLimits::class)->voiceNotesThisMonth($device->user_id))->toBe(10)
            ->and(AssistPrep::query()->withoutGlobalScopes()->findOrFail($id)->voice_notes_added)->toBe(0);
    });

    it('refuses audio as a voice note does, before the engine is asked and without taking one', function () {
        $voice = fakePrepVoice();
        [$api, $id, $device] = wordsPrep($this);

        speakWords($api, $id, UploadedFile::fake()->createWithContent('n.m4a', 'not audio'))->assertStatus(422)->assertJsonPath('code', 'voice_type_not_supported');
        speakWords($api, $id, prepAudio('long.m4a', 'LONG'))->assertStatus(422)->assertJsonPath('code', 'voice_too_long')
            ->assertJsonPath('limit', 'voice_seconds')->assertJsonPath('value', 180);
        $api->post("/api/assist/preps/{$id}/voice-words", [], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('code', 'validation_failed');

        expect(app(PrepLimits::class)->voiceNotesThisMonth($device->user_id))->toBe(0)->and($voice->paths)->toBe([])
            ->and(UsageLedgerEntry::query()->withoutGlobalScopes()->count())->toBe(0);
    });

    it('stops at the plan\'s transcription minutes with the voice note\'s code', function () {
        $voice = fakePrepVoice();
        [$api, $id, $device] = wordsPrep($this);
        app(PlanLimits::class)->plan($device->workspace_id)->update(['monthly_minutes' => 1]);
        UsageLedgerEntry::query()->create(['user_id' => $device->user_id, 'workspace_id' => $device->workspace_id, 'device_id' => $device->id,
            'source' => 'device', 'report_id' => 'seed-minutes', 'use_case' => 'dictation', 'provider' => 'assemblyai', 'duration_ms' => 60_000,
            'channels' => 1, 'billed_ms' => 60_000, 'unit_price_usd' => 0.45, 'cost_usd' => 0.01, 'billable' => true, 'occurred_at' => now()]);

        speakWords($api, $id)->assertStatus(403)->assertJsonPath('code', 'budget_exceeded')->assertJsonPath('limit', 'monthly_minutes');
        $api->post("/api/assist/preps/{$id}/items/voice", ['section' => 'extra', 'audio' => prepAudio()], ['Accept' => 'application/json'])
            ->assertStatus(403)->assertJsonPath('code', 'budget_exceeded');
        expect($voice->paths)->toBe([])->and(app(PrepLimits::class)->voiceNotesThisMonth($device->user_id))->toBe(0);
    });

    it('answers 404 for another person\'s prep, a teammate\'s, and the person\'s own in another workspace, taking nothing', function () {
        $voice = fakePrepVoice();
        [, $bobPrep] = wordsPrep($this);
        $alice = assistPerson();
        $api = $this->api(Fx::token($alice));
        // A teammate in Alice's workspace.
        $carol = Fx::user();
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($alice->workspace_id), $carol);
        $carolPrep = AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $alice->workspace_id, 'user_id' => $carol->id, 'meeting_type' => 'general', 'hint_level' => 'natural', 'mode' => 'balanced', 'language_help' => 'off']);
        // Alice's own prep, in another of her workspaces.
        $second = app(Workspaces::class)->createFor($alice->user, 'Second');
        $elsewhere = AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $second->id, 'user_id' => $alice->user_id, 'meeting_type' => 'general', 'hint_level' => 'natural', 'mode' => 'balanced', 'language_help' => 'off']);

        foreach ([$bobPrep, $carolPrep->id, $elsewhere->id, Fx::MISSING_ID] as $prep) {
            speakWords($api, $prep)->assertNotFound();
        }
        expect($voice->paths)->toBe([])
            ->and(DB::table('assist_prep_voice_counts')->sum('count'))->toBe(0)
            ->and(UsageLedgerEntry::query()->withoutGlobalScopes()->count())->toBe(0);
    });

    it('is advertised in the prep\'s limits and the entitlements, so the apps show the microphone only where it works', function () {
        $voice = fakePrepVoice();
        [$api, $id] = wordsPrep($this, 'free');

        expect($api->getJson("/api/assist/preps/{$id}")->assertOk()->json('limits.voice_words'))->toBeTrue()
            ->and($api->getJson('/api/assist/preps')->json('data.0.limits.voice_words'))->toBeTrue();
        $entitlements = $api->getJson('/api/me/entitlements')->assertOk();
        expect($entitlements->json('limits.prep.voice_words'))->toBeTrue()
            ->and($entitlements->json('call_assistant.server_features'))->toBe(['prep_voice_words']);

        // A server that can't hear a note says so: no microphone (the route is still there).
        $voice->works = false;
        expect($api->getJson("/api/assist/preps/{$id}")->json('limits.voice_words'))->toBeFalse()
            ->and($api->getJson('/api/me/entitlements')->json('limits.prep.voice_words'))->toBeFalse();
    });

    it('can put spoken words into a field only with ffmpeg and an engine that hears a clip, with its key', function () {
        $ffmpeg = fn (?string $path) => app()->instance(AudioPrep::class, new class(app(SettingsRepository::class), $path) extends AudioPrep
        {
            public function __construct(SettingsRepository $settings, private readonly ?string $path)
            {
                parent::__construct($settings);
            }

            public function ffmpeg(): ?string
            {
                return $this->path;
            }
        });
        $device = assistPerson();
        $limits = fn (): bool => app(PrepLimits::class)->for($device->workspace_id, $device->user_id)['voice_words'];

        // Soniox has its key (assistRelaySetUp).
        $ffmpeg('/usr/bin/ffmpeg');
        expect(app(PrepVoice::class)->available())->toBeTrue()->and($limits())->toBeTrue();
        $ffmpeg(null);
        expect(app(PrepVoice::class)->available())->toBeFalse('no ffmpeg')->and($limits())->toBeFalse();
        $ffmpeg('/usr/bin/ffmpeg');
        app(CredentialVault::class)->forget('soniox', 'api_key');
        expect(app(PrepVoice::class)->available())->toBeFalse('no engine with a key');
    });
});

describe('the prep list', function () {
    it('sends how many voice notes the prep used and when it last changed, in the list and the single read', function () {
        fakePrepVoice();
        [$api, $id] = wordsPrep($this);
        $api->post("/api/assist/preps/{$id}/items/voice", ['section' => 'extra', 'audio' => prepAudio()], ['Accept' => 'application/json'])->assertCreated();
        $updated = AssistPrep::query()->withoutGlobalScopes()->findOrFail($id)->updated_at?->toAtomString();

        expect($api->getJson("/api/assist/preps/{$id}")->json())->toMatchArray(['voice_notes_added' => 1, 'updated_at' => $updated])
            ->and($api->getJson('/api/assist/preps')->json('data.0'))->toMatchArray(['id' => $id, 'voice_notes_added' => 1, 'updated_at' => $updated]);
    });

    it('lists what has something in it: armed first, then scheduled soonest first, then drafts last changed first', function () {
        $device = assistPerson();
        $api = $this->api(Fx::token($device));
        $make = function (array $fields, array $stored = []) use ($api): string {
            $id = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview', ...$fields])->assertCreated()->json('id');
            if ($stored !== []) {
                AssistPrep::query()->withoutGlobalScopes()->whereKey($id)->update($stored);
            }
            $this->travel(1)->minutes();

            return $id;
        };

        $older = $make([]);
        $api->postJson("/api/assist/preps/{$older}/items", ['section' => 'job', 'text' => 'Sales Executive.'])->assertCreated();
        $this->travel(1)->minutes();
        $later = $make(['scheduled_at' => now()->addDays(3)->toAtomString()]);
        $typed = $make(['title' => 'Interview at Acme']);
        $soon = $make(['scheduled_at' => now()->addHour()->toAtomString()]);
        $empty = $make([]);
        $armed = $make([]);
        $api->postJson("/api/assist/preps/{$armed}/arm")->assertOk();
        $expired = $make([], ['status' => 'armed', 'armed_until' => now()->subMinute()]);
        $done = $make(['title' => 'Last round'], ['status' => 'done']);
        $cancelled = $make(['title' => 'Called off'], ['status' => 'cancelled']);
        $newer = $make([]);
        $api->postJson("/api/assist/preps/{$newer}/items", ['section' => 'job', 'text' => 'Area Manager.'])->assertCreated();

        expect(collect($api->getJson('/api/assist/preps')->assertOk()->json('data'))->pluck('id')->all())
            ->toBe([$armed, $soon, $later, $newer, $typed, $older]);
        // Asked by status, each still has its own (an empty draft is never listed; an armed one past its wait is cancelled).
        $ids = fn (string $status): array => collect($api->getJson("/api/assist/preps?status={$status}")->assertOk()->json('data'))->pluck('id')->all();
        expect($ids('draft'))->toBe([$newer, $typed, $older])
            ->and($ids('scheduled'))->toBe([$soon, $later])
            ->and($ids('armed'))->toBe([$armed])
            ->and($ids('done'))->toBe([$done])
            ->and($ids('cancelled'))->toEqualCanonicalizing([$expired, $cancelled]);
        expect($ids('draft'))->not->toContain($empty);
    });

    it('puts a scheduled meeting that is over after the drafts, the latest first, never on top', function () {
        $device = assistPerson();
        $api = $this->api(Fx::token($device));
        $at = fn (string $when) => $api->postJson('/api/assist/preps', ['meeting_type' => 'interview', 'scheduled_at' => $when])->assertCreated()->json('id');
        $lastWeek = $at(now()->subWeek()->toAtomString());
        $yesterday = $at(now()->subDay()->toAtomString());
        // Started 9 minutes ago: still within the 10 minutes an armed prep waits for its meeting.
        $justStarted = $at(now()->subMinutes(9)->toAtomString());
        $tomorrow = $at(now()->addDay()->toAtomString());
        $draft = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview', 'title' => 'Second round'])->json('id');

        $ids = fn (string $query): array => collect($api->getJson("/api/assist/preps{$query}")->assertOk()->json('data'))->pluck('id')->all();
        expect($ids(''))->toBe([$justStarted, $tomorrow, $draft, $yesterday, $lastWeek])
            ->and($ids('?status=scheduled'))->toBe([$justStarted, $tomorrow, $yesterday, $lastWeek]);

        // Two minutes on, the one that just started is over too.
        $this->travel(2)->minutes();
        expect($ids(''))->toBe([$tomorrow, $draft, $justStarted, $yesterday, $lastWeek]);
    });

    it('fills its 200 with preps that have something in them, however many empty drafts there are', function () {
        $device = assistPerson();
        $api = $this->api(Fx::token($device));
        $kept = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview', 'scheduled_at' => now()->addDay()->toAtomString()])->json('id');
        $this->travel(1)->minutes();
        $rows = [];
        for ($i = 0; $i < 201; $i++) {
            $rows[] = ['id' => (string) Str::ulid(), 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'meeting_type' => 'interview',
                'hint_level' => 'natural', 'mode' => 'balanced', 'language_help' => 'off', 'status' => 'draft', 'prep_status' => 'none',
                'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('assist_preps')->insert($rows);

        expect(collect($api->getJson('/api/assist/preps')->assertOk()->json('data'))->pluck('id')->all())->toBe([$kept]);
    });

    it('keeps a draft with its project files or a preparation, as the apps count them', function () {
        $device = assistPerson();
        $api = $this->api(Fx::token($device));
        $project = Fx::client($device->user);
        $file = ClientFile::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'client_id' => $project->id,
            'name' => 'Scope.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10, 'status' => 'ready', 'text' => 'Scope']);
        $withFile = $api->postJson('/api/assist/preps', ['meeting_type' => 'existing_client', 'project_id' => $project->id])->json('id');
        $api->postJson("/api/assist/preps/{$withFile}/documents", ['file_ids' => [$file->id]])->assertOk();
        $prepared = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview'])->json('id');
        AssistPrep::query()->withoutGlobalScopes()->whereKey($prepared)->update(['prep_status' => 'failed']);
        $api->postJson('/api/assist/preps', ['meeting_type' => 'interview', 'project_id' => $project->id])->assertCreated();

        expect(collect($api->getJson('/api/assist/preps')->json('data'))->pluck('id')->all())->toEqualCanonicalizing([$withFile, $prepared]);
    });
});
