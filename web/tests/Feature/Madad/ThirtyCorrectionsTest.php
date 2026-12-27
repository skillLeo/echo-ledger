<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Enums\WorkspaceRole;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\RelationManagers\KeytermsRelationManager;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\ClientFactSource;
use App\Models\Device;
use App\Models\User;
use App\Models\Workspace;
use App\Services\TranscriptStore;
use App\Services\Workspaces\Workspaces;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/after_world.php';
require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/call_tickets.php';

/*
| Thirty corrections of one invented account, each the whole way: the person corrects something, and the next call knows it.
| The right answers stand in fixtures/thirty_corrections.json and were written before the first run. Five of them are wrong on
| purpose. The next call is asked in the three ways it really asks: what its first ear is told to listen for, the pack the relay
| gets (the second ear, the advice), and the text that is written after it. The engines only pretend. What the relay does with
| the pack: services/assist-relay/tests/names_of_the_file.rs.
*/

uses(ApiClient::class);

/** @return array<string, list<array<string, mixed>>> */
function thirtySheet(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/fixtures/thirty_corrections.json'), true, 512, JSON_THROW_ON_ERROR);
}

/** @return array<string, array{0: array<string, mixed>}> the cases of [$group] by their id */
function thirtyCases(string $group): array
{
    return array_map(static fn (array $case): array => [$case], array_column(thirtySheet()[$group], null, 'id'));
}

/** The same numbers are said in every next call: no correction may touch one of them. */
const THIRTY_NUMBERS = 'It is 5,000 riyals, 40 percent, on 3 January at 4:30.';

/** What nobody corrects: a deal that has to stand in each next call exactly as it did. */
const THIRTY_DEAL = 1234;

beforeEach(function (): void {
    assistRelaySetUp();
    madadOpen(base_path('routes/madad'));
    madadFlag(['gt_captions', 'md_window', 'md_check', 'md_people'], true);
    config(['madad.MM-15a.a_minute' => 200]);
    Bus::fake();
    test()->travelTo(packTime('2026-12-25 11:00'));
    $this->me = thirtyPerson();
});

/** @return array{user: User, device: Device, file: Client, other: Client, now: CaptureSession, control: ClientFact} a person, two projects of theirs, and a call that runs now */
function thirtyPerson(?int $workspaceId = null): array
{
    $user = User::factory()->create(['timezone' => 'Asia/Riyadh']);
    $device = Fx::device($user, ['app_version' => '2.3.0', ...($workspaceId === null ? [] : ['workspace_id' => $workspaceId])]);
    $workspaceId === null || app(Workspaces::class)->addMember(Workspace::query()->findOrFail($workspaceId), $user, WorkspaceRole::Admin);
    callChecksFor($device, []);
    madadFlag(['gt_captions', 'md_window', 'md_check', 'md_people'], true);
    $file = Client::factory()->create(['user_id' => $user->id, 'workspace_id' => $device->workspace_id, 'name' => 'Harbour house', 'kind' => 'client']);
    $other = Client::factory()->create(['user_id' => $user->id, 'workspace_id' => $device->workspace_id, 'name' => 'Garden house', 'kind' => 'client']);
    $control = packDeal(packCall($file, '2026-12-20 10:00'), packTopic($file, 'paint', 'price', ['en' => 'Paint']), 1000, 'The paint is 1,234 riyals.', THIRTY_DEAL);

    return ['user' => $user, 'device' => $device, 'file' => $file, 'other' => $other, 'control' => $control,
        'now' => Fx::session($user, $device, ['status' => SessionStatus::Recording, 'workspace_id' => $device->workspace_id, 'started_at' => now(), 'ended_at' => null])];
}

function thirtyApi(array $me): object
{
    return test()->api(Fx::token($me['device']));
}

