<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientPlace;
use App\Models\Device;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Madad\Pack\CallPack;
use App\Services\Madad\Where;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/pack_world.php';

/*
| Where the person of a file is (docs/MADAD_API.md, MM-05). The days off and the clock on their side come from it, so a
| wrong place makes a wrong warning in front of a client: it counts only when our user said it, never because of a phone
| number, a language or another file. All numbers and names are invented.
*/

uses(ApiClient::class);

/** @param  list<array{phone?: string, email?: string}>  $contacts */
function whereFile(User $user, array $contacts = [], ?string $kind = 'client', ?int $workspace = null): Client
{
    $file = Client::factory()->create(['user_id' => $user->id, 'workspace_id' => $workspace ?? $user->current_workspace_id, 'name' => 'Ahmed', 'kind' => $kind]);
    foreach ($contacts as $contact) {
        $file->contacts()->create(['name' => 'Ahmed', ...$contact]);
    }

    return $file;
}

/** @param  array<string, mixed>|null  $body  what the app sends; null only asks */
function whereAsk(Client $file, ?array $body = null): TestResponse
{
    packDoor();
    $app = test()->api(Fx::token(Device::factory()->create(['user_id' => $file->user_id, 'workspace_id' => $file->workspace_id])));

    return $body === null ? $app->getJson("/api/madad/projects/{$file->id}/where") : $app->putJson("/api/madad/projects/{$file->id}/where", $body);
}

/** What the page asks, in short: "PK karachi file", "PK - number", "ask" without a guess, "quiet" when it asks nothing. */
function whereQuestion(Client $file): string
{
    ['where_guess' => $guess, 'where_ask' => $ask] = Where::page($file->fresh());

    return $guess === null ? ($ask ? 'ask' : 'quiet') : $guess['country'].' '.($guess['city'] ?? '-').' '.$guess['from'];
}

it('asks once, and nothing is true before our user has said it', function () {
    $file = whereFile(User::factory()->create(), [['phone' => '+92 300 0000001']]);
    $names = ['country_names' => ['en' => 'Pakistan', 'ar' => 'باكستان', 'ur' => 'پاکستان']];

    // The number only asks: the page has a question, and the pack has nothing.
    $first = whereAsk($file)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    expect($first->json('where'))->toBeNull()
        ->and($first->json('where_guess'))->toBe(['country' => 'PK', 'tz' => 'Asia/Karachi', ...$names, 'from' => 'number'])
        ->and($first->json('where_ask'))->toBeTrue()
        ->and(collect($first->json('choices.cities'))->firstWhere('id', 'karachi'))->toBe(['id' => 'karachi', 'country' => 'PK', 'names' => ['en' => 'Karachi', 'ar' => 'كراتشي', 'ur' => 'کراچی']])
        ->and($first->json('choices.countries'))->toContain(['id' => 'PK', 'names' => $names['country_names']])
        ->and(CallPack::of($file))->not->toHaveKey('them')
        ->and(ClientPlace::acrossPeople()->count())->toBe(0);

    whereAsk($file, ['country' => 'PK', 'city' => 'karachi'])->assertOk()->assertExactJson([
        'where' => ['country' => 'PK', 'city' => 'karachi', 'tz' => 'Asia/Karachi', ...$names, 'city_names' => ['en' => 'Karachi', 'ar' => 'كراتشي', 'ur' => 'کراچی']],
        'where_guess' => null, 'where_ask' => false,
    ]);
    expect(CallPack::of($file)['them'])->toBe(['country' => 'PK', 'city' => 'karachi', 'tz' => 'Asia/Karachi']);

    // Changed, then taken away again: the question does not come back by itself.
    whereAsk($file, ['country' => 'US'])->assertOk();
    expect(CallPack::of($file)['them'])->toBe(['country' => 'US']);
    whereAsk($file, ['country' => null])->assertOk()->assertExactJson(['where' => null, 'where_guess' => null, 'where_ask' => false]);
    expect(CallPack::of($file))->not->toHaveKey('them')
        ->and(ClientPlace::acrossPeople()->get(['client_id', 'user_id', 'workspace_id', 'country', 'city'])->toArray())
        ->toBe([['client_id' => $file->id, 'user_id' => $file->user_id, 'workspace_id' => $file->workspace_id, 'country' => null, 'city' => null]]);
});

it('takes no place that is not in the list, and keeps the one that stands', function (array $body, string $field) {
    $file = whereFile(User::factory()->create());
    Where::say($file, ['country' => 'SA', 'city' => 'riyadh']);

    whereAsk($file, $body)->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonStructure(['error_codes' => [$field]]);
    expect(Where::of($file))->toBe(['country' => 'SA', 'city' => 'riyadh', 'tz' => 'Asia/Riyadh']);
})->with([
    'nothing' => [[], 'country'],
    'a city without its country' => [['country' => null, 'city' => 'karachi'], 'city'],
    'a country that does not exist' => [['country' => 'XX'], 'country'],
    'a country by its name' => [['country' => 'Pakistan'], 'country'],
    'a city of another country' => [['country' => 'SA', 'city' => 'karachi'], 'city'],
    'a city nobody knows' => [['country' => 'PK', 'city' => 'atlantis'], 'city'],
    'words' => [['country' => 'PK', 'city' => str_repeat('Karachi ', 10)], 'city'],
    'a list' => [['country' => ['PK']], 'country'],
]);

it('refuses a place that no list has also behind the addresses', function (array $place) {
    expect(fn () => Where::say(whereFile(User::factory()->create()), $place))->toThrow(LogicException::class)
        ->and(ClientPlace::acrossPeople()->count())->toBe(0);
})->with([[['country' => 'XX']], [['country' => 'SA', 'city' => 'karachi']], [['city' => 'karachi']]]);

