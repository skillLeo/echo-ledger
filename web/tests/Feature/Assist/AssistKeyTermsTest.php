<?php

declare(strict_types=1);

use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\AssistSession;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Services\Assist\AssistRecords;
use App\Services\Assist\PrepKeyTerms;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Services\Usage\AdmittedStart;
use App\Services\Usage\StreamingStarts;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Cache;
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
    paidStreamingStarts();
    app(CredentialVault::class)->put('assemblyai', 'api_key', 'aai_test_key');
    Http::fake(['https://streaming.eu.assemblyai.com/*' => Http::response(['token' => 'tmp_tok'], 200), '*' => Http::response(['api_key' => 'soniox_tmp', 'expires_at' => now()->addMinutes(15)->toAtomString()], 200)]);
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

/** The speech engines answer: AssemblyAI's tokens and Soniox's temporary keys (in place of the default fakes). */
function keytermEngines(): void
{
    Http::swap(new HttpFactory);
    Http::fake([
        'https://streaming.eu.assemblyai.com/*' => Http::response(['token' => 'tmp_tok'], 200),
        'https://api.soniox.com/*' => Http::response(['api_key' => 'soniox_tmp', 'expires_at' => now()->addMinutes(15)->toAtomString()], 201),
    ]);
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key');
}

/** [$device]'s running Call Assistant session beside [$recording], from a prep naming Mehran Foods and Sara Khan: the start's answer. */
function keytermNamedSession(Device $device, CaptureSession $recording): array
{
    $prep = keytermPrep($device, ['company' => 'Mehran Foods', 'counterpart' => 'Sara Khan'], [], [KEYTERM_CV]);

    return test()->api(Fx::token($device))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast', 'prep_id' => $prep->id,
        'recording_session_id' => $recording->id])->assertCreated()->json();
}

/** The recording's project, with a key term of its own (the project's terms go to every engine, as before). */
function keytermProject(Device $device, CaptureSession $recording): Client
{
    $client = Client::factory()->create(['user_id' => $device->user_id, 'workspace_id' => $device->workspace_id]);
    $client->keyterms()->create(['term' => 'Acme Holdings']);
    $recording->forceFill(['client_id' => $client->id])->save();

    return $client;
}

/** A CV and a job post, as people add them to a prep. */
const KEYTERM_CV = "Ayesha Malik. Karachi, Pakistan. ayesha@example.com, 0300 1234567.\n"
    .'Experience: I built the order portal at Systems Limited in Karachi with Laravel and React on AWS. I moved our jobs to Node.js and C# services, '
    ."and I worked with Sara Khan on the PostgreSQL reports. The team used Jira and GitHub every day.\n"
    ."Skills: Laravel, React, Node.js, AWS, Jira\n"
    .'Education: BS Computer Science, FAST NUCES, 2021.';