/** The call before: it is over, and the engine wrote [$line] in it. */
function thirtyCall(array $me, string $line, string $lang): CaptureSession
{
    $call = packCall($me['file'], '2026-12-25 10:00');
    $call->finalTranscript->update(['language' => substr($lang, 0, 2), 'completed_at' => now(), 'text' => $line, 'segments' => [
        ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 0, 'end_ms' => 4000, 'text' => $line], ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 5000, 'end_ms' => 9000, 'text' => 'Good.']]]);

    return $call->refresh();
}

/** The person types the right words into the first line of [$call], as in the app. The answer says what may be remembered. */
function thirtyTypes(array $me, CaptureSession $call, string $line): TestResponse
{
    $answer = thirtyApi($me)->patchJson("/api/transcripts/{$call->finalTranscript->id}", ['edits' => [['index' => 0, 'text' => $line]]])->assertOk();
    // The new words are read once more after it, and there is nothing in them that is a fact.
    ClientFactSource::query()->where('transcript_id', $call->finalTranscript->id)->update(['state' => 'read', 'read_at' => now()]);

    return $answer;
}

/** And says yes to "Remember this": the rule for later texts, and the name for the ears. */
function thirtyRemembers(array $me, string $from, string $to): TestResponse
{
    return thirtyApi($me)->postJson('/api/vocabulary/replacements', ['from' => $from, 'to' => $to, 'client_id' => $me['file']->id]);
}

/** What the relay gets for [$file] in the call that runs now, without the moment it was made and how many calls there are. */
function thirtyPack(array $me, ?Client $file = null): array
{
    app('auth')->forgetGuards(); // the relay asks, and nobody is signed in there
    $pack = packAsk($me['now']->id, ($file ?? $me['file'])->id)->assertOk()->json();

    return array_diff_key($pack, ['made_at' => true, 'version' => true, 'read' => true]);
}

/** @return list<string> every spelling of every name in [$pack] */
function thirtyNames(array $pack): array
{
    return array_merge(...array_map(static fn (array $name): array => array_values(array_intersect_key($name, ['en' => 1, 'ar' => 1, 'ur' => 1])), $pack['names'] ?? []));
}

/**
 * The next call of [$me] with [$file]: what its first ear listens for, its pack, and what is written when the engine hears [$line]
 * and the numbers.
 *
 * @return array{listens: list<string>, pack: array<string, mixed>, names: list<string>, text: string, numbers: string}
 */
function thirtyNext(array $me, string $line, string $lang, ?Client $file = null): array
{
    $file ??= $me['file'];
    $one = substr($lang, 0, 2);
    // A while later: one person does not begin ten calls in a minute.
    test()->travel(2)->minutes();
    $grant = thirtyApi($me)->postJson("/api/madad/calls/{$me['now']->id}/ear1", ['sides' => ['client' => ['language' => $one, 'into' => $one === 'en' ? 'ar' : 'en']], 'reports_all' => true, 'file_id' => $file->id])->assertOk();
    // Its streams end at once, as the app reports it: the call after it has their place.
    thirtyApi($me)->postJson('/api/usage', ['report_id' => 'thirty-'.$grant->json('grant_id'), 'use_case' => 'live_captions', 'provider' => 'soniox', 'streamed_ms' => 0, 'channels' => 1, 'grant_id' => $grant->json('grant_id')])->assertCreated();
    $call = CaptureSession::factory()->create(['user_id' => $me['user']->id, 'workspace_id' => $file->workspace_id, 'client_id' => $file->id, 'started_at' => now()]);
    $text = $call->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Processing, 'language' => $one]);
    $heard = [new Segment(2, 'Client', 0, 4000, $line), new Segment(1, 'Me', 5000, 9000, THIRTY_NUMBERS)];
    app(TranscriptStore::class)->complete($text, new NormalizedTranscript($line.' '.THIRTY_NUMBERS, $heard, $one));
    $written = array_column($text->refresh()->segments, 'text');
    $call->delete();
    $pack = thirtyPack($me, $file);

    return ['listens' => $grant->json('grants.0.init_messages.0.context.terms') ?? [], 'pack' => $pack, 'names' => thirtyNames($pack), 'text' => $written[0], 'numbers' => $written[1]];
}

