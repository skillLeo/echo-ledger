<?php

declare(strict_types=1);

use App\Http\Controllers\Api\VocabularyController;
use App\Jobs\MakeNameFormsJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\MadadCall;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Madad\Pack\CallPack;
use App\Services\Madad\Pack\LikelyNames;
use App\Services\SettingsRepository;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| "Add this name" on a word of the captions (docs/MADAD_API.md, MX-44): the name goes among the words of the project the call is
| with, so the call pack has it at once and both ears and the captions know it from the next line on. It goes to nobody else, and it
| never says "added" for something the pack leaves out. All names are invented.
*/

require_once __DIR__.'/Support/pack_world.php';

uses(ApiClient::class);

beforeEach(function (): void {
    packDoor();
    $this->file = Client::factory()->create(['user_id' => ($user = User::factory()->create())->id, 'workspace_id' => $user->current_workspace_id, 'name' => 'Harbor Foods']);
});

function addName(Client $file, mixed $name, ?User $by = null, ?int $workspace = null): TestResponse
{
    $device = Device::factory()->create(['user_id' => $by->id ?? $file->user_id, 'workspace_id' => $workspace ?? $by->current_workspace_id ?? $file->workspace_id]);

    return test()->api(Fx::token($device))->postJson("/api/madad/projects/{$file->id}/names", ['name' => $name]);
}

/** @return list<string> the names in the pack of the next call, or of the one that runs when the relay asks again */
function addedInPack(Client $file): array
{
    return array_map(static fn (array $name): string => $name['en'] ?? $name['ar'] ?? $name['ur'], CallPack::of($file->fresh())['names']);
}

it('puts the name into the pack of this project at once, and a pack from before it is known to be old', function (string $typed, string $kept) {
    Queue::fake();
    Http::preventStrayRequests();
    $before = CallPack::of($this->file);
    expect(addedInPack($this->file))->toBe([]);
    $this->travel(20)->seconds();

    addName($this->file, $typed)->assertCreated()->assertExactJson(['name' => $kept, 'in_call' => false])->assertHeader('Cache-Control', 'no-store, private');

    // The ticket after this says so to the relay (`pack_v`), and that one reads the file again.
    expect(addedInPack($this->file))->toBe([$kept])
        ->and(CallPack::savedAt($this->file->fresh()))->toBeGreaterThan($before['version']);
    // No model during a call: the other two alphabets come with the next page before a call, as for every name.
    Queue::assertNotPushed(MakeNameFormsJob::class);
})->with([
    'as it was heard' => ['Zentrix', 'Zentrix'], 'in Arabic letters' => ['زنتركس', 'زنتركس'], 'in Urdu letters' => ['زینٹرکس', 'زینٹرکس'],
    'two words with too much room' => ["  Noor   Trading\n", 'Noor Trading'], 'small letters, as an engine may write it' => ['zentrix', 'zentrix'],
]);

it('gives it to nobody else: not to another project, not to another person, not to the words of the whole server', function () {
    $mine = Client::factory()->create(['user_id' => $this->file->user_id, 'workspace_id' => $this->file->workspace_id]);
    $stranger = User::factory()->create();
    $theirs = Client::factory()->create(['user_id' => $stranger->id, 'workspace_id' => $stranger->current_workspace_id]);

    addName($this->file, 'Zentrix')->assertCreated();

    expect(addedInPack($mine))->toBe([])->and($theirs->keyterms()->count())->toBe(0)
        ->and(app(SettingsRepository::class)->globalKeyterms())->toBe([]);
    // And nobody else can put one there: somebody of another workspace, or a teammate of the same one.
    addName($this->file, 'Qarvane', $stranger)->assertNotFound();
    app(Workspaces::class)->addMember($this->file->workspace, $stranger);
    addName($this->file, 'Qarvane', $stranger->refresh(), (int) $this->file->workspace_id)->assertNotFound();
    expect($this->file->keyterms()->pluck('term')->all())->toBe(['Zentrix']);
    // Nor can our user reach the list of somebody else.
    addName($theirs, 'Qarvane', $this->file->user)->assertNotFound();
    expect($theirs->keyterms()->count())->toBe(0);
});

it('has a name once, however often it is pressed and from how many devices', function () {
    foreach (['Zentrix', 'zentrix', ' ZENTRIX '] as $typed) {
        addName($this->file, $typed)->assertCreated()->assertJson(['name' => 'Zentrix']);
    }
    expect($this->file->keyterms()->pluck('term')->all())->toBe(['Zentrix']);
});

