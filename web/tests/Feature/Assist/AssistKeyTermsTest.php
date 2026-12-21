<?php

declare(strict_types=1);

use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\AssistSession;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Services\Assist\PrepKeyTerms;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';
require_once __DIR__.'/Support/prep_helpers.php';

uses(ApiClient::class);

/*
 * Hear names right (V23-32): the prep's names and terms go to the speech engine of a call the Call Assistant listens to,
 * merged with the project's and the server's own key terms, at most 100, never a sentence; and while it listens, a line
 * ends after at least 128 ms of silence (plain captions keep theirs).
 */

beforeEach(function () {
    assistRelaySetUp();
    app(CredentialVault::class)->put('assemblyai', 'api_key', 'aai_test_key');
    Http::fake(['https://streaming.assemblyai.com/*' => Http::response(['token' => 'tmp_tok'], 200), '*' => Http::response(['api_key' => 'soniox_tmp', 'expires_at' => now()->addMinutes(15)->toAtomString()], 200)]);
});

/** A prep of [$device]'s person with [$result] as its preparation and [$texts] as its files. */
function keytermPrep(Device $device, array $fields = [], array $result = [], array $texts = []): AssistPrep
{
    $prep = AssistPrep::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'meeting_type' => 'interview',
        'title' => 'Interview', 'hint_level' => 'natural', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft', ...$fields]);
    $prep->forceFill(['prep_result' => $result, 'prep_status' => $result === [] ? 'none' : 'ready'])->save();
    foreach ($texts as $i => $text) {
        AssistPrepItem::query()->create(['assist_prep_id' => $prep->id, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id,
            'section' => 'about_me', 'kind' => 'text', 'text' => $text, 'status' => 'ready', 'position' => $i]);
    }

    return $prep;
}

/** [$url]'s query. */
function keytermQuery(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query;
}

/** An open recording of [$device], as the apps start one before the Call Assistant. */
function keytermRecording(Device $device, array $extra = []): CaptureSession
{
    return CaptureSession::factory()->open()->create(['user_id' => $device->user_id, 'device_id' => $device->id, 'workspace_id' => $device->workspace_id, ...$extra]);
}

/** A CV and a job post, as people add them to a prep. */
const KEYTERM_CV = "Ayesha Malik. Karachi, Pakistan. ayesha@example.com, 0300 1234567.\n"
    .'Experience: I built the order portal at Systems Limited in Karachi with Laravel and React on AWS. I moved our jobs to Node.js and C# services, '
    ."and I worked with Sara Khan on the PostgreSQL reports. The team used Jira and GitHub every day.\n"
    .'Education: BS Computer Science, FAST NUCES, 2021.';

describe('the prep\'s key terms', function () {
    it('takes its names and the terms its preparation and files use, never a sentence', function () {
        $device = assistPerson('pro');
        $prep = keytermPrep($device, ['company' => 'Mehran Foods', 'counterpart' => 'Sara Khan and Ali Raza', 'my_name' => 'Ayesha Malik'],
            prepInterviewResult(), [KEYTERM_CV]);

        $terms = app(PrepKeyTerms::class)->forPrep($prep);

        // Its names first, as the prep gives them; then the terms of the preparation and the files.
        expect(array_slice($terms, 0, 4))->toBe(['Mehran Foods', 'Sara Khan', 'Ali Raza', 'Ayesha Malik'])
            ->and($terms)->toContain('Laravel', 'React', 'AWS', 'Node.js', 'C#', 'Systems Limited', 'Karachi', 'PostgreSQL', 'Jira', 'GitHub', 'SAP', 'Faisalabad');
        foreach ($terms as $term) {
            // A name or a term: at most 50 characters and 5 words, no sentence, no address, number or common word.
            expect(mb_strlen($term))->toBeLessThanOrEqual(50)->and(count(explode(' ', $term)))->toBeLessThanOrEqual(5)
                ->and($term)->not->toMatch('/[.!?](\s|$)|@|\d{4,}|https?:/')
                ->and(mb_strtolower($term))->not->toBeIn(['i', 'the', 'experience', 'education', 'interview', 'tell', 'we', 'our']);
        }
        // Each once, whatever its case.
        expect(count(array_unique(array_map('mb_strtolower', $terms))))->toBe(count($terms));
    });

    it('keeps at most 100, merged with the project\'s and the server\'s own, the prep\'s names first and its files\' terms last', function () {
        $device = assistPerson('pro');
        // 150 tool words in the files: more than the engine takes.
        $tools = array_map(fn (int $n): string => 'Tool'.chr(65 + intdiv($n, 26)).chr(65 + $n % 26).'x', range(0, 149));
        $prep = keytermPrep($device, ['company' => 'Mehran Foods', 'counterpart' => 'Nadia'], [], ['We use '.implode(' and ', $tools).' daily.']);
        $client = Client::factory()->create(['user_id' => $device->user_id, 'workspace_id' => $device->workspace_id]);
        foreach (['Acme Holdings', 'Farah Khan', 'mehran foods'] as $term) {
            $client->keyterms()->create(['term' => $term]);
        }
        app(SettingsRepository::class)->set('vocabulary.keyterms', ['EchoLedger', 'Nadia']);

        expect(app(PrepKeyTerms::class)->forPrep($prep))->toHaveCount(100);
        $merged = app(PrepKeyTerms::class)->merged($prep, $client);

        // The prep's names, then the project's and the server's (a term already there is not repeated, case aside),
        // then the files' terms up to 100.
        expect($merged)->toHaveCount(PrepKeyTerms::MAX)
            ->and(array_slice($merged, 0, 5))->toBe(['Mehran Foods', 'Nadia', 'Acme Holdings', 'Farah Khan', 'EchoLedger'])
            ->and(array_slice($merged, 5, 2))->toBe(['ToolAAx', 'ToolABx'])
            ->and($merged)->not->toContain('mehran foods');
        // No prep: the project's and the server's alone, as before.
        expect(app(PrepKeyTerms::class)->merged(null, $client))->toBe(['Acme Holdings', 'Farah Khan', 'mehran foods', 'EchoLedger', 'Nadia']);
    });
});

