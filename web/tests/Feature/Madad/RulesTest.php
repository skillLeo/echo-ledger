<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Rules;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/pack_world.php';
require_once __DIR__.'/../Facts/Support/private_doors.php';

/*
| "Your rules" of a file (docs/MADAD_API.md, MM-15a): from the person's typed words only, for that person only, read back
| before they are saved, and gone when they are deleted. Who gets a 404 at each address is in MadadRoutesTest; how typed
| words are read is in Unit\Madad\TypedRuleTest. Invented people and words only.
*/

uses(ApiClient::class);

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    config(['madad.MM-15a.a_minute' => 200]);
    madadOpen(base_path('routes/madad'));
    madadFlag('md_window', true);
});
afterEach(fn () => Fx::cleanupDisks());

/**
 * One call to the rules of [$file] by its own person.
 *
 * @param  array<string, mixed>  $body
 */
function rulesCall(array $w, string $method, string $path = '', array $body = []): TestResponse
{
    return test()->api(Fx::token($w['device']))->json($method, "/api/madad/projects/{$w['client']->id}/rules{$path}", $body);
}

/** @return array{user: User, device: Device, client: Client} */
function rulesFile(?User $user = null): array
{
    $user ??= Fx::user();
    $device = Fx::device($user);

    return ['user' => $user, 'device' => $device, 'client' => Client::factory()->create(['user_id' => $user->id, 'workspace_id' => $device->workspace_id])];
}