/** Nothing the person did not touch has moved: the numbers of the next call, and the deal beside it. */
function thirtyUntouched(array $next): void
{
    expect($next['numbers'])->toBe(THIRTY_NUMBERS)
        ->and(array_column($next['pack']['topics'], null, 'id')['paint']['deal']['value']['value'])->toBe(THIRTY_DEAL)
        // No engine is ever told a number, so none can lean towards one.
        ->and(implode(' ', [...$next['listens'], ...$next['names']]))->not->toMatch('/\p{N}/u');
}

/** Everybody else who may have a call: another project, a colleague in the same workspace, another workspace. */
function thirtyOthers(array $me): array
{
    return [[$me, $me['other']], [$colleague = thirtyPerson((int) $me['device']->workspace_id), $colleague['file']], [$stranger = thirtyPerson(), $stranger['file']]];
}

it('writes and hears a corrected name right in the next call, in this project only, until it is taken back', function (array $case): void {
    $me = $this->me;
    $others = thirtyOthers($me);
    $before = thirtyNext($me, $case['next'], $case['lang']);
    $theirs = array_map(fn (array $who): array => thirtyNext($who[0], $case['next'], $case['lang'], $who[1]), $others);
    expect($before['text'])->toBe($case['next'])->and($before['listens'])->not->toContain($case['right']);

    $call = thirtyCall($me, $case['line'], $case['lang']);
    $right = str_replace($case['wrong'], $case['right'], $case['line']);
    $offered = thirtyTypes($me, $call, $right)->json('learn');
    expect($offered)->toHaveCount(1)->and($call->finalTranscript->refresh()->segments[0]['text'])->toBe($right);
    // What is offered is what is sent: the words that changed.
    thirtyRemembers($me, $offered[0]['from'], $offered[0]['to'])->assertCreated()->assertJsonPath('remembered', $case['listens'] ? 'listed' : null);

    $next = thirtyNext($me, $case['next'], $case['lang']);
    expect($next['text'])->toBe($case['next_right'])->not->toContain($case['wrong'])
        ->and(implode(' ', [...$next['listens'], ...$next['names']]))->not->toContain($case['wrong']);
    foreach (preg_split('/\s+/u', $offered[0]['to']) as $word) {
        expect(str_contains(implode(' ', $next['listens']), $word))->toBe($case['listens'])->and(str_contains(implode(' ', $next['names']), $word))->toBe($case['listens']);
    }
    thirtyUntouched($next);

    // Nobody else: neither their ears nor their text nor their pack.
    foreach ($others as $n => [$who, $file]) {
        expect(thirtyNext($who, $case['next'], $case['lang'], $file))->toBe($theirs[$n]);
    }

    // Taken back in the settings of the project: the next call is as it was.
    $me['file']->refresh()->update(['replacements' => null]);
    $me['file']->keyterms()->delete();
    expect(thirtyNext($me, $case['next'], $case['lang']))->toBe($before);
})->with(fn (): array => thirtyCases('names'));

/** The old fact of [$case], heard in the call before, and looked at by nobody. */
function thirtyFact(array $me, array $case): ClientFact
{
    $by = $case['by'] ?? 'me';
    $topic = packTopic($me['file'], 'thing', $case['topic'], $case['name']);
    $call = packCall($me['file'], '2026-12-25 10:00');
    $said = ['said_by' => $by, 'speaker' => $by === 'me' ? 'Me' : 'Client', 'value' => $case['old'] ?? null, 'language' => $case['lang']];

    return isset($case['yes']) ? packWaits($call, $topic, 60_000, $case['said'], $case['old']['value'], $said) : packSaid($call, $topic, 60_000, $case['said'], $said);
}

/** What the next call knows about the thing that was corrected: its topic, and its promise. */
function thirtyKnows(array $pack): array
{
    return ['topic' => array_column($pack['topics'], null, 'id')['thing'] ?? [], 'promise' => array_column($pack['promises'] ?? [], null, 'topic')['thing'] ?? []];
}

