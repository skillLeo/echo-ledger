<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Admin\Pages\Settings;
use App\Filament\Support\HintLine;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Transcript;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Assist\PrepKeyTerms;
use App\Services\EngineComparison;
use App\Services\SettingsRepository;
use App\Services\SettingsTransfer;
use App\Services\TranscriptStore;
use App\Services\Workspaces\ChangeSwitch;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use App\Stt\Data\Word;
use App\Stt\SttManager;
use App\Stt\TranscriptNormalizer;
use Filament\Facades\Filament;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

/*
| A change of what people read starts with our own test account and reaches customers after that: one setting with three
| values, off, the test account only, everyone. The first change behind it is riyals (App\Services\RiyalWords). Off, a
| finished text and the words an engine gets are byte for byte as before. All calls and people are invented.
*/

/** The values of the switch, and for whom each one is on: our test account, a customer. */
dataset('riyal switch', [
    'never set' => [null, false, false],
    'off' => ['off', false, false],
    'the test account only' => ['test', true, false],
    'everyone' => ['everyone', true, true],
    'a value nobody knows' => ['yes', false, false],
]);

function setRiyalSwitch(?string $value): void
{
    if ($value !== null) {
        app(SettingsRepository::class)->set('changes.riyals', $value);
    }
}

/** A person with a workspace of their own, our test account or a customer. */
function riyalPerson(bool $isTest): User
{
    $person = User::factory()->create();
    Workspace::query()->whereKey($person->current_workspace_id)->update(['is_test' => $isTest]);

    return $person;
}

/** A call of [$person] whose engine wrote [$line], as the server saved it. */
function switchedRiyalCall(User $person, string $line, TranscriptKind $kind = TranscriptKind::Final): Transcript
{
    $call = CaptureSession::factory()->create(['user_id' => $person->id]);
    $transcript = $call->transcripts()->create(['kind' => $kind, 'provider' => SttProviderKey::AssemblyAi->value, 'status' => TranscriptStatus::Processing, 'language' => 'en']);
    $words = array_map(fn (string $word, int $n): Word => new Word($word, $n * 300, $n * 300 + 250, 0.9), explode(' ', $line), array_keys(explode(' ', $line)));
    $segments = [new Segment(1, 'Me', 0, 9000, $line, $words)];

    return app(TranscriptStore::class)->complete($transcript, new NormalizedTranscript(TranscriptNormalizer::plainText($segments), $segments, 'en'))->refresh();
}

it('mends a finished text only where the switch is on', function (?string $value, bool $test, bool $customer): void {
    setRiyalSwitch($value);

    foreach ([[true, $test], [false, $customer]] as [$isTest, $isOn]) {
        expect(switchedRiyalCall(riyalPerson($isTest), 'It is 7,500 reals.')->segments[0]['text'])->toBe($isOn ? 'It is 7,500 riyals.' : 'It is 7,500 reals.');
    }
})->with('riyal switch');

it('keeps a finished text byte for byte as before where the switch is off', function (?string $value, bool $isTest): void {
    setRiyalSwitch($value);
    $saved = fn (string $line): array => array_map(strval(...), array_intersect_key(switchedRiyalCall(riyalPerson($isTest), $line)->getRawOriginal(), array_flip(['segments', 'text', 'search_text', 'meta', 'edited_at', 'language'])));

    // The same call with another word of five letters, which no rule ever looked at.
    expect($saved('It is 7,500 reals.'))->toBe(str_replace('tiles', 'reals', $saved('It is 7,500 tiles.')));
})->with(['never set' => [null, true], 'off, our test account' => ['off', true], 'off, a customer' => ['off', false], 'the test account only, a customer' => ['test', false]]);

it('mends a comparison run that becomes the transcript only where the switch is on', function (?string $value, bool $test, bool $customer): void {
    setRiyalSwitch($value);

    foreach ([[true, $test], [false, $customer]] as [$isTest, $isOn]) {
        $final = switchedRiyalCall(riyalPerson($isTest), 'It is 100 tiles.');
        $run = $final->captureSession->transcripts()->create(['kind' => TranscriptKind::Trial, 'provider' => SttProviderKey::Soniox->value, 'status' => TranscriptStatus::Completed, 'language' => 'en',
            'text' => 'Me: It is 7,500 reals.', 'segments' => [['speaker' => 'Me', 'channel' => 1, 'start_ms' => 0, 'end_ms' => 9000, 'text' => 'It is 7,500 reals.']]]);
        app(EngineComparison::class)->useAsTranscript($run);

        expect($run->refresh()->segments[0]['text'])->toBe($isOn ? 'It is 7,500 riyals.' : 'It is 7,500 reals.');
    }
})->with('riyal switch');

