<?php

declare(strict_types=1);

use App\Enums\SourceApp;
use App\Enums\WorkspaceRole;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Madad\WhoIsOnTheCall;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Madad\Support\MarkerSearch;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/pack_world.php';

/*
| Who may be on the call (docs/MADAD_API.md, MM-16b). A stranger can take any name for a meeting, so a name may only suggest
| a file: at most two, each with its reason, and nothing of what is known about either before the person picked one.
*/

uses(ApiClient::class);

/**
 * A file of [$user] with one person in it, spoken to [$daysAgo] days ago (null: never).
 *
 * @param  array<string, mixed>  $contact
 * @param  array<string, mixed>  $file
 */
function whoFile(User $user, string $name, array $contact = [], ?int $daysAgo = null, SourceApp $app = SourceApp::Zoom, array $file = []): Client
{
    $made = Client::factory()->create(['user_id' => $user->id, 'name' => $name, ...$file]);
    if ($contact !== []) {
        $made->contacts()->create(['name' => 'Somebody', ...$contact]);
    }
    if ($daysAgo !== null) {
        CaptureSession::factory()->create(['user_id' => $user->id, 'workspace_id' => $made->workspace_id, 'client_id' => $made->id, 'source_app' => $app, 'started_at' => now()->subDays($daysAgo)]);
    }

    return $made;
}

/** @param  array<string, mixed>  $seen */
function whoAsk(User $user, array $seen, ?int $workspace = null): TestResponse
{
    return test()->api(Fx::token(Fx::device($user, $workspace === null ? [] : ['workspace_id' => $workspace])))->postJson('/api/madad/calls/who', $seen);
}

/**
 * @param  array<string, mixed>  $seen
 * @return list<string> "file: why", and "more" when there are more
 */
function whoNames(User $user, array $seen): array
{
    $answer = whoAsk($user, $seen)->assertOk();

    return [...array_map(fn (array $file): string => "{$file['name']}: {$file['why']}", $answer->json('files')), ...($answer->json('more') ? ['more'] : [])];
}

beforeEach(function () {
    packDoor();
    $this->me = User::factory()->create();
});

afterEach(fn () => Fx::cleanupDisks());

it('gives a file its name, its kind and the reason, and nothing else', function () {
    $file = whoFile($this->me, 'Harbor Foods', ['name' => 'Ali Hassan', 'phone' => '+966 50 123 4567', 'email' => 'ali@harbor.test'], file: ['kind' => 'client', 'notes' => 'MARKNOTE']);

    whoAsk($this->me, ['name' => 'Ali Hassan'])->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['files' => [['id' => $file->id, 'name' => 'Harbor Foods', 'kind' => 'client', 'why' => 'name']], 'more' => false]);
});

it('never takes a number of another country for the person: only one written without its country can be two', function () {
    whoFile($this->me, 'Dubai', ['phone' => '+971 50 123 4567'], 90);
    expect(whoNames($this->me, ['number' => '+966 50 123 4567']))->toBe([])
        ->and(whoNames($this->me, ['number' => '00971 50 123 4567']))->toBe(['Dubai: number'])
        ->and(whoNames($this->me, ['number' => '050 123 4567']))->toBe(['Dubai: number']);
    whoFile($this->me, 'Riyadh', ['phone' => '+966 50 123 4567'], 60);
    expect(whoNames($this->me, ['number' => '+966 50 123 4567']))->toBe(['Riyadh: number'])
        ->and(collect(whoNames($this->me, ['number' => '050 123 4567']))->sort()->values()->all())->toBe(['Dubai: number', 'Riyadh: number']);
});