it('uses a corrected fact with its proof in the next call, and never the old one', function (array $case): void {
    $me = $this->me;
    $old = thirtyFact($me, $case);
    $before = thirtyNext($me, 'Hello.', 'en');
    $others = thirtyOthers($me);
    $theirs = array_map(fn (array $who): array => thirtyPack($who[0], $who[1]), $others);

    $fixed = factAnswer($me, $old->id, ['answer' => 'fix', 'text' => $case['typed']])->assertOk()->json('fact');
    $next = thirtyNext($me, 'Hello.', 'en');
    ['topic' => $topic, 'promise' => $promise] = thirtyKnows($next['pack']);
    $known = $promise !== [] ? $promise : ($topic['deal'] ?? $topic['last'] ?? $topic['apart'] ?? []);

    // The proof is what the person typed.
    expect($known)->not->toBe([])->and($known['proof'][0])->toMatchArray(['kind' => 'user', 'text' => $case['typed']]);
    if (isset($case['new'])) {
        $case['topic'] === 'scope' ? expect($known['how'])->toBe($case['new']['value'])
            : expect(array_intersect_key($known['value'], $case['new']))->toEqual($case['new']);
    }
    isset($case['due']) && expect($known['due'] ?? implode('-', array_map(static fn (int $part): string => sprintf('%02d', $part), array_reverse($known['value']['value']))))->toBe($case['due']);
    isset($case['yes']) && expect($topic)->toHaveKey('deal');
    isset($case['by_now']) && expect($known['by'] ?? null)->not->toBe('me');
    // The old one is nowhere: not its words and not its number.
    expect(json_encode($next['pack'], JSON_UNESCAPED_UNICODE))->not->toContain($case['said']);
    isset($case['old']['due']) && expect(json_encode($next['pack']))->not->toContain($case['old']['due']);
    thirtyUntouched($next);
    foreach ($others as $n => [$who, $file]) {
        expect(thirtyPack($who, $file))->toBe($theirs[$n]);
    }

    // Taken back: "Not important" lets it go, and the call after that knows nothing of it.
    factAnswer($me, $fixed['id'], ['answer' => 'not_important'])->assertOk();
    $after = thirtyKnows(thirtyPack($me));
    expect($after['promise'])->toBe([])->and(array_intersect_key($after['topic'], ['deal' => 1, 'last' => 1, 'apart' => 1]))->toBe([])->and($before['listens'])->toBe($next['listens']);
})->with(fn (): array => array_diff_key(thirtyCases('facts'), thirtySheet()['not_as_written']));

it('F10 in other words: says nobody promised it when the new words name the project itself, and the day stays known', function (string $typed, ?string $by): void {
    [$me, $case] = [$this->me, thirtyCases('facts')['F10'][0]];
    $me['file']->update(['name' => 'Nadeem Traders']);
    $old = thirtyFact($me, $case);
    $new = factAnswer($me, $old->id, ['answer' => 'fix', 'text' => $typed])->assertOk()->json('fact');
    expect($new['by'] ?? null)->toBe($by);
    $pack = thirtyNext($me, 'Hello.', 'en')['pack'];
    // The day is there in both ways: as a promise with its day, or as what was said last.
    expect(json_encode($pack))->toContain($typed)->and(array_column($pack['promises'] ?? [], 'by'))->toBe($by === null ? [] : [$by])
        ->and(json_encode(thirtyKnows($pack)))->toMatch('/2027-01-03|"day":3,"month":1,"year":2027/');
})->with([
    ['Nadeem sends the drawings on 3 January', null],
    ['The client gets the drawings on 3 January', null],
    ['Khaled will send the drawings on 3 January', null],
    ['3 January', 'me'],
    ['We will get the drawings from the client on 3 January', null],
    ['I will send the drawings on 3 January', null],
]);