it('leaves a currency out of the words for an engine only where the switch is on', function (?string $value, bool $test, bool $customer): void {
    setRiyalSwitch($value);
    app(SettingsRepository::class)->set('vocabulary.keyterms', ['dirhams', 'EchoLedger']);
    $stt = app(SttManager::class);

    foreach ([[true, $test], [false, $customer]] as [$isTest, $isOn]) {
        $person = riyalPerson($isTest);
        $client = Client::factory()->create(['user_id' => $person->id, 'workspace_id' => $person->current_workspace_id]);
        $client->keyterms()->createMany([['term' => 'riyals'], ['term' => 'Farah Khan']]);
        $all = ['riyals', 'Farah Khan', 'dirhams', 'EchoLedger'];

        expect($stt->keytermsFor($client))->toBe($isOn ? ['Farah Khan', 'EchoLedger'] : $all)
            // A Madad call never gets one, whatever this switch says.
            ->and($stt->keytermsFor($client, neverNumbers: true))->toBe(['Farah Khan', 'EchoLedger'])
            // A call without a project: the words of every recording, for the workspace it is in.
            ->and($stt->keytermsFor(null, workspaceId: $person->current_workspace_id))->toBe($isOn ? ['EchoLedger'] : ['dirhams', 'EchoLedger'])
            ->and(app(PrepKeyTerms::class)->merged(null, null, ['names' => ['Omar'], 'terms' => ['SAR']], $person->current_workspace_id))
            ->toBe($isOn ? ['Omar', 'EchoLedger'] : ['Omar', 'dirhams', 'EchoLedger', 'SAR']);
    }
})->with('riyal switch');

it('says under a typed currency that it is not used only where the switch is on', function (?string $value, bool $test, bool $customer): void {
    setRiyalSwitch($value);

    foreach ([[true, $test], [false, $customer]] as [$isTest, $isOn]) {
        $this->actingAs(riyalPerson($isTest));
        expect(HintLine::for('riyals') !== null)->toBe($isOn)->and(HintLine::forMany(['riyals', 'Farah Khan']) !== null)->toBe($isOn)
            ->and(HintLine::isLive())->toBe($isOn);
    }
})->with('riyal switch');

it('says of a currency with a number just what an engine gets of it', function (): void {
    checkNumbers();
    setRiyalSwitch('everyone');
    $person = riyalPerson(false);
    $this->actingAs($person);
    $client = Client::factory()->create(['user_id' => $person->id, 'workspace_id' => $person->current_workspace_id]);
    $client->keyterms()->create(['term' => '100 Saudi riyals']);

    expect(app(SttManager::class)->keytermsFor($client))->toBe([])
        ->and(HintLine::for('100 Saudi riyals'))->toContain('This is saved, but not used for listening.')
        // The name of a contact is always listened for, and Dinar is a name too.
        ->and(HintLine::for('Dinar', isPerson: true))->toBeNull()->and(HintLine::for('Farah 54', isPerson: true))->toContain('“Farah”');
});

it('keeps what was mended when the switch is turned off again, and mends nothing more', function (): void {
    $person = riyalPerson(true);
    setRiyalSwitch('test');
    $before = switchedRiyalCall($person, 'It is 7,500 reals.');
    setRiyalSwitch('off');
    $before->changeMeta(fn (array $meta): array => [...$meta, 'seen' => true]);

    expect($before->refresh()->segments[0]['mended'][0]['heard'])->toBe('7,500 reals')->and($before->text)->toContain('7,500 riyals')->and($before->search_text)->toContain('7,500 reals')
        ->and(switchedRiyalCall($person, 'It is 7,500 reals.')->text)->toContain('7,500 reals');
});

it('has one row in the settings with the three values, off until somebody chooses', function (): void {
    Filament::setCurrentPanel('app');
    $this->provesOnSignIn = true;
    $this->signInAsAdmin();
    $page = $this->panelComponent(Settings::class)->assertSee('Write “riyals” where an engine wrote “reals”')->assertSee('Our test account only')
        ->assertFormSet(['changes_riyals' => 'off'])->assertSee('No account is marked as a test account yet.');

    $page->call('save')->assertHasNoFormErrors();
    expect(Setting::query()->where('key', 'changes.riyals')->value('value'))->toBe('off');
    foreach (['test', 'everyone', 'off'] as $value) {
        $page->fillForm(['changes_riyals' => $value])->call('save')->assertHasNoFormErrors();
        expect(app(SettingsRepository::class)->get('changes.riyals'))->toBe($value);
    }
    $page->fillForm(['changes_riyals' => 'yes'])->call('save')->assertHasFormErrors(['changes_riyals']);
    expect(app(SettingsRepository::class)->get('changes.riyals'))->toBe('off');

    riyalPerson(true);
    $this->panelComponent(Settings::class)->assertDontSee('No account is marked as a test account yet.');
});

it('starts every such change as off', function (): void {
    expect(array_intersect_key(SettingsRepository::DEFAULTS, ChangeSwitch::CHANGES))->toBe(array_fill_keys(array_keys(ChangeSwitch::CHANGES), 'off'));
});

it('is never in a settings file, so an old file cannot open it for customers', function (): void {
    expect(array_filter(SettingsTransfer::PORTABLE, fn (string $key): bool => str_starts_with($key, 'changes.')))->toBe([]);
});
