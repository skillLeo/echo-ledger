<?php

declare(strict_types=1);

use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Filament\Support\SettingsContext;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Madad\RememberedNames;
use App\Services\TranscriptEditor;
use App\Stt\SttManager;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * "Remember this for Khalid?" after a corrected name (md_people, docs/MADAD_API.md, MA-10d): a Yes corrects later texts, as
 * before, and the name also goes to that person's own words, which a live call listens for. Never a number.
 */

require_once __DIR__.'/../V2/Support/parity_world.php';

beforeEach(function () {
    [$this->owner] = webParityWorld();
    $this->rec = CaptureSession::query()->where('user_id', $this->owner->id)->orderByDesc('started_at')->firstOrFail();
    $this->khalid = Client::query()->findOrFail($this->rec->client_id);
    $this->khalid->update(['name' => 'Khalid']);
    $this->other = Client::query()->create(['workspace_id' => $this->khalid->workspace_id, 'user_id' => $this->owner->id, 'name' => 'Somebody else']);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
});

function rememberPage(object $test): Testable
{
    webParityDesign(true);
    app('auth')->forgetGuards();
    SettingsContext::forget();
    $test->actingAs($test->owner->fresh(), 'web');

    return Livewire::test(ViewCaptureSession::class, ['record' => $test->rec->id]);
}

function rememberCorrection(object $test, string $from, string $to, ?Client $person = null): mixed
{
    $device = Device::query()->where('user_id', $test->owner->id)->first()
        ?? Device::query()->forceCreate(['workspace_id' => $test->khalid->workspace_id, 'user_id' => $test->owner->id, 'name' => 'Laptop', 'platform' => 'macos', 'app_version' => '2.3.0']);

    return $test->withToken($device->createToken('device', Device::ABILITIES, now()->addDay())->plainTextToken)
        ->postJson('/api/vocabulary/replacements', ['from' => $from, 'to' => $to, 'client_id' => ($person ?? $test->khalid)->id]);
}

/** What an engine of the next call with this person is told to listen for. */
function rememberListensFor(Client $person): array
{
    return app(SttManager::class)->keytermsFor($person->fresh(), neverNumbers: true);
}

it('puts a corrected name among that person\'s words, so the next call listens for it, and among nobody else\'s', function () {
    rememberCorrection($this, 'Fara', 'Farah')->assertCreated()->assertJsonPath('replacements.0.to', 'Farah')->assertJsonPath('remembered', 'listed');
    rememberCorrection($this, 'Fera', 'farah')->assertCreated()->assertJsonPath('remembered', null);
    rememberCorrection($this, 'Farrah', 'FARAH')->assertCreated()->assertJsonPath('remembered', 'listed');

    expect($this->khalid->keytermList())->toBe(['Farah'])
        ->and(rememberListensFor($this->khalid))->toContain('Farah')
        ->and($this->other->keytermList())->toBe([])
        ->and(rememberListensFor($this->other))->not->toContain('Farah');
});

it('knows a name from a word that is only spelled right, in every script, and never takes a number', function (string $to, bool $is_name) {
    expect(RememberedNames::mayBeName($to))->toBe($is_name);
})->with([
    'a name' => ['Farah Khan', true],
    'a name that begins small' => ['al Noor', true],
    'Arabic' => ['خالد', true],
    'Urdu' => ['فرح خان', true],
    'a small word' => ['their', false],
    'an amount' => ['5,000', false],
    'an amount in words' => ['خمسة آلاف', false],
    'a name with a number' => ['Studio 54', false],
    'six words' => ['One Two Red Four Blue Six', false],
]);

it('corrects a word that is no name, and leaves the person\'s words alone', function () {
    rememberCorrection($this, 'there', 'their')->assertCreated()->assertJsonPath('replacements.0.to', 'their')->assertJsonPath('remembered', null);
    rememberCorrection($this, 'studio', 'Studio 54')->assertStatus(422)->assertJsonPath('code', 'number_rule');
    expect($this->khalid->keytermList())->toBe([]);
});

it('says when the person\'s words are full, and the correction is saved all the same', function () {
    $this->khalid->keyterms()->createMany(array_map(static fn (int $n): array => ['term' => 'Word'.$n], range(1, 200)));
    rememberCorrection($this, 'Fara', 'Farah')->assertCreated()->assertJsonPath('replacements.0.to', 'Farah')->assertJsonPath('remembered', 'full');
    rememberPage($this)->call('learnRule', 'Omer', 'Omar')->assertReturned(['ok' => true])
        ->assertNotified('“Omar” is written from now on. The word list of Khalid is full, so a live call may still get it wrong.');
    expect($this->khalid->keyterms()->count())->toBe(200)->and(array_column($this->khalid->fresh()->replacements, 'to'))->toBe(['Omar', 'Farah']);
});

it('refuses another person\'s project as before', function () {
    $theirs = Client::query()->create(['workspace_id' => $this->khalid->workspace_id, 'user_id' => User::factory()->create()->id, 'name' => 'Not mine']);
    rememberCorrection($this, 'Fara', 'Farah', $theirs)->assertNotFound();
    expect($theirs->keytermList())->toBe([]);
});

it('asks and answers on the recording\'s page in the new words', function () {
    $html = (string) rememberPage($this)->html();
    expect($html)->toContain('Remember for next time:')->toContain('aria-label="Remember this"')->toContain('From now on “<bdi><strong x-text="r.from">')
        ->not->toContain('Always write “')->not->toContain('vocabulary so the engine');

    rememberPage($this)->call('learnRule', 'Fara', 'Farah')->assertReturned(['ok' => true])->assertNotified('“Farah” is remembered for Khalid');
    rememberPage($this)->call('addToVocabulary', 'خالد')->assertReturned(['ok' => true])->assertNotified('“خالد” is remembered for Khalid');
    expect($this->khalid->keytermList())->toBe(['Farah', 'خالد']);
});

it('never offers a word with a number, also while the engines are still given them', function () {
    expect(TranscriptEditor::newTerms('the proforma is ready', 'the proforma for Faisalabad PO-4471 is ready', neverNumbers: true))->toBe(['Faisalabad']);
    $line = (string) $this->rec->finalTranscript()->firstOrFail()->segments[0]['text'];
    $state = rememberPage($this)->call('saveSegment', 0, $line.' Ask Faisalabad Mills for PO-4471 and Q3.')->effects['returns'][0] ?? [];
    expect($state['vocab'] ?? null)->toBe(['Ask', 'Faisalabad', 'Mills']);
});

it('changes nothing while People & projects is off', function () {
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, false, 0, [], [], 'off');
    expect(rememberCorrection($this, 'Fara', 'Farah')->assertCreated()->json())->toHaveKeys(['replacements'])->not->toHaveKey('remembered');
    $page = rememberPage($this);
    expect((string) $page->html())->toContain('Always write')->toContain('vocabulary so the engine gets it right next time:')->not->toContain('Remember for next time');
    $page->call('learnRule', 'Omer', 'Omar')->assertNotified('“Omer” is now written “Omar” for Khalid');
    expect($this->khalid->keytermList())->toBe([]);
});

it('has every word of it in Urdu', function () {
    foreach (['Remember this', 'Remember this for :project? From now on “:from” is written “:to”.', 'Remember for next time', 'Remember for :project:', 'Remember for next time:',
        'Remember “:term” for :project', 'Remember “:term”', '“:term” is remembered for :project', '“:term” is remembered',
        '“:to” is written from now on. The word list of :project is full, so a live call may still get it wrong.'] as $key) {
        expect(__($key, [], 'ur'))->not->toBe($key, $key);
    }
});