/** Everything the database holds, with every sealed value opened. */
function rulesDatabase(bool $opened = false): string
{
    $raw = '';
    foreach (Schema::getTables(Schema::getCurrentSchemaListing()) as $table) {
        $raw .= ' '.json_encode(DB::table($table['name'])->get(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    return $opened ? $raw.privateDoorsDecrypted($raw) : $raw;
}

const RULES_TYPED = ['text' => 'Not below 4,500 SAR', 'op' => 'at_least', 'kind' => 'price'];

it('adds, lists, changes and deletes a rule, in the order they were added', function () {
    $w = rulesFile();
    $first = rulesCall($w, 'POST', '', RULES_TYPED)->assertCreated()->assertHeader('Cache-Control', 'no-store, private')->json('data');
    $second = rulesCall($w, 'POST', '', ['text' => 'قسطوں میں نہیں', 'op' => 'never', 'kind' => 'payment'])->assertCreated()->json('data');

    expect($first)->toMatchArray(['kind' => 'price', 'op' => 'at_least', 'value' => ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR'], 'text' => 'Not below 4,500 SAR',
        'language' => 'en', 'topic_id' => null, 'private' => true])
        ->and($second)->toMatchArray(['kind' => 'payment', 'op' => 'never', 'value' => null, 'language' => 'ur']);

    $this->travel(1)->minutes();
    $changed = rulesCall($w, 'PUT', "/{$first['id']}", ['text' => 'At most 7,777 SAR', 'op' => 'at_most', 'kind' => 'payment', 'updated_at' => $first['updated_at']])->assertOk()->json('data');
    expect($changed)->toMatchArray(['id' => $first['id'], 'op' => 'at_most', 'kind' => 'payment', 'value' => ['kind' => 'amount', 'value' => 7777, 'unit' => 'SAR']])
        ->and($changed['updated_at'])->not->toBe($first['updated_at'])
        // The same place in the list, and the old words are nowhere, not even under a seal.
        ->and(rulesCall($w, 'GET')->assertOk()->json('data'))->toBe([$changed, $second])
        ->and(rulesDatabase(opened: true))->toContain('At most 7,777 SAR')->not->toContain('Not below 4,500 SAR');

    rulesCall($w, 'DELETE', "/{$first['id']}")->assertNoContent();
    expect(rulesCall($w, 'GET')->json('data'))->toBe([$second])->and(rulesDatabase(opened: true))->not->toContain('At most 7,777 SAR');
    rulesCall($w, 'DELETE', "/{$first['id']}")->assertNotFound();
    rulesCall($w, 'PUT', "/{$first['id']}", [...RULES_TYPED, 'updated_at' => $first['updated_at']])->assertNotFound();
});

it('reads the words back and saves nothing', function () {
    $w = rulesFile();

    rulesCall($w, 'POST', '/read-back', ['text' => 'Not below 4,500 SAR'])->assertOk()
        ->assertExactJson(['data' => ['kind' => 'price', 'op' => 'at_least', 'value' => ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR'], 'language' => 'en', 'which_money' => false, 'watched' => true]]);
    // What the words do not say for sure is null: the person picks it.
    rulesCall($w, 'POST', '/read-back', ['text' => '50% before the work starts'])->assertOk()->assertJsonPath('data.op', null)->assertJsonPath('data.kind', null)->assertJsonPath('data.watched', null)
        ->assertJsonPath('data.value', ['kind' => 'percent', 'value' => 50]);
    rulesCall($w, 'POST', '/read-back', ['text' => 'Not below 4,500 or 5,000 SAR'])->assertStatus(422)->assertJsonPath('code', 'rule_one_number');
    expect(DB::table('client_rules')->count())->toBe(0);
});

it('answers a clear error with a key and never the words, and saves nothing', function (string $path, array $typed, string $code) {
    $w = rulesFile();
    $answer = rulesCall($w, 'POST', $path, [...RULES_TYPED, ...$typed])->assertStatus(422)->assertJsonPath('code', $code);

    expect($answer->getContent())->not->toContain('MARKWORD')->and(DB::table('client_rules')->count())->toBe(0);
})->with(['', '/read-back'])->with([
    'no number' => [['text' => 'MARKWORD not too cheap'], 'rule_needs_number'],
    'two numbers' => [['text' => 'MARKWORD not below 4,500 or 5,000 SAR'], 'rule_one_number'],
    'no money' => [['text' => 'MARKWORD not below 4500'], 'rule_needs_money'],
    'too long' => [['text' => str_repeat('MARKWORD ', 60)], 'validation_failed'],
    'nothing' => [['text' => '  '], 'validation_failed'],
    'a line break' => [['text' => "MARKWORD\nnot below 4,500 SAR"], 'validation_failed'],
    'no text' => [['text' => ['MARKWORD']], 'validation_failed'],
    'an op of its own' => [['op' => 'MARKWORD'], 'validation_failed'],
    'a kind of its own' => [['kind' => 'MARKWORD'], 'validation_failed'],
    'a language of its own' => [['language' => 'MARKWORD'], 'validation_failed'],
]);

it('needs an op, and a kind or a topic, before it saves', function () {
    $w = rulesFile();
    $door = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, $w['user']->id);
    $topic = $door->saveTopic('website', 'price', ['en' => 'Website'], 'user');

    rulesCall($w, 'POST', '', ['text' => 'Not below 4,500 SAR', 'kind' => 'price'])->assertStatus(422)->assertJsonPath('errors.op.0', fn (string $said): bool => $said !== '');
    rulesCall($w, 'POST', '', ['text' => 'Not below 4,500 SAR', 'op' => 'at_least'])->assertStatus(422)->assertJsonPath('errors.kind.0', fn (string $said): bool => $said !== '');
    // With a topic the kind is the topic's.
    rulesCall($w, 'POST', '', ['text' => 'At most 10%', 'op' => 'at_most', 'topic_id' => $topic])->assertCreated()->assertJsonPath('data.kind', 'price')->assertJsonPath('data.topic_id', $topic);
});

it('takes a bare number in the money of the file\'s own facts', function () {
    $w = rulesFile();
    $door = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, $w['user']->id);
    $door->addFact(['kind' => 'price', 'value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'SAR'], 'status' => 'said', 'source_type' => 'user', 'quote' => 'five thousand', 'language' => 'en',
        'happened_at' => now(), 'made_by' => 'user', 'reader' => 'kf-1']);

    foreach (['Not below 4500', 'Not below 4500 riyals'] as $text) {
        rulesCall($w, 'POST', '/read-back', ['text' => $text, 'kind' => 'price'])->assertOk()->assertJsonPath('data.value', ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR'])->assertJsonPath('data.which_money', false);
    }
    // Another file of the same person has no money yet.
    rulesCall(['client' => Client::factory()->create(['user_id' => $w['user']->id, 'workspace_id' => $w['client']->workspace_id])] + $w, 'POST', '/read-back', ['text' => 'Not below 4500', 'kind' => 'price'])
        ->assertStatus(422)->assertJsonPath('code', 'rule_needs_money');
});

it('changes nothing when the rule was changed on another screen meanwhile', function () {
    $w = rulesFile();
    $rule = rulesCall($w, 'POST', '', RULES_TYPED)->json('data');
    $this->travel(5)->seconds();
    rulesCall($w, 'PUT', "/{$rule['id']}", [...RULES_TYPED, 'text' => 'Not below 4,800 SAR', 'updated_at' => $rule['updated_at']])->assertOk();

    rulesCall($w, 'PUT', "/{$rule['id']}", [...RULES_TYPED, 'text' => 'Not below 4,100 SAR', 'updated_at' => $rule['updated_at']])->assertStatus(409)->assertJsonPath('code', 'rule_changed');
    expect(rulesCall($w, 'GET')->json('data.0.text'))->toBe('Not below 4,800 SAR');
    // An app has to say what it saw, or nobody could tell the two apart.
    foreach ([[], ['updated_at' => null], ['updated_at' => 'MARKNODATE']] as $seen) {
        rulesCall($w, 'PUT', "/{$rule['id']}", [...RULES_TYPED, 'text' => 'Not below 4,100 SAR', ...$seen])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    }
    expect(rulesCall($w, 'GET')->json('data.0.text'))->toBe('Not below 4,800 SAR');
});

it('holds as many rules as the call pack takes, for each file', function () {
    config(['madad.MM-15a.rules' => 3]);
    $w = rulesFile();
    foreach (range(1, 3) as $n) {
        $last = rulesCall($w, 'POST', '', [...RULES_TYPED, 'text' => "Not below {$n},000 SAR"])->assertCreated()->json('data');
    }

    rulesCall($w, 'POST', '', RULES_TYPED)->assertStatus(422)->assertJsonPath('code', 'rules_full')->assertJsonPath('message', 'This file has 3 rules, and that is the most. Delete one first.');
    // A full file still changes a rule, and another file has its own places.
    rulesCall($w, 'PUT', "/{$last['id']}", [...RULES_TYPED, 'updated_at' => $last['updated_at']])->assertOk();
    rulesCall(rulesFile($w['user']), 'POST', '', RULES_TYPED)->assertCreated();
    rulesCall($w, 'DELETE', "/{$last['id']}")->assertNoContent();
    rulesCall($w, 'POST', '', RULES_TYPED)->assertCreated();
});

it('makes a rule only from typed words: no field says where it came from or shows it to others', function () {
    $w = rulesFile();
    $rule = rulesCall($w, 'POST', '', [...RULES_TYPED, 'private' => false, 'value' => ['kind' => 'amount', 'value' => 1, 'unit' => 'SAR'], 'source' => 'document', 'source_type' => 'call',
        'reader' => 'x', 'user_id' => 1, 'client_id' => 'x'])->assertCreated()->json('data');

    expect($rule['private'])->toBeTrue()->and($rule['value']['value'])->toBe(4500)
        ->and((array) DB::table('client_rules')->sole())->toMatchArray(['client_id' => $w['client']->id, 'user_id' => $w['user']->id, 'reader' => 'kf-1']);
});

it('gives a teammate nothing of it, also when the project is shared with the whole team', function () {
    $w = rulesFile();
    rulesCall($w, 'POST', '', RULES_TYPED)->assertCreated();
    $mate = Fx::user();
    app(Workspaces::class)->addMember(Workspace::query()->findOrFail($w['client']->workspace_id), $mate);
    $mates = Fx::device($mate, ['workspace_id' => $w['client']->workspace_id]);
    $this->api(Fx::token($w['device']))->postJson("/api/clients/{$w['client']->id}/shares", ['audience' => 'public'])->assertSuccessful();

    $this->api(Fx::token($mates))->getJson("/api/madad/projects/{$w['client']->id}/rules")->assertNotFound();
});

it('leaves the words and the number of a rule in its own list and nowhere else', function () {
    $log = (string) tempnam(sys_get_temp_dir(), 'log');
    config(['logging.default' => 'rules', 'logging.channels.rules' => ['driver' => 'single', 'path' => $log, 'level' => 'debug'], 'app.debug' => false]);
    $w = rulesFile();
    $marked = ['text' => 'MARKWORDS not below 7,654,321 SAR', 'op' => 'at_least', 'kind' => 'price'];

    $rule = rulesCall($w, 'POST', '', $marked)->assertCreated()->json('data');
    rulesCall($w, 'POST', '/read-back', $marked)->assertOk();
    $again = [...$marked, 'updated_at' => $rule['updated_at']];
    rulesCall($w, 'PUT', "/{$rule['id']}", $again)->assertOk();
    // The ways it goes wrong leave nothing either.
    $answers = [
        rulesCall($w, 'POST', '', [...$marked, 'text' => $marked['text'].' or 7,654,322 SAR'])->assertStatus(422),
        rulesCall($w, 'POST', '', [...$marked, 'topic_id' => 'nowhere'])->assertNotFound(),
        rulesCall($w, 'PUT', '/nowhere', $again)->assertNotFound(),
        rulesCall(rulesFile(), 'PUT', "/{$rule['id']}", $again)->assertNotFound(),
        $this->api(Fx::token($w['device']))->getJson("/api/clients/{$w['client']->id}/workspace")->assertOk(),
        $this->api(Fx::token($w['device']))->getJson('/api/search?q=MARKWORDS')->assertOk(),
        $this->api(Fx::token($w['device']))->postJson('/api/account/export')->assertSuccessful(),
    ];

    $marks = '/MARKWORDS|7,?654,?32/';
    // (A search repeats its own question.)
    $said = str_replace('"MARKWORDS"', '', implode("\n", array_map(fn (TestResponse $one): string => (string) $one->getContent(), $answers)));
    expect(preg_match_all($marks, $said))->toBe(0)
        ->and(preg_match_all($marks, rulesDatabase()))->toBe(0)
        ->and(preg_match_all($marks, (string) file_get_contents($log)))->toBe(0)
        // It is there, sealed, and in the person's own list once.
        ->and(rulesDatabase(opened: true))->toContain('MARKWORDS')
        ->and(array_column(rulesCall($w, 'GET')->json('data'), 'text'))->toBe([$marked['text']]);
    unlink($log);
});

it('stops an app after its tries of a minute, and not its list', function () {
    // The addresses of beforeEach stand with 200 tries; a fresh set of them reads the setting again.
    config(['madad.MM-15a.a_minute' => 3]);
    madadOpen(base_path('routes/madad'));
    $w = rulesFile();
    foreach (range(1, 3) as $ignored) {
        rulesCall($w, 'POST', '/read-back', RULES_TYPED)->assertOk();
    }

    rulesCall($w, 'POST', '', RULES_TYPED)->assertStatus(429)->assertHeader('Retry-After');
    rulesCall($w, 'GET')->assertOk();
    $this->travel(61)->seconds();
    rulesCall($w, 'POST', '', RULES_TYPED)->assertCreated();
});

it('gives the website\'s tab the same list through the same class', function () {
    $w = rulesFile();
    $rules = Rules::of($w['client']);
    $rule = $rules->add(RULES_TYPED);

    expect($rules->all())->toBe([$rule])->and(rulesCall($w, 'GET')->json('data'))->toBe([$rule]);
});

it('stands in the next call pack of its own file, with its number, and in no other', function () {
    assistRelaySetUp();
    packDoor();
    $w = rulesFile();
    $other = Client::factory()->create(['user_id' => $w['user']->id, 'workspace_id' => $w['client']->workspace_id]);
    $pack = function (Client $file): array {
        $call = CaptureSession::factory()->open()->create(['user_id' => $file->user_id, 'workspace_id' => $file->workspace_id, 'client_id' => $file->id]);

        return packAsk($call->id, $file->id)->assertOk()->json('private.rules');
    };
    expect($pack($w['client']))->toBe([]);

    $rule = rulesCall($w, 'POST', '', RULES_TYPED)->assertCreated()->json('data');
    $stands = ['id' => $rule['id'], 'kind' => 'price', 'op' => 'at_least', 'value' => ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR'], 'text' => 'Not below 4,500 SAR'];
    expect($pack($w['client']))->toEqual([$stands])->and($pack($other))->toBe([]);

    $this->travel(1)->minutes();
    rulesCall($w, 'PUT', "/{$rule['id']}", ['text' => 'At most 7,777 SAR', 'op' => 'at_most', 'kind' => 'price', 'updated_at' => $rule['updated_at']])->assertOk();
    expect($pack($w['client']))->toEqual([['op' => 'at_most', 'value' => ['kind' => 'amount', 'value' => 7777, 'unit' => 'SAR'], 'text' => 'At most 7,777 SAR'] + $stands]);
    rulesCall($w, 'DELETE', "/{$rule['id']}")->assertNoContent();
    expect($pack($w['client']))->toBe([]);
});

it('says of a rule that no call can break that Madad will stay silent about it, and a topic changes that', function () {
    assistRelaySetUp();
    packDoor();
    $w = rulesFile();
    $topic = packTopic($w['client'], 'instalments', 'payment', ['en' => 'Instalments']);
    $typed = ['text' => 'Never in instalments', 'op' => 'never', 'kind' => 'payment'];
    $about = ['topic_id' => $topic->id] + $typed;

    rulesCall($w, 'POST', '/read-back', $typed)->assertOk()->assertJsonPath('data.watched', false);
    rulesCall($w, 'POST', '/read-back', $about)->assertOk()->assertJsonPath('data.watched', true);
    rulesCall($w, 'POST', '', $typed)->assertCreated()->assertJsonPath('data.watched', false);
    $heard = rulesCall($w, 'POST', '', $about)->assertCreated()->assertJsonPath('data.watched', true)->json('data.id');

    // What the screen says is what the call does: only the one with a topic is in the pack.
    $call = CaptureSession::factory()->open()->create(['user_id' => $w['user']->id, 'workspace_id' => $w['client']->workspace_id, 'client_id' => $w['client']->id]);
    expect(array_column(rulesCall($w, 'GET')->json('data'), 'watched'))->toBe([false, true])
        ->and(array_column(packAsk($call->id, $w['client']->id)->assertOk()->json('private.rules'), 'id'))->toBe([$heard]);
});

it('tells the relay that there is a rule no code can compare, and nothing of the rule', function (string $text, string $op, string $kind) {
    assistRelaySetUp();
    packDoor();
    $w = rulesFile();
    $call = CaptureSession::factory()->open()->create(['user_id' => $w['user']->id, 'workspace_id' => $w['client']->workspace_id, 'client_id' => $w['client']->id]);
    $pack = fn () => packAsk($call->id, $w['client']->id)->assertOk()->json();
    rulesCall($w, 'POST', '', ['text' => 'At least 4,500 SAR', 'op' => 'at_least', 'kind' => 'price'])->assertCreated();
    $without = $pack();
    expect($without)->not->toHaveKey('silent_rule')->and($without['private']['rules'])->toHaveCount(1);

    $id = rulesCall($w, 'POST', '', ['text' => $text, 'op' => $op, 'kind' => $kind])->assertCreated()->assertJsonPath('data.watched', false)->json('data.id');
    // The flag is all that is new: not its words, its kind, its id or how many there are.
    $with = $pack();
    expect($with['silent_rule'])->toBeTrue()
        ->and(Arr::except($with, ['silent_rule', 'version', 'made_at']))->toEqual(Arr::except($without, ['version', 'made_at']))
        ->and(json_encode($with, JSON_UNESCAPED_UNICODE))->not->toContain($text)->not->toContain($id);

    rulesCall($w, 'DELETE', "/{$id}")->assertNoContent();
    expect($pack())->not->toHaveKey('silent_rule');
})->with([
    'two days' => ['Never on Friday or Saturday', 'never', 'date'],
    'a short name' => ['never sat', 'never', 'date'],
    'Urdu in Latin letters' => ['kabhi jume ko nahi', 'never', 'date'],
    'Arabic' => ['ليس الجمعة أو السبت', 'never', 'date'],
    'no day at all' => ['Never like last time', 'never', 'other'],
]);