describe('the speech token of a call the Call Assistant listens to', function () {
    it('carries the prep\'s terms and 128 ms of turn silence while the assistant runs, and plain captions keep theirs', function () {
        $device = assistPerson('pro');
        $api = $this->api(Fx::token($device));
        $recording = keytermRecording($device);
        $captions = fn (): array => $api->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $recording->id, 'channels' => ['me', 'client']])
            ->assertOk()->assertJsonPath('provider', 'assemblyai')->json();

        // Before the assistant: the recording's captions as they were.
        $plain = $captions();
        expect($plain['keyterms'])->toBe([])->and(keytermQuery($plain['grants'][0]['ws_url'])['min_turn_silence'])->toBe('80');

        $prep = keytermPrep($device, ['company' => 'Mehran Foods', 'counterpart' => 'Sara Khan'], [], [KEYTERM_CV]);
        $start = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast', 'prep_id' => $prep->id, 'recording_session_id' => $recording->id])
            ->assertCreated();

        $assisted = $captions();
        expect(array_slice($assisted['keyterms'], 0, 2))->toBe(['Mehran Foods', 'Sara Khan'])->and($assisted['keyterms'])->toContain('Laravel')
            ->and(count($assisted['keyterms']))->toBeLessThanOrEqual(100);
        foreach ($assisted['grants'] as $grant) {
            expect(keytermQuery($grant['ws_url'])['min_turn_silence'])->toBe('128')
                ->and(collect($grant['init_messages'])->firstWhere('type', 'UpdateConfiguration')['keyterms_prompt'])->toBe($assisted['keyterms']);
        }

        // Once it ends, the recording's captions are plain again.
        $api->postJson('/api/assist/sessions/'.$start->json('session.id').'/end')->assertOk();
        $after = $captions();
        expect($after['keyterms'])->toBe([])->and(keytermQuery($after['grants'][0]['ws_url'])['min_turn_silence'])->toBe('80');
    });

    it('never gives one person\'s prep to another\'s captions, nor Practice\'s to a recording', function () {
        $alice = assistPerson('pro');
        $bob = assistPerson('pro');
        $recording = keytermRecording($bob);
        // Alice's running session, pointed at Bob's recording by hand: Bob's captions never hear her prep.
        $prep = keytermPrep($alice, ['company' => 'Secret Corp']);
        AssistSession::query()->create(['workspace_id' => $alice->workspace_id, 'user_id' => $alice->user_id, 'device_id' => $alice->id, 'assist_prep_id' => $prep->id,
            'capture_session_id' => $recording->id, 'mode' => 'fast', 'practice' => false, 'platform' => 'desktop', 'status' => 'active', 'started_at' => now()]);

        $grant = $this->api(Fx::token($bob))->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $recording->id])->assertOk()->json();
        expect($grant['keyterms'])->not->toContain('Secret Corp')->and(keytermQuery($grant['grants'][0]['ws_url'])['min_turn_silence'])->toBe('80');
    });
});

describe('the session\'s captions block', function () {
    it('gives a live session beside a recording the terms, and the messages for an open AssemblyAI stream', function () {
        $device = assistPerson('pro');
        $api = $this->api(Fx::token($device));
        $recording = keytermRecording($device);
        $prep = keytermPrep($device, ['company' => 'Mehran Foods'], [], [KEYTERM_CV]);

        $start = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast', 'prep_id' => $prep->id, 'recording_session_id' => $recording->id])
            ->assertCreated();
        $captions = $start->json('captions');
        expect($captions['keyterms'][0])->toBe('Mehran Foods')->and($captions['keyterms'])->toContain('Laravel')
            ->and($captions['assemblyai']['update'])->toBe(['type' => 'UpdateConfiguration', 'keyterms_prompt' => $captions['keyterms'], 'min_turn_silence' => 128])
            ->and($captions['assemblyai']['restore'])->toBe(['type' => 'UpdateConfiguration', 'keyterms_prompt' => [], 'min_turn_silence' => 80]);
        // The refresh says the same.
        $api->postJson('/api/assist/sessions/'.$start->json('session.id').'/token')->assertOk()->assertJsonPath('captions', $captions);

        // Captions on another engine: the terms only, no AssemblyAI messages.
        app(SettingsRepository::class)->set('provider.live_captions', 'elevenlabs');
        $api->postJson('/api/assist/sessions/'.$start->json('session.id').'/token')->assertOk()
            ->assertJsonPath('captions.keyterms', $captions['keyterms'])->assertJsonPath('captions.assemblyai', null);
    });

    it('is null for Practice and a session without a recording, whose own captions carry the terms', function () {
        $device = assistPerson('pro');
        $api = $this->api(Fx::token($device));
        $prep = keytermPrep($device, ['company' => 'Mehran Foods'], [], [KEYTERM_CV]);

        $live = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast', 'prep_id' => $prep->id])->assertCreated();
        expect($live->json('captions'))->toBeNull()->and($live->json('stt.keyterms.0'))->toBe('Mehran Foods')->and($live->json('stt.keyterms'))->toContain('Laravel');
        $api->postJson('/api/assist/sessions/'.$live->json('session.id').'/end')->assertOk();

        $practice = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'practice' => true, 'prep_id' => $prep->id])->assertCreated();
        expect($practice->json('captions'))->toBeNull();
    });
});