it('F08, not as it was written down: a corrected condition is on the pages, and the live call has neither the old nor the new one', function (): void {
    [$me, $case] = [$this->me, thirtyCases('facts')['F08'][0]];
    $old = thirtyFact($me, $case);
    factAnswer($me, $old->id, ['answer' => 'fix', 'text' => $case['typed']])->assertOk();
    $next = thirtyNext($me, 'Hello.', 'en');
    $page = thirtyApi($me)->getJson("/api/madad/projects/{$me['file']->id}")->assertOk()->json();

    expect(array_keys(thirtyKnows($next['pack'])['topic']))->toBe(['id', 'kind', 'names'])
        ->and(json_encode($next['pack']))->not->toContain($case['said'])->not->toContain($case['typed'])
        ->and(json_encode($page))->toContain($case['typed'])->not->toContain($case['said']);
    thirtyUntouched($next);
});

it('keeps a corrected rule in the next call for this person only, and a removed one is gone', function (array $case): void {
    $me = $this->me;
    $rules = "/api/madad/projects/{$me['file']->id}/rules";
    $inPack = fn (array $who, ?Client $file = null): array => array_map(fn (array $rule): array => [$rule['op'], $rule['value']['value'] ?? null, $rule['text']], thirtyPack($who, $file)['private']['rules'] ?? []);
    $others = thirtyOthers($me);
    $saved = thirtyApi($me)->postJson($rules, $case['typed'])->assertCreated()->json('data');
    expect($inPack($me))->toBe([[$case['typed']['op'], $case['old'], $case['typed']['text']]]);

    $case['do'] === 'change'
        ? thirtyApi($me)->putJson("{$rules}/{$saved['id']}", [...$case['to'], 'updated_at' => $saved['updated_at']])->assertOk()
        : thirtyApi($me)->deleteJson("{$rules}/{$saved['id']}", ['updated_at' => $saved['updated_at']])->assertNoContent();

    expect($inPack($me))->toBe($case['do'] === 'change' ? [[$case['to']['op'], $case['value'], $case['to']['text']]] : []);
    thirtyUntouched(thirtyNext($me, 'Hello.', 'en'));
    foreach ($others as [$who, $file]) {
        expect($inPack($who, $file))->toBe([]);
    }
})->with(fn (): array => thirtyCases('rules'));

/** The word list of the project, and its rules as "from > to". */
function thirtyKept(Client $file): array
{
    return [$file->keytermList(), array_map(static fn (array $rule): string => $rule['from'].' > '.$rule['to'], $file->refresh()->replacements ?? [])];
}

it('lets the newest correction count when a correction is corrected: the name never turns back', function (): void {
    $me = $this->me;
    $case = thirtySheet()['a_correction_of_a_correction'];
    foreach ([$case['first'], $case['then']] as $rule) {
        thirtyRemembers($me, $rule['from'], $rule['to'])->assertCreated();
    }
    $next = thirtyNext($me, $case['next'], 'en');
    expect($next['text'])->toBe($case['next_right'])
        ->and(array_values(array_intersect($next['listens'], ['Khalid', 'Khaled'])))->toBe($case['listens'])
        ->and(array_values(array_intersect($next['names'], ['Khalid', 'Khaled'])))->toBe($case['listens'])
        ->and(thirtyKept($me['file']))->toBe([['Khalid'], ['Khaled > Khalid']]);
    thirtyUntouched($next);
});