it('takes the number first, then an address, then the whole name, then a name in the title', function () {
    whoFile($this->me, 'By number', ['phone' => '0300 1234567'], 90);
    whoFile($this->me, 'By name', ['name' => 'Sara Khan'], 1);
    whoFile($this->me, 'By title', ['name' => 'Omar Saleh'], 0);
    whoFile($this->me, 'By address', ['email' => 'guest@harbor.test']);

    expect(whoNames($this->me, ['number' => '+92 300 1234567', 'name' => 'Sara Khan', 'title' => 'Call with Omar Saleh']))->toBe(['By number: number', 'By name: name', 'more'])
        ->and(whoNames($this->me, ['name' => 'Sara Khan', 'title' => 'Call with Omar Saleh']))->toBe(['By name: name', 'By title: title'])
        ->and(whoNames($this->me, ['name' => 'Guest@Harbor.test', 'title' => 'Omar Saleh | Zoom']))->toBe(['By address: email', 'By title: title'])
        ->and(whoNames($this->me, ['number' => '0300-1234567', 'name' => 'Somebody Else']))->toBe(['By number: number']);
});

it('shows both of two equal names, and of more the two that were spoken to last', function () {
    whoFile($this->me, 'Old Ali', ['name' => 'Ali Hassan'], 200);
    whoFile($this->me, 'New Ali', ['name' => 'ali  hassan'], 2);
    expect(whoNames($this->me, ['name' => 'Ali Hassan']))->toBe(['New Ali: name', 'Old Ali: name']);

    whoFile($this->me, 'Never called', ['name' => 'Ali Hassan']);
    expect(whoNames($this->me, ['name' => 'Ali Hassan']))->toBe(['New Ali: name', 'Old Ali: name', 'more']);

    whoFile($this->me, 'Ali Hassan', [], 1);
    expect(whoNames($this->me, ['name' => 'Ali Hassan']))->toBe(['Ali Hassan: name', 'New Ali: name', 'more']);
});

it('reads the same name in other letters and with what a meeting adds, and guesses nothing from a sound', function (string $known, string $seen, bool $found) {
    whoFile($this->me, 'The file', ['name' => $known]);

    expect(whoNames($this->me, ['name' => $seen]))->toBe($found ? ['The file: name'] : []);
})->with([
    'with emoji' => ['Ali Hassan', '🌙 Ali Hassan ✨', true],
    'a guest' => ['Ali Hassan', 'Ali Hassan (Guest)', true],
    'the host' => ['Ali Hassan', 'ALI HASSAN (Host, me)', true],
    'a guest in Arabic' => ['علي حسن', 'علي حسن (ضيف)', true],
    'Arabic name, Urdu keyboard' => ['علي حسن', 'علی حسن', true],
    'Urdu name, Arabic keyboard' => ['کاشف خان', 'كاشف خان', true],
    'with vowel signs' => ['محمد', 'مُحَمَّد', true],
    'a similar name' => ['Ali Hassan', 'Ali Hasan', false],
    'a part of the name' => ['Ali Hassan', 'Ali', false],
    'more than the name' => ['Ali Hassan', 'Ali Hassan Al-Harbi', false],
    'the same name in another script' => ['Ali Hassan', 'علي حسن', false],
    'another addition in brackets' => ['Ali Hassan', 'Ali Hassan (Lahore)', false],
    'no name at all' => ['Unknown', 'Unknown', false],
]);

it('finds a name in the title as whole words only, and the longer of two names', function (string $title, array $expected) {
    whoFile($this->me, 'Ali alone', ['name' => 'Ali'], 1);
    whoFile($this->me, 'Ali Hassan & Sons', ['name' => 'Ali Hassan'], 5);
    whoFile($this->me, 'HR', ['name' => 'Al']);

    expect(whoNames($this->me, ['title' => $title]))->toBe($expected);
})->with([
    ['Weekly call: Ali Hassan – Zoom', ['Ali Hassan & Sons: title']],
    ['Ali | Microsoft Teams', ['Ali alone: title']],
    ['Quality review with HR and Al', []],
    ['Alignment meeting', []],
]);