it('asks with what the numbers of the person say, only when they say one country', function (array $contacts, array $callers, string $question) {
    $user = User::factory()->create();
    $file = whereFile($user, $contacts);
    foreach ($callers as $n => $number) {
        CaptureSession::factory()->create(['user_id' => $user->id, 'workspace_id' => $file->workspace_id, 'client_id' => $file->id, 'caller_number' => $number, 'started_at' => now()->subDays($n)]);
    }

    expect(whereQuestion($file))->toBe($question);
})->with([
    'one number' => [[['phone' => '+966 50 000 0001']], [], 'SA - number'],
    'two numbers of one country' => [[['phone' => '+44 20 7946 0001'], ['phone' => '0044 20 7946 0002']], [], 'GB - number'],
    'two numbers of two countries' => [[['phone' => '+44 20 7946 0001'], ['phone' => '+92 300 0000001']], [], 'ask'],
    'a number without its country code' => [[['phone' => '0300 0000001']], [], 'ask'],
    'the number they called from' => [[], ['+971 50 000 0001'], 'AE - number'],
    'called from two countries' => [[], ['+971 50 000 0001', '+92 300 0000001'], 'ask'],
    'the contact says more than the calls' => [[['phone' => '+966 50 000 0001']], ['+971 50 000 0001'], 'SA - number'],
    'no number at all' => [[], [], 'ask'],
]);

it('asks with what our user said in another file of the same person', function (array $here, array $there, ?array $said, string $question) {
    $user = User::factory()->create();
    Where::say(whereFile($user, [$there]), $said);

    expect(whereQuestion(whereFile($user, [$here])))->toBe($question);
})->with([
    'the same number' => [['phone' => '+92 300 0000001'], ['phone' => '+92-300-0000001'], ['country' => 'PK', 'city' => 'karachi'], 'PK karachi file'],
    'the same number, once without its country' => [['phone' => '0300 000 0001'], ['phone' => '+92 300 0000001'], ['country' => 'PK', 'city' => 'lahore'], 'PK lahore file'],
    'they live where their number is not from' => [['phone' => '+92 300 0000001'], ['phone' => '+92 300 0000001'], ['country' => 'SA', 'city' => 'riyadh'], 'SA riyadh file'],
    'the same address' => [['email' => 'ahmed@example.test'], ['email' => 'ahmed@example.test'], ['country' => 'GB'], 'GB - file'],
    'skipped there, so not asked here' => [['phone' => '+92 300 0000001'], ['phone' => '+92 300 0000001'], null, 'quiet'],
    'the same last ten digits in another country' => [['phone' => '+92 300 0000001'], ['phone' => '+93 300 0000001'], ['country' => 'AF'], 'PK - number'],
    'another number' => [['phone' => '+92 300 0000001'], ['phone' => '+92 300 0000002'], ['country' => 'PK', 'city' => 'karachi'], 'PK - number'],
    'only the same name' => [[], [], ['country' => 'PK', 'city' => 'karachi'], 'ask'],
]);

it('asks nothing of what a teammate or another workspace knows', function () {
    [$user, $mate] = [User::factory()->create(), User::factory()->create()];
    app(Workspaces::class)->addMember(Workspace::query()->findOrFail($user->current_workspace_id), $mate);
    $elsewhere = app(Workspaces::class)->createFor($user, 'Another');
    $same = [['phone' => '+92 300 0000001', 'email' => 'ahmed@example.test']];
    Where::say(whereFile($mate, $same, workspace: $user->current_workspace_id), ['country' => 'SA', 'city' => 'jeddah']);
    Where::say(whereFile($user, $same, workspace: $elsewhere->id), ['country' => 'SA', 'city' => 'riyadh']);
    $file = whereFile($user, $same);
    expect(whereQuestion($file))->toBe('PK - number');

    // The file is shared with the teammate, one of the calls in it is theirs: their number asks nothing either.
    $file->contacts()->delete();
    CaptureSession::factory()->create(['user_id' => $mate->id, 'workspace_id' => $file->workspace_id, 'client_id' => null, 'caller_number' => '+966 50 000 0001']);
    DB::table('capture_sessions')->update(['client_id' => $file->id]);
    expect(whereQuestion($file))->toBe('ask');

    // An answer about this very file that is not its maker's, because it changed hands, is not read.
    Where::say($file, ['country' => 'PK', 'city' => 'sialkot']);
    expect(Where::of($file))->toMatchArray(['country' => 'PK']);
    DB::table('client_places')->where('client_id', $file->id)->update(['user_id' => $mate->id]);
    expect(Where::of($file))->toBeNull();
});

it('asks nobody where a product or a team is, and still takes it when our user says it', function (string $kind) {
    $file = whereFile(User::factory()->create(), [['phone' => '+92 300 0000001']], $kind);
    expect(whereQuestion($file))->toBe('quiet');

    whereAsk($file, ['country' => 'PK'])->assertOk()->assertJsonPath('where.country', 'PK');
})->with(['project', 'team']);

it('goes with the file, and no other one loses its place', function () {
    $file = whereFile(User::factory()->create());
    Where::say($file, ['country' => 'PK', 'city' => 'sialkot']);
    $kept = whereFile($file->user);
    Where::say($kept, ['country' => 'QA', 'city' => 'doha']);

    $file->delete();
    expect(ClientPlace::acrossPeople()->pluck('city')->all())->toBe(['doha']);
});