it('says no when the pack would leave the name out, and keeps nothing', function (mixed $typed, string $code) {
    addName($this->file, $typed)->assertStatus(422)->assertJsonPath('code', $code);
    expect($this->file->keyterms()->count())->toBe(0);
})->with([
    'a price' => ['5,000', 'name_is_number'], 'with a number in it' => ['Studio 54', 'name_is_number'], 'in Arabic digits' => ['٥٠٠٠', 'name_is_number'],
    'a number in words' => ['five thousand', 'name_is_number'], 'in Arabic' => ['خمسة آلاف', 'name_is_number'], 'in Urdu' => ['پانچ ہزار', 'name_is_number'],
    'a date' => ['27 December', 'name_is_number'], 'nothing' => ['', 'validation_failed'], 'only signs' => ['...', 'validation_failed'], 'no text' => [['Zentrix'], 'validation_failed'],
    'an address' => ['omar@example.com', 'validation_failed'], 'a whole sentence' => ['We work with them on this one', 'validation_failed'], 'too long' => [str_repeat('k', 51), 'validation_failed'],
]);

it('says that the list is full, and a name that is there already is still right', function () {
    $this->file->keyterms()->createMany(array_map(static fn (int $n): array => ['term' => 'Name'.strtr((string) $n, '0123456789', 'abcdefghij')], range(1, VocabularyController::MAX_CLIENT_KEYTERMS)));

    addName($this->file, 'Zentrix')->assertStatus(409)->assertJsonPath('code', 'names_full');
    addName($this->file, 'Nameb')->assertCreated();
    expect($this->file->keyterms()->count())->toBe(VocabularyController::MAX_CLIENT_KEYTERMS);
});

/** What the engine that takes the fewest names is told of this project: ten. */
function toldFirst(Client $file): array
{
    return array_map(static fn (array $name): string => $name['en'] ?? $name['ar'] ?? $name['ur'], array_slice(LikelyNames::all($file->fresh()), 0, 10));
}

/** @return list<string> so many invented names */
function inventedNames(string $of, int $many): array
{
    return array_map(static fn (int $n): string => $of.strtr((string) $n, '0123456789', 'abcdefghij'), $many > 0 ? range(1, $many) : []);
}

it('is told to every engine, also to the one that takes ten, in this call and in later ones', function (int $contacts, int $words) {
    foreach (['Farah', ...inventedNames('Person', $contacts)] as $name) {
        $this->file->contacts()->create(['name' => $name]);
    }
    $this->file->keyterms()->createMany(array_map(static fn (string $term): array => ['term' => $term], inventedNames('Word', $words)));
    $call = fn (): CaptureSession => CaptureSession::factory()->create(['user_id' => $this->file->user_id, 'workspace_id' => $this->file->workspace_id, 'client_id' => $this->file->id, 'started_at' => now()]);
    $this->travel(1)->hours();
    $call();
    $this->travel(5)->minutes();

    addName($this->file, 'Zentrix')->assertCreated();
    expect(toldFirst($this->file))->toContain('Farah', 'Zentrix');

    // The next call, a week later. Meanwhile our user has typed more words in the settings: they stand behind.
    $this->travel(1)->weeks();
    $this->file->keyterms()->createMany(array_map(static fn (string $term): array => ['term' => $term], inventedNames('Later', 30)));
    $call();
    expect(toldFirst($this->file))->toContain('Farah', 'Zentrix');
})->with(['a hundred and twenty words' => [0, 120], '25 words' => [0, 25], '12 contacts' => [12, 0], '25 contacts and 25 words' => [25, 25]]);

it('brings a name forward that was on the list already, and a contact stays a contact', function () {
    foreach (['Farah', ...inventedNames('Person', 25), 'Omar'] as $name) {
        $this->file->contacts()->create(['name' => $name]);
    }
    $this->file->keyterms()->createMany(array_map(static fn (string $term): array => ['term' => $term], [...inventedNames('Word', 25), 'Zentrix']));
    expect(toldFirst($this->file))->not->toContain('Zentrix')->not->toContain('Omar');

    addName($this->file, 'zentrix')->assertCreated()->assertJsonPath('name', 'Zentrix');
    addName($this->file, 'Omar')->assertCreated();

    expect(toldFirst($this->file))->toContain('Farah', 'Zentrix', 'Omar');
    $omar = array_values(array_filter(LikelyNames::all($this->file->fresh()), static fn (array $name): bool => ($name['en'] ?? '') === 'Omar'));
    expect($omar)->toHaveCount(1)->and($omar[0]['kind'])->toBe('person')->and($omar[0]['contact'] ?? false)->toBeTrue();
});