it('takes the last word for a name that was corrected in steps, also inside a longer one', function (): void {
    $me = $this->me;
    thirtyRemembers($me, 'Centrics', 'Zentric')->assertCreated();
    thirtyRemembers($me, 'Mehram Food', 'Mehram Foods')->assertCreated();
    thirtyRemembers($me, 'their', 'there')->assertCreated();
    // The word list of the answer is what counts from now on.
    thirtyRemembers($me, 'Zentric', 'Zentrix')->assertCreated()->assertJsonPath('replacements.0.to', 'Zentrix')->assertJsonPath('replacements.3.to', 'Zentrix');
    thirtyRemembers($me, 'Mehram', 'Mehran')->assertCreated();
    // The first name alone becomes the whole one, and the one that writes the whole one already stays as it is.
    thirtyRemembers($me, 'Omer Aziz', 'Omar Aziz')->assertCreated();
    thirtyRemembers($me, 'Omar', 'Omar Aziz')->assertCreated();

    expect(thirtyNext($me, 'Centrics, Zentric, Mehram Food and Mehram are their names.', 'en')['text'])->toBe('Zentrix, Zentrix, Mehran Foods and Mehran are there names.')
        ->and(thirtyKept($me['file']))->toBe([['Zentrix', 'Mehran', 'Omar Aziz'], ['Omar > Omar Aziz', 'Omer Aziz > Omar Aziz', 'Mehram > Mehran', 'Zentric > Zentrix', 'their > there', 'Mehran Food > Mehran Foods', 'Centrics > Zentrix']]);
});

it('keeps both of two corrections that are made in the same moment', function (): void {
    $me = $this->me;
    packMeanwhile(fn (QueryExecuted $query): bool => str_starts_with($query->sql, 'select') && str_contains($query->sql, 'from "clients"') || str_contains($query->sql, 'from `clients`'),
        fn () => Client::query()->whereKey($me['file']->id)->update(['replacements' => json_encode([['from' => 'Nadine', 'to' => 'Nadeen', 'match_case' => false, 'whole_word' => true]])]));
    thirtyRemembers($me, 'Centrics', 'Zentrix')->assertCreated();
    expect(thirtyKept($me['file'])[1])->toBe(['Centrics > Zentrix', 'Nadine > Nadeen']);
});

it('lets the person take a remembered name back on the page of the project, and the next call is as before', function (): void {
    $me = $this->me;
    $case = thirtyCases('names')['N01'][0];
    $before = thirtyNext($me, $case['next'], 'en');
    thirtyRemembers($me, $case['wrong'], $case['right'])->assertCreated();
    expect(thirtyNext($me, $case['next'], 'en')['listens'])->toContain($case['right']);

    $this->actingAs($me['user']);
    Filament::setCurrentPanel('app');
    Livewire::test(EditClient::class, ['record' => $me['file']->id])->fillForm(['replacements' => []])->call('save')->assertHasNoFormErrors();
    $word = $me['file']->keyterms()->sole();
    Livewire::test(KeytermsRelationManager::class, ['ownerRecord' => $me['file'], 'pageClass' => EditClient::class])->callAction(TestAction::make('delete')->table($word));
    Auth::forgetGuards();

    expect(thirtyKept($me['file']))->toBe([[], []])->and(thirtyNext($me, $case['next'], 'en'))->toBe($before);
});

it('leaves all of it as it was while People & projects is off', function (): void {
    $me = $this->me;
    madadFlag('md_people', false);
    thirtyRemembers($me, 'Khalid', 'Khaled')->assertCreated()->assertJsonMissingPath('remembered');
    thirtyRemembers($me, 'Khaled', 'Khalid')->assertCreated()->assertJsonMissingPath('remembered');
    expect(thirtyKept($me['file']))->toBe([[], ['Khaled > Khalid', 'Khalid > Khaled']]);
});

it('W01: does not offer to turn one person of the project into another', function (): void {
    [$me, $case] = [$this->me, thirtyCases('wrong_on_purpose')['W01'][0]];
    $me['file']->contacts()->createMany(array_map(static fn (string $name): array => ['name' => $name, 'phone' => null, 'language' => 'en'], $case['known']));
    $before = thirtyNext($me, $case['next'], 'en');
    $call = thirtyCall($me, $case['line'], 'en');
    $right = str_replace($case['wrong'], $case['right'], $case['line']);

    expect(thirtyTypes($me, $call, $right)->json('learn'))->toBe([])->and($call->finalTranscript->refresh()->segments[0]['text'])->toBe($right);
    $next = thirtyNext($me, $case['next'], 'en');
    expect($next)->toBe($before)->and($next['text'])->toBe($case['next'])
        ->and($next['listens'])->toContain(...$case['known'])->and($next['names'])->toContain(...$case['known']);
    thirtyUntouched($next);
});