describe('the prep\'s key terms', function () {
    it('takes its names and the terms its preparation and files use, never a sentence', function () {
        $device = assistPerson('pro');
        $prep = keytermPrep($device, ['company' => 'Mehran Foods', 'counterpart' => 'Sara Khan and Ali Raza', 'my_name' => 'Ayesha Malik'],
            prepInterviewResult(), [KEYTERM_CV]);

        $terms = app(PrepKeyTerms::class)->forPrep($prep);

        // Its names first, as the prep gives them; then the terms of the preparation and the files: tool words and the
        // words of a list or alone on a line; any other name there only when typed (an employer on the CV, a city
        // named only inside a sentence of the preparation, are not).
        expect(array_slice($terms, 0, 4))->toBe(['Mehran Foods', 'Sara Khan', 'Ali Raza', 'Ayesha Malik'])
            ->and($terms)->toContain('Laravel', 'React', 'AWS', 'Node.js', 'C#', 'Karachi', 'Pakistan', 'PostgreSQL', 'Jira', 'GitHub', 'SAP', 'FAST', 'NUCES')
            ->and($terms)->not->toContain('Systems Limited', 'Computer Science', 'Sales Executive', 'Faisalabad');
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

    it('never takes a word with a digit but a short tool form, nor a word over 20 characters: no password, key or postcode', function () {
        $device = assistPerson('pro');
        $prep = keytermPrep($device, [], [], ["We deploy on AWS with S3 and EC2 at our office in London SW1A 1AA.\n"
            ."Skills: ES6, Vue3, Web3, HTML5, Java17, Win10\nHandles: Ali786, Pak123\n"
            .'The key is AKIAIOSFODNN7EXAMPLE and the password is Passw0rdX for AyeshaMalik92 on Supercalifragilisticexpialidocious.']);

        $terms = app(PrepKeyTerms::class)->forPrep($prep);

        expect($terms)->toContain('AWS', 'S3', 'EC2', 'ES6', 'Vue3', 'Web3', 'HTML5', 'Java17', 'Win10')
            ->and($terms)->not->toContain('AKIAIOSFODNN7EXAMPLE', 'Passw0rdX', 'AyeshaMalik92', 'SW1A', 'Ali786', 'Pak123', 'Supercalifragilisticexpialidocious');
        foreach ($terms as $term) {
            expect($term)->not->toMatch('/\p{L}*\d\p{L}+\d*|\S{21,}/u');
        }
    });

    it('takes no person from the files: a referee or a colleague on a CV goes only when the person typed the name too', function () {
        $device = assistPerson('pro');
        $cv = keytermPrep($device, ['company' => 'Mehran Foods'], [], [KEYTERM_CV."\nReferences: Sara Khan, Engineering Manager. Sara can tell you more."]);
        $terms = app(PrepKeyTerms::class)->forPrep($cv);
        expect($terms)->toContain('Mehran Foods', 'Laravel', 'Karachi', 'PostgreSQL')
            ->and($terms)->not->toContain('Sara Khan', 'Sara', 'Khan', 'Ayesha Malik', 'Ayesha', 'Malik', 'Systems Limited', 'Engineering Manager');

        // Typed in a field of the prep (here what to discuss), the name goes.
        $typed = keytermPrep($device, ['to_discuss' => 'Ask Sara Khan about the reports'], [], [KEYTERM_CV]);
        expect(app(PrepKeyTerms::class)->forPrep($typed))->toContain('Sara Khan')->not->toContain('Ayesha Malik');

        // One name alone inside a file's sentence is a person as much: only when typed.
        $bilal = "I worked with Bilal on the payments API.\nSkills: Laravel";
        expect(app(PrepKeyTerms::class)->forPrep(keytermPrep($device, [], [], [$bilal])))->toBe(['Laravel']);
        expect(app(PrepKeyTerms::class)->forPrep(keytermPrep($device, ['goals' => 'Thank Bilal for the intro'], [], [$bilal])))->toContain('Bilal', 'Laravel');
    });

    it('splits only the people, never a company: Procter & Gamble, AT&T, Marks and Spencer and an Urdu name stay whole', function () {
        $device = assistPerson('pro');
        $names = fn (array $fields, array $result = []): array => app(PrepKeyTerms::class)->forPrep(keytermPrep($device, $fields, $result));

        // A typed name keeps its digits and long words: big employers' names have them.
        expect($names(['company' => '10Pearls', 'counterpart' => 'Sara Khan']))->toBe(['10Pearls', 'Sara Khan'])
            ->and($names(['company' => 'i2c Inc']))->toBe(['i2c Inc'])
            ->and($names(['company' => 'Zong 4G', 'counterpart' => 'Nadia']))->toBe(['Zong 4G', 'Nadia'])
            ->and($names(['company' => 'Channel 4']))->toBe(['Channel 4']);
        expect($names(['company' => 'Procter & Gamble', 'counterpart' => 'Sara Khan & Ali Raza']))->toBe(['Procter & Gamble', 'Sara Khan', 'Ali Raza'])
            ->and($names(['company' => 'AT&T', 'counterpart' => 'Nadia or Bilal']))->toBe(['AT&T', 'Nadia', 'Bilal'])
            ->and($names(['company' => '(Marks and Spencer)'], ['company' => 'Marks and Spencer', 'counterpart' => 'Farah and Omar']))->toBe(['Marks and Spencer', 'Farah', 'Omar'])
            ->and($names(['company' => ' – میزان بینک – ', 'my_name' => 'عائشہ ملک.']))->toBe(['میزان بینک', 'عائشہ ملک']);
    });

    it('keeps a word alone on its line or in a list, and drops headings', function () {
        $device = assistPerson('pro');
        $prep = keytermPrep($device, [], [], ["Skills: Laravel, React, and Docker\nKubernetes\nTerraform\nKey Achievements\nMeanwhile, the team grew.\nCut costs by a third.\n"
            ."I built React Native apps for Karachi Port Trust.\nKarachi, Pakistan"]);

        $terms = app(PrepKeyTerms::class)->forPrep($prep);

        // React and Karachi go as the list has them, though a longer name of theirs (perhaps a person's) does not.
        expect($terms)->toContain('Laravel', 'React', 'Docker', 'Kubernetes', 'Terraform', 'Karachi', 'Pakistan')
            ->and($terms)->not->toContain('Skills', 'Key Achievements', 'Key', 'Achievements', 'Meanwhile', 'Cut', 'React Native', 'Native', 'Karachi Port Trust');
    });

    it('finds names that start a sentence, never a lone first word', function () {
        expect(PrepKeyTerms::candidates('Sara Khan joined the team. Tell me about Ayesha Malik. Laravel runs it.'))->toBe(['Sara Khan', 'Ayesha Malik']);
    });

    it('reads the prep again once it or its files change', function () {
        $device = assistPerson('pro');
        $prep = keytermPrep($device, ['company' => 'Mehran Foods'], [], ['We use GitHub daily.']);
        expect(app(PrepKeyTerms::class)->forPrep($prep))->toBe(['Mehran Foods', 'GitHub']);

        AssistPrepItem::query()->create(['assist_prep_id' => $prep->id, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id,
            'section' => 'about_me', 'kind' => 'text', 'text' => 'We moved to PostgreSQL.', 'status' => 'ready', 'position' => 1]);
        expect(app(PrepKeyTerms::class)->forPrep($prep))->toBe(['Mehran Foods', 'GitHub', 'PostgreSQL']);

        $this->travel(1)->seconds();
        $prep->forceFill(['company' => 'Indus Motors'])->save();
        expect(app(PrepKeyTerms::class)->forPrep($prep->fresh())[0])->toBe('Indus Motors');
    });

    it('forgets what it kept of a prep when the prep is deleted', function () {
        $device = assistPerson('pro');
        $prep = keytermPrep($device, ['company' => 'Mehran Foods'], [], [KEYTERM_CV]);
        app(PrepKeyTerms::class)->forPrep($prep);
        $key = PrepKeyTerms::scanKey($prep);
        expect(Cache::has($key))->toBeTrue();

        AssistRecords::erasePrep($prep);

        expect(Cache::has($key))->toBeFalse();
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

    it('gives a Practice session\'s prep to no recording, and leaves dictation as it is while a session runs', function () {
        $device = assistPerson('pro');
        $api = $this->api(Fx::token($device));
        $recording = keytermRecording($device);
        $dictation = fn (): array => $api->postJson('/api/stt/token', ['use_case' => 'dictation'])->assertOk()->json();
        $before = $dictation();
        // A Practice session pointed at the recording by hand: its captions stay plain.
        $prep = keytermPrep($device, ['company' => 'Mehran Foods'], [], [KEYTERM_CV]);
        AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id, 'assist_prep_id' => $prep->id,
            'capture_session_id' => $recording->id, 'mode' => 'fast', 'practice' => true, 'platform' => 'desktop', 'status' => 'active', 'started_at' => now()]);

        $grant = $api->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $recording->id])->assertOk()->json();
        expect($grant['keyterms'])->toBe([])->and(keytermQuery($grant['grants'][0]['ws_url'])['min_turn_silence'])->toBe('80');

        // A live session on the same recording: dictation's token is the same as before it.
        AssistSession::query()->where('practice', true)->update(['status' => 'ended']);
        $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast', 'prep_id' => $prep->id, 'recording_session_id' => $recording->id])->assertCreated();
        $during = $dictation();
        expect($during['keyterms'])->toBe($before['keyterms'])->and($during['provider'])->toBe($before['provider']);
        if (isset($before['grants'][0]['ws_url'])) {
            expect(keytermQuery($during['grants'][0]['ws_url']))->toBe(keytermQuery($before['grants'][0]['ws_url']));
        }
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

describe('the engine that hears the prep\'s names', function () {
    it('gives them only to an AssemblyAI captions token, whose stream takes them back at the end; Soniox gets the project\'s terms only', function () {
        keytermEngines();
        $device = assistPerson('pro');
        $api = $this->api(Fx::token($device));
        $recording = keytermRecording($device);
        $project = keytermProject($device, $recording);
        keytermNamedSession($device, $recording);
        $captions = fn (array $extra = []): array => $api->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $recording->id,
            'client_id' => $project->id, 'channels' => ['me', 'client'], ...$extra])->assertOk()->json();

        // AssemblyAI: the names, in the token and its first message, and the assistant's turn silence.
        $assemblyai = $captions();
        expect($assemblyai['provider'])->toBe('assemblyai')->and(array_slice($assemblyai['keyterms'], 0, 2))->toBe(['Mehran Foods', 'Sara Khan'])
            ->and($assemblyai['keyterms'])->toContain('Acme Holdings');

        // Soniox, where AssemblyAI has no key, carries its terms in the first message, for the whole stream: the project's
        // and the server's only.
        app(CredentialVault::class)->forget('assemblyai', 'api_key');
        $soniox = $captions(['protocols' => ['soniox_rt']]);
        expect($soniox['provider'])->toBe('soniox')->and($soniox['keyterms'])->toBe(['Acme Holdings']);
        foreach ($soniox['grants'] as $grant) {
            expect($grant['init_messages'][0]['context']['terms'] ?? null)->toBe(['Acme Holdings']);
        }
    });

    it('gives a Soniox stream that takes over from a busy AssemblyAI the project\'s terms only', function () {
        keytermEngines();
        $device = assistPerson('pro');
        $api = $this->api(Fx::token($device));
        $recording = keytermRecording($device);
        $project = keytermProject($device, $recording);
        keytermNamedSession($device, $recording);
        // AssemblyAI's minute is used up: an app that speaks Soniox's stream streams from Soniox. The count is per clock
        // minute, so the clock is held: one that moved on to the next minute would find AssemblyAI free again.
        $this->freezeTime();
        Cache::put(AdmittedStart::accountKey('assemblyai', intdiv(now()->getTimestamp(), 60)), (int) app(SettingsRepository::class)->get(StreamingStarts::SETTING), 120);

        $soniox = $api->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $recording->id, 'client_id' => $project->id,
            'channels' => ['me', 'client'], 'protocols' => ['soniox_rt']])
            ->assertOk()->assertJsonPath('provider', 'soniox')->json();
        expect($soniox['keyterms'])->toBe(['Acme Holdings']);
        foreach ($soniox['grants'] as $grant) {
            expect($grant['init_messages'][0]['context']['terms'] ?? null)->toBe(['Acme Holdings']);
        }
    });

    it('never puts a prep\'s name in a token of any engine but AssemblyAI', function () {
        keytermEngines();
        $device = assistPerson('pro');
        $api = $this->api(Fx::token($device));
        $recording = keytermRecording($device);
        keytermNamedSession($device, $recording);
        $names = ['Mehran Foods', 'Mehran', 'Sara Khan', 'Sara', 'Laravel', 'Karachi'];
        $ask = fn (array $extra = []) => $api->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $recording->id, 'channels' => ['me', 'client'], ...$extra])->assertOk();

        $tokens = [];
        app(SettingsRepository::class)->set('routing.live', ['ur' => ['soniox']]);
        $tokens['soniox by the list, Urdu'] = $ask(['language' => 'ur', 'protocols' => ['soniox_rt']]);
        // AssemblyAI's minute used up, on a held clock (the count is per clock minute).
        $this->freezeTime();
        Cache::put(AdmittedStart::accountKey('assemblyai', intdiv(now()->getTimestamp(), 60)), (int) app(SettingsRepository::class)->get(StreamingStarts::SETTING), 120);
        $tokens['soniox'] = $ask(['protocols' => ['soniox_rt']]);
        foreach ($tokens as $engine => $response) {
            expect($response->json('provider'))->not->toBe('assemblyai', $engine);
            $body = rawurldecode((string) $response->getContent());
            foreach ($names as $name) {
                expect(str_contains($body, $name))->toBeFalse("{$engine} carries {$name}");
            }
        }
        // AssemblyAI's own token has them (the control).
        Cache::forget(AdmittedStart::accountKey('assemblyai', intdiv(now()->getTimestamp(), 60)));
        expect($ask()->assertJsonPath('provider', 'assemblyai')->json('keyterms'))->toContain('Mehran Foods')->toContain('Sara Khan');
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

        // The recording's project: its terms come back in `restore`.
        $client = Client::factory()->create(['user_id' => $device->user_id, 'workspace_id' => $device->workspace_id]);
        $client->keyterms()->create(['term' => 'Acme Holdings']);
        $recording->forceFill(['client_id' => $client->id])->save();
        $withProject = $api->postJson('/api/assist/sessions/'.$start->json('session.id').'/token')->assertOk()->json('captions');
        expect($withProject['assemblyai']['restore']['keyterms_prompt'])->toBe(['Acme Holdings'])
            ->and($withProject['keyterms'])->toContain('Acme Holdings')->and($withProject['keyterms'][0])->toBe('Mehran Foods');

        // The recording's language on another engine: the AssemblyAI messages all the same, for a stream the device
        // moves to an AssemblyAI language (the chip); the apps send them only to AssemblyAI streams.
        app(SettingsRepository::class)->set('provider.live_captions', 'azure_mai');
        $api->postJson('/api/assist/sessions/'.$start->json('session.id').'/token')->assertOk()
            ->assertJsonPath('captions.keyterms', $withProject['keyterms'])->assertJsonPath('captions.assemblyai', $withProject['assemblyai']);
    });

    it('finds the same words while numbers are kept from the engines, and sends none with a digit', function () {
        checkNumbers();
        $device = assistPerson('pro');
        $prep = keytermPrep($device, [], [], ["We deploy on AWS with S3 and EC2 at our office in London SW1A 1AA.\n"
            ."Skills: ES6, Vue3, Web3, HTML5, Java17, Win10\nHandles: Ali786, Pak123\n"
            .'The key is AKIAIOSFODNN7EXAMPLE and the password is Passw0rdX for AyeshaMalik92 on Supercalifragilisticexpialidocious.']);

        $found = PrepKeyTerms::candidates((string) $prep->items()->withoutGlobalScopes()->value('text'));

        expect($found)->toContain('AWS', 'S3', 'EC2', 'ES6', 'Vue3', 'Web3', 'HTML5', 'Java17', 'Win10')
            ->and($found)->not->toContain('AKIAIOSFODNN7EXAMPLE', 'Passw0rdX', 'AyeshaMalik92', 'SW1A', 'Ali786', 'Pak123', 'Supercalifragilisticexpialidocious');
        foreach ($found as $term) {
            expect($term)->not->toMatch('/\p{L}*\d\p{L}+\d*|\S{21,}/u');
        }
        // An engine gets none of those with a digit.
        $sent = app(PrepKeyTerms::class)->forPrep($prep);
        expect($sent)->toContain('AWS')->and(implode(' ', $sent))->not->toMatch('/\d/');
    });

    it('sends a typed name without its number, and no name whose only word has a digit, while numbers are kept from the engines', function () {
        checkNumbers();
        $device = assistPerson('pro');
        $names = fn (array $fields): array => app(PrepKeyTerms::class)->forPrep(keytermPrep($device, $fields));

        expect($names(['company' => '10Pearls', 'counterpart' => 'Sara Khan']))->toBe(['Sara Khan'])
            ->and($names(['company' => 'Zong 4G', 'counterpart' => 'Nadia']))->toBe(['Zong', 'Nadia'])
            ->and($names(['company' => 'Channel 4']))->toBe(['Channel'])
            ->and($names(['company' => 'Supercalifragilisticexpialidocious']))->toBe(['Supercalifragilisticexpialidocious']);
    });

    it('gives the engines no number from the prep\'s files, its typed names or the project', function () {
        checkNumbers();
        $device = assistPerson('pro');
        $recording = keytermRecording($device);
        keytermProject($device, $recording)->keyterms()->create(['term' => 'SAR 9,750']);
        $prep = keytermPrep($device, ['company' => 'Studio 54', 'counterpart' => 'Sara Khan'], [],
            ["Our fee is EGP50 for each page, and VAT15 and FY27 apply.\nSkills: Laravel, Vue3\nRates: 4,500 AED, 15%\n"]);

        $captions = $this->api(Fx::token($device))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast', 'prep_id' => $prep->id,
            'recording_session_id' => $recording->id])->assertCreated()->json('captions');

        expect($captions['keyterms'])->toContain('Studio', 'Sara Khan', 'Acme Holdings', 'Laravel')
            ->and($captions['assemblyai']['update']['keyterms_prompt'])->toBe($captions['keyterms'])
            ->and($captions['assemblyai']['restore']['keyterms_prompt'])->toBe(['Acme Holdings'])
            ->and(implode(' ', $captions['keyterms']))->not->toMatch('/[\p{N}%\p{Sc}]|EGP|VAT|FY/u');
    });

    it('is null for Practice and a session without a recording, whose own captions carry the terms', function () {
        $device = assistPerson('pro');
        $api = $this->api(Fx::token($device));
        $prep = keytermPrep($device, ['company' => 'Mehran Foods'], [], [KEYTERM_CV]);

        $live = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast', 'prep_id' => $prep->id])->assertCreated();
        // Since 1.10.11 the session has no captions key of its own either (`stt` null).
        expect($live->json('captions'))->toBeNull()->and($live->json('stt'))->toBeNull();
        $api->postJson('/api/assist/sessions/'.$live->json('session.id').'/end')->assertOk();

        $practice = $api->postJson('/api/assist/sessions', ['platform' => 'desktop', 'practice' => true, 'prep_id' => $prep->id])->assertCreated();
        expect($practice->json('captions'))->toBeNull();
    });

    it('gives the AssemblyAI messages whatever language the recording was stored in, so a switch to an AssemblyAI language gets its restore', function () {
        keytermEngines();
        $device = assistPerson('pro');
        $api = $this->api(Fx::token($device));
        // Urdu on Soniox, English on AssemblyAI (the console's routes): the recording was started in Urdu.
        app(SettingsRepository::class)->set('routing.live', ['ur' => ['soniox'], 'en' => ['assemblyai']]);
        $recording = keytermRecording($device, ['language' => 'ur']);
        $start = keytermNamedSession($device, $recording);

        // The start's answer and a refresh's alike.
        foreach ([$start['captions'], $api->postJson('/api/assist/sessions/'.$start['session']['id'].'/token')->assertOk()->json('captions')] as $captions) {
            expect($captions['assemblyai'])->not->toBeNull()
                ->and($captions['assemblyai']['update']['keyterms_prompt'])->toContain('Mehran Foods')->toContain('Sara Khan')
                ->and($captions['assemblyai']['update']['min_turn_silence'])->toBe(128)
                ->and($captions['assemblyai']['restore'])->toBe(['type' => 'UpdateConfiguration', 'keyterms_prompt' => [], 'min_turn_silence' => 80]);
        }
        // The device's own Urdu stream is Soniox, without the names; switched to English, it is AssemblyAI with them,
        // and the block above takes them back at the end.
        $urdu = $api->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $recording->id, 'language' => 'ur', 'protocols' => ['soniox_rt']])->assertOk();
        expect($urdu->json('provider'))->toBe('soniox')->and($urdu->json('keyterms'))->not->toContain('Mehran Foods');
        $english = $api->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $recording->id, 'language' => 'en'])->assertOk();
        expect($english->json('provider'))->toBe('assemblyai')->and($english->json('keyterms'))->toContain('Mehran Foods');
    });

    it('gives each AssemblyAI model its own turn silence, so a stream gets back exactly what it had', function () {
        keytermEngines();
        $device = assistPerson('pro');
        $api = $this->api(Fx::token($device));
        $recording = keytermRecording($device, ['language' => 'en']);
        $start = keytermNamedSession($device, $recording);
        $refresh = fn (array $start): array => $api->postJson('/api/assist/sessions/'.$start['session']['id'].'/token')->assertOk()->json('captions.assemblyai');

        // Fastest (80 ms) on Universal-3.6 Pro; Fast English never ends a line before 320 ms.
        $pro = ['update' => 128, 'restore' => 80];
        $fast = ['update' => 320, 'restore' => 320];
        expect($start['captions']['assemblyai']['turn_silence'])->toBe(['universal-3-6-pro' => $pro, 'assemblyai-stt-3-7-realtime' => $fast])
            ->and($refresh($start)['turn_silence'])->toBe($start['captions']['assemblyai']['turn_silence']);

        // Each value is what that model's own grant streams with: plain captions' and the assistant's.
        foreach ([false, true] as $fastEnglish) {
            app(SettingsRepository::class)->set('assemblyai.fast_english', $fastEnglish);
            $model = $fastEnglish ? 'assemblyai-stt-3-7-realtime' : 'universal-3-6-pro';
            $api->postJson('/api/assist/sessions/'.$start['session']['id'].'/end')->assertOk();
            $plain = $api->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $recording->id, 'language' => 'en'])->assertOk();
            expect(keytermQuery($plain->json('grants.0.ws_url')))->toMatchArray(['speech_model' => $model, 'min_turn_silence' => (string) ($fastEnglish ? $fast : $pro)['restore']]);
            $start = keytermNamedSession($device, $recording);
            $assisted = $api->postJson('/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $recording->id, 'language' => 'en'])->assertOk();
            expect(keytermQuery($assisted->json('grants.0.ws_url'))['min_turn_silence'])->toBe((string) ($fastEnglish ? $fast : $pro)['update'])
                // The messages themselves follow the recording's language's model, as before.
                ->and($start['captions']['assemblyai']['restore']['min_turn_silence'])->toBe(($fastEnglish ? $fast : $pro)['restore'])
                ->and($start['captions']['assemblyai']['update']['min_turn_silence'])->toBe(($fastEnglish ? $fast : $pro)['update']);
        }

        // A slower setting of the admin's: both models keep it.
        app(SettingsRepository::class)->set('assemblyai.streaming_mode', 'max_accuracy');
        expect($refresh($start)['turn_silence'])->toBe(['universal-3-6-pro' => ['update' => 512, 'restore' => 512], 'assemblyai-stt-3-7-realtime' => ['update' => 512, 'restore' => 512]]);
    });
});