it('takes the one spoken to last in this app only when the screen says nothing about who it is', function () {
    whoFile($this->me, 'Last on Zoom', ['name' => 'Sara'], 3, SourceApp::Zoom);
    whoFile($this->me, 'Older on Zoom', [], 9, SourceApp::Zoom);
    whoFile($this->me, 'Today on WhatsApp', [], 0, SourceApp::WhatsApp);

    expect(whoNames($this->me, ['app' => 'zoom']))->toBe(['Last on Zoom: last'])
        ->and(whoNames($this->me, ['title' => 'Zoom Meeting', 'app' => 'zoom']))->toBe(['Last on Zoom: last'])
        ->and(whoNames($this->me, ['name' => 'WhatsApp', 'app' => 'whatsapp']))->toBe(['Today on WhatsApp: last'])
        ->and(whoNames($this->me, ['app' => 'google_meet']))->toBe([])
        ->and(whoNames($this->me, []))->toBe([])
        // A name or a number that nobody has: a stranger, not the one of last time.
        ->and(whoNames($this->me, ['name' => 'A Stranger', 'app' => 'zoom']))->toBe([])
        ->and(whoNames($this->me, ['number' => '+1 202 555 0100', 'app' => 'zoom']))->toBe([]);
});

it('takes nobody for the one of last time when the title can name somebody new', function (string $title, bool $last) {
    whoFile($this->me, 'Last on Zoom', ['name' => 'Sara'], 3, SourceApp::Zoom);

    expect(whoNames($this->me, ['title' => $title, 'app' => 'zoom']))->toBe($last ? ['Last on Zoom: last'] : []);
})->with([
    ['Weekly call with Omar Saleh', false],
    ['Omar Saleh | Zoom', false],
    ['مكالمة مع عمر صالح', false],
    ['WhatsApp – +966 50 123 4567', false],
    ['Zoom Meeting', true],
    ['(1) WhatsApp voice call 0:12', true],
    ['Meet – abc-defg-hij', true],
    ['مكالمة فيديو واردة', true],
    ['واٹس ایپ ویڈیو کال', true],
    ['  ', true],
]);

it('answers about a teammate\'s file, another workspace\'s and a deleted one as about a name nobody has', function () {
    $workspaces = app(Workspaces::class);
    $team = Workspace::query()->findOrFail($this->me->current_workspace_id);
    $mate = User::factory()->create();
    $workspaces->addMember($team, $mate, WorkspaceRole::Member);
    $nobody = whoAsk($this->me, ['name' => 'Nobody Has This', 'number' => '+44 20 7946 0999', 'title' => 'Nobody Has This', 'app' => 'zoom'])->assertOk()->getContent();
    $seen = ['name' => 'Ali Hassan', 'number' => '+966 50 123 4567', 'title' => 'Ali Hassan', 'app' => 'zoom'];
    $contact = ['name' => 'Ali Hassan', 'phone' => '+966 50 123 4567'];

    whoFile($mate, 'MARKMATE', $contact, 1, file: ['workspace_id' => $team->id]);
    whoFile($this->me, 'MARKELSEWHERE', $contact, 1, file: ['workspace_id' => $workspaces->createFor($this->me, 'Second')->id]);
    whoFile($this->me, 'MARKDELETED', $contact, 1, file: ['workspace_id' => $team->id])->delete();

    expect(whoAsk($this->me, $seen, $team->id)->assertOk()->getContent())->toBe($nobody);

    // And each of the first two finds their own.
    expect(whoAsk($mate, $seen, $team->id)->json('files.*.name'))->toBe(['MARKMATE']);
});