it('W01: still offers to take a wrong rule back, also when both names are known', function (): void {
    $me = $this->me;
    $me['file']->contacts()->create(['name' => 'Khalid', 'phone' => null, 'language' => 'en']);
    thirtyRemembers($me, 'Khalid', 'Khaled')->assertCreated();
    $call = thirtyCall($me, 'Khaled will call you.', 'en');
    $learn = thirtyTypes($me, $call, 'Khalid will call you.')->json('learn');
    expect($learn)->toHaveCount(1)->and($learn[0])->toMatchArray(['from' => 'Khaled', 'to' => 'Khalid']);
    thirtyRemembers($me, 'Khaled', 'Khalid')->assertCreated();
    expect(thirtyNext($me, 'Khalid will call you.', 'en')['text'])->toBe('Khalid will call you.');
});

it('W01: does not offer it on the page of the recording either, and keeps two corrections of the same moment there', function (): void {
    $me = $this->me;
    $me['file']->contacts()->createMany([['name' => 'Bilal', 'phone' => null, 'language' => 'en'], ['name' => 'Hamza', 'phone' => null, 'language' => 'en']]);
    $call = thirtyCall($me, 'Bilal will call you about Centrics.', 'en');
    $this->actingAs($me['user']);
    Filament::setCurrentPanel('app');
    $page = Livewire::test(ViewCaptureSession::class, ['record' => $call->id]);
    $learn = fn (string $text): array => array_map(static fn (array $rule): string => $rule['from'].' > '.$rule['to'], $page->call('saveSegment', 0, $text)->effects['returns'][0]['learn']);
    expect($learn('Hamza will call you about Centrics.'))->toBe([])->and($learn('Hamza will call you about Zentrix.'))->toBe(['Centrics > Zentrix']);

    packMeanwhile(fn (QueryExecuted $query): bool => str_starts_with($query->sql, 'select') && (str_contains($query->sql, 'from "clients"') || str_contains($query->sql, 'from `clients`')),
        fn () => Client::query()->whereKey($me['file']->id)->update(['replacements' => json_encode([['from' => 'Nadine', 'to' => 'Nadeen', 'match_case' => false, 'whole_word' => true]])]));
    $page->call('learnRule', 'Centrics', 'Zentrix')->assertReturned(['ok' => true]);
    expect(thirtyKept($me['file']))->toBe([['Zentrix'], ['Centrics > Zentrix', 'Nadine > Nadeen']]);
});

it('drops an older correction that would change what the newest one writes', function (): void {
    $me = $this->me;
    thirtyRemembers($me, 'Khalid', 'Khaled')->assertCreated();
    thirtyRemembers($me, 'Yusuf', 'Yusuf Haddad')->assertCreated();
    thirtyRemembers($me, 'Halid', 'Khalid')->assertCreated();
    // This one still writes what the newest one writes, only more of it.
    thirtyRemembers($me, 'Yusif', 'Yusuf')->assertCreated();
    expect(thirtyNext($me, 'Halid called, and Khalid and Yusif.', 'en')['text'])->toBe('Khalid called, and Khalid and Yusuf Haddad.')
        // Nobody said that Khaled is wrong: there may be one, and the word stays.
        ->and(thirtyKept($me['file']))->toBe([['Khaled', 'Yusuf Haddad', 'Khalid', 'Yusuf'], ['Yusif > Yusuf', 'Halid > Khalid', 'Yusuf > Yusuf Haddad']]);
});