it('leaves room for the people of the project: of many added names the newest five stand in front', function () {
    foreach (['Farah', ...inventedNames('Person', 9)] as $name) {
        $this->file->contacts()->create(['name' => $name]);
    }
    foreach (inventedNames('Added', 8) as $name) {
        $this->travel(1)->minutes();
        addName($this->file, $name)->assertCreated();
    }
    expect(toldFirst($this->file))->toBe(['Farah', 'Personb', 'Personc', 'Persond', 'Persone', 'Addedi', 'Addedh', 'Addedg', 'Addedf', 'Addede'])
        ->and(LikelyNames::all($this->file->fresh()))->toHaveCount(18);
});

it('says that the call knows it only when a call that runs with this project reads its names', function (bool $says, ?array $rights, int $minutes, string $whose, string $name = 'Zentrix') {
    $other = User::factory()->create();
    $files = ['this one' => $this->file, 'another project' => Client::factory()->create(['user_id' => $this->file->user_id, 'workspace_id' => $this->file->workspace_id]),
        'another person' => Client::factory()->create(['user_id' => $other->id, 'workspace_id' => $other->current_workspace_id])];
    if ($rights !== null) {
        $of = $files[$whose];
        $call = CaptureSession::factory()->create(['user_id' => $of->user_id, 'workspace_id' => $of->workspace_id, 'client_id' => $of->id]);
        (new MadadCall)->forceFill(['capture_session_id' => $call->id, 'workspace_id' => $of->workspace_id, 'user_id' => $of->user_id, 'tickets' => 1, 'rights' => $rights, 'client_id' => $of->id, 'file_version' => 1, 'held_cents' => 0, 'ticket_ends_at' => now()->addMinutes($minutes)])->save();
    }

    addName($this->file, $name)->assertCreated()->assertExactJson(['name' => $name, 'in_call' => $says]);
    expect($this->file->keyterms()->pluck('term')->all())->toBe([$name]);
})->with([
    'a call with the checks' => [true, ['ear2', 'again', 'checks'], 15, 'this one'],
    // The second ear hears, but the relay never asks for the list.
    'a call without them' => [false, ['ear2', 'again'], 15, 'this one'],
    'a call that is long over' => [false, ['ear2', 'checks'], -1, 'this one'],
    'a call with another project' => [false, ['ear2', 'checks'], 15, 'another project'],
    'the call of another person' => [false, ['ear2', 'checks'], 15, 'another person'],
    'no call' => [false, null, 0, 'this one'],
    // No ear is ever told such a word, and in the captions a month stays the month it is. The name is on the list all the same.
    'a month as a name' => [false, ['ear2', 'checks'], 15, 'this one', 'June'], 'in Urdu letters' => [false, ['ear2', 'checks'], 15, 'this one', 'جون'],
    'a day as a name' => [false, ['ear2', 'checks'], 15, 'this one', 'Friday'], 'a day in the name of a company' => [false, ['ear2', 'checks'], 15, 'this one', 'Monday.com'],
    'a price word as a name' => [false, ['ear2', 'checks'], 15, 'this one', 'Price'],
    // The ears are told the rest, and the captions know the whole name.
    'a month and a family name' => [true, ['ear2', 'checks'], 15, 'this one', 'April Johnson'], 'a name that only looks like a month' => [true, ['ear2', 'checks'], 15, 'this one', 'Mars'],
]);

it('is not there while the call window is off, and keeps nothing', function () {
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_WINDOW, false, 0, [], []);
    addName($this->file, 'Zentrix')->assertNotFound();
    expect($this->file->keyterms()->count())->toBe(0);
});

it('marks only what is added in a call: the new column is empty for every other word, and goes again without a loss', function () {
    $this->file->keyterms()->create(['term' => 'Harbour']);
    addName($this->file, 'Zentrix')->assertCreated();
    expect($this->file->keyterms()->whereNull('added_in_call_at')->pluck('term')->all())->toBe(['Harbour']);

    $step = require database_path('migrations/2027_03_27_000001_a_word_knows_that_it_was_added_in_a_call.php');
    $step->down();
    expect(Schema::hasColumn('client_keyterms', 'added_in_call_at'))->toBeFalse()->and($this->file->keyterms()->orderBy('id')->pluck('term')->all())->toBe(['Harbour', 'Zentrix']);
    $step->up();
    expect(Schema::hasColumn('client_keyterms', 'added_in_call_at'))->toBeTrue()->and($this->file->keyterms()->count())->toBe(2);
});