it('says nothing of any file before the person picked one: a copied, a similar and two equal names, ten calls', function () {
    $files = factsTwoOfEverything();
    $own = [$files['A1X'], $files['A1Y']];
    foreach ($own as $n => $w) {
        $w['client']->contacts()->create(['name' => 'Ali Hassan', 'phone' => '+966 50 123 456'.$n]);
    }
    $marks = ['MARKTOPIC', 'MARKFACT', 'MARKRULE', 'MARKDEAL'];
    $token = Fx::token(Fx::device($files['A1X']['user'], ['workspace_id' => $files['A1X']['client']->workspace_id]));
    $names = ['Ali Hassan', 'ali hassan', 'Ali Hassan (Guest)', '⭐ Ali Hassan', 'Ali Hasan', 'Ali', 'Ali Hassan Al-Harbi', 'Ali Hassan', 'علي حسن', 'Ali Hassan'];
    foreach ($names as $n => $name) {
        $before = [CaptureSession::query()->withoutGlobalScopes()->pluck('client_id')->all(), DB::table('client_facts')->count()];
        $answer = $this->api($token)->postJson('/api/madad/calls/who', ['name' => $name, 'title' => "Meeting with {$name}", 'app' => 'zoom'])->assertOk();
        foreach ($marks as $mark) {
            expect((string) $answer->getContent())->not->toContain($mark);
        }
        $equal = in_array($n, [0, 1, 2, 3, 7, 9], true);
        expect($answer->json('files.*.id'))->toEqualCanonicalizing($equal || $n === 6 ? array_map(fn (array $w): string => $w['client']->id, $own) : [])
            ->and([CaptureSession::query()->withoutGlobalScopes()->pluck('client_id')->all(), DB::table('client_facts')->count()])->toBe($before);
    }

    // The search finds the markers where they are: on the page of the file the person picked.
    expect((string) $this->api($token)->getJson("/api/madad/projects/{$files['A1X']['client']->id}/before")->assertOk()->getContent())->toContain('MARKFACTA1X')->not->toContain('A1Y');
    // The pack comes for a file that was named, never for a call whose name matches one.
    $call = CaptureSession::factory()->open()->create(['user_id' => $files['A1X']['user']->id, 'workspace_id' => $files['A1X']['client']->workspace_id, 'caller_name' => 'Ali Hassan']);
    assistRelaySetUp();
    packAsk($call->id, null)->assertStatus(422);
});

it('keeps the name and the number of a call nowhere', function () {
    // Disks of its own: other tests that run beside it keep their files in the same folders.
    foreach (['recordings', 'local', 'public', 'downloads'] as $disk) {
        Fx::fakeDisk($disk);
    }
    $search = MarkerSearch::listen();
    whoFile($this->me, 'Harbor Foods', ['name' => 'Ali Hassan']);
    $seen = ['name' => 'MARKSEENNAME', 'number' => '+44 7700 900123', 'title' => 'MARKSEENTITLE', 'app' => 'zoom'];

    whoAsk($this->me, $seen)->assertOk();
    $refused = whoAsk($this->me, [...$seen, 'title' => str_repeat('MARKSEENTITLE ', 100), 'app' => 'MARKSEENAPP'])->assertStatus(422);

    expect($search->find(['MARKSEENNAME', 'MARKSEENTITLE', 'MARKSEENAPP', '7700 900123', '7700900123']))->toBe([])
        ->and((string) $refused->getContent())->not->toContain('MARKSEEN');
});

it('asks the database three times at most, also with two thousand files', function () {
    $rows = array_map(fn (int $n): array => ['id' => (string) Str::ulid(), 'workspace_id' => $this->me->current_workspace_id, 'user_id' => $this->me->id, 'name' => "File {$n}", 'created_at' => now(), 'updated_at' => now()], range(1, 2000));
    foreach (array_chunk($rows, 200) as $some) {
        DB::table('clients')->insert($some);
        DB::table('client_contacts')->insert(array_map(fn (array $row): array => ['client_id' => $row['id'], 'name' => 'Person of '.$row['name'], 'created_at' => now(), 'updated_at' => now()], $some));
    }
    $who = new WhoIsOnTheCall((int) $this->me->current_workspace_id, $this->me->id);
    foreach ([['Person of File 7', null, 'Call with File 9'], ['Nobody', null, null], [null, null, null], [null, '+966 50 123 4567', 'Person of File 3']] as $seen) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $answer = $who->find(...[...$seen, SourceApp::Zoom]);
        expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(3, (string) json_encode($seen));
    }
    expect(array_column($answer['files'], 'name'))->toBe(['File 3']);
});