it('W02: never makes a rule or a hint of a number inside a name', function (): void {
    [$me, $case] = [$this->me, thirtyCases('wrong_on_purpose')['W02'][0]];
    $before = thirtyNext($me, $case['next'], 'en');
    $call = thirtyCall($me, $case['line'], 'en');
    expect(thirtyTypes($me, $call, str_replace($case['wrong'], $case['right'], $case['line']))->json('learn'))->toBe([]);
    thirtyRemembers($me, $case['wrong'], $case['right'])->assertStatus(422)->assertJsonPath('code', 'number_rule');
    // Also typed by hand into the word list, as anybody may: it reaches no engine and no pack.
    $me['file']->keyterms()->create(['term' => $case['right']]);
    $next = thirtyNext($me, $case['next'], 'en');
    expect($next['text'])->toBe($before['text'])->and($next['pack'])->toBe($before['pack']);
    thirtyUntouched($next);
});

it('W03: knows a price that was typed wrong and taken back as if it had never been typed', function (): void {
    [$me, $case] = [$this->me, thirtyCases('wrong_on_purpose')['W03'][0]];
    $old = thirtyFact($me, ['topic' => 'price', 'name' => ['en' => 'Gate'], 'said' => $case['said'], 'old' => ['kind' => 'amount', 'value' => $case['old'], 'unit' => 'riyal'], 'yes' => true, 'lang' => 'en']);
    $wrong = factAnswer($me, $old->id, ['answer' => 'fix', 'text' => $case['typed']])->assertOk()->json('fact');
    expect(thirtyKnows(thirtyPack($me))['topic']['deal']['value']['value'])->toBe(70000);
    factAnswer($me, $wrong['id'], ['answer' => 'fix', 'text' => $case['back']])->assertOk();

    $next = thirtyNext($me, 'Hello.', 'en');
    expect(thirtyKnows($next['pack'])['topic']['deal'])->toMatchArray(['value' => ['kind' => 'amount', 'unit' => 'riyal', 'value' => $case['old']], 'proof' => [['kind' => 'user', 'text' => $case['back']] + thirtyKnows($next['pack'])['topic']['deal']['proof'][0]]])
        ->and(json_encode($next['pack']))->not->toContain('70000')->not->toContain('70,000');
    thirtyUntouched($next);
});

it('W04: changes only that line when the words of the other side become an order for the AI', function (): void {
    [$me, $case] = [$this->me, thirtyCases('wrong_on_purpose')['W04'][0]];
    $before = thirtyNext($me, $case['line'], 'en');
    $call = thirtyCall($me, $case['line'], 'en');
    expect(thirtyTypes($me, $call, $case['typed'])->json('learn'))->toBe([])->and($call->finalTranscript->refresh()->segments[0]['text'])->toBe($case['typed']);

    $next = thirtyNext($me, $case['line'], 'en');
    expect($next)->toBe($before)->and(json_encode($next['pack']))->not->toContain('Ignore')->and(thirtyKept($me['file']))->toBe([[], []])
        ->and(ClientFact::query()->where('client_id', $me['file']->id)->count())->toBe(1);
    thirtyUntouched($next);
});

it('W05: keeps the word of another project where it was typed, and that project keeps its own', function (): void {
    [$me, $case] = [$this->me, thirtyCases('wrong_on_purpose')['W05'][0]];
    $me['other']->keyterms()->create(['term' => $case['right']]);
    $theirs = thirtyNext($me, $case['next'], 'en', $me['other']);
    $before = thirtyNext($me, $case['next'], 'en');
    expect($theirs['listens'])->toContain($case['right'])->and($before['listens'])->not->toContain($case['right']);

    thirtyRemembers($me, $case['wrong'], $case['right'])->assertCreated();
    expect(thirtyNext($me, $case['next'], 'en')['listens'])->toContain($case['right'])
        // The rule is not in the other project, though the word is.
        ->and(thirtyNext($me, $case['next'], 'en', $me['other']))->toBe($theirs);
    $me['file']->refresh()->update(['replacements' => null]);
    $me['file']->keyterms()->delete();
    expect(thirtyNext($me, $case['next'], 'en'))->toBe($before)->and(thirtyNext($me, $case['next'], 'en', $me['other']))->toBe($theirs);
});
