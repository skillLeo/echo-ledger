<?php

declare(strict_types=1);

use App\Http\Controllers\Api\VocabularyController;
use App\Jobs\MakeNameFormsJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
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

    addName($this->file, $typed)->assertCreated()->assertExactJson(['name' => $kept])->assertHeader('Cache-Control', 'no-store, private');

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

it('is told to the engines also in a project with more words than they take: what came since the call began stands before the older words', function (int $words, int $takes) {
    $this->file->contacts()->create(['name' => 'Farah']);
    $this->file->keyterms()->createMany(array_map(static fn (int $n): array => ['term' => 'Name'.strtr((string) $n, '0123456789', 'abcdefghij')], range(1, $words)));
    // The call that runs now. The server does not know yet whose file it is.
    $this->travel(1)->hours();
    CaptureSession::factory()->create(['user_id' => $this->file->user_id, 'workspace_id' => $this->file->workspace_id, 'client_id' => null, 'started_at' => now()]);
    $this->travel(5)->minutes();

    addName($this->file, 'Zentrix')->assertCreated();

    $told = array_slice(LikelyNames::all($this->file->fresh()), 0, $takes);
    expect(array_column($told, 'en'))->toContain('Farah', 'Zentrix');
})->with(['the first ear' => [LikelyNames::MOST + 20, LikelyNames::MOST], 'the second ear, which takes ten at least' => [25, 10]]);

it('is not there while the call window is off, and keeps nothing', function () {
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_WINDOW, false, 0, [], []);
    addName($this->file, 'Zentrix')->assertNotFound();
    expect($this->file->keyterms()->count())->toBe(0);
});

it('needs no new column: the name stands in the list of words that is there already', function () {
    expect(Schema::getColumnListing('client_keyterms'))->not->toContain('source')->and(CaptureSession::query()->count())->toBe(0);
});
