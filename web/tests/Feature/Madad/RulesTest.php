<?php

declare(strict_types=1);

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
function rulesCall(object $test, array $w, string $method, string $path = '', array $body = []): TestResponse
{
    return $test->api(Fx::token($w['device']))->json($method, "/api/madad/projects/{$w['client']->id}/rules{$path}", $body);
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
    foreach (Schema::getTables() as $table) {
        $raw .= ' '.json_encode(DB::table($table['name'])->get(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    return $opened ? $raw.privateDoorsDecrypted($raw) : $raw;
}

const RULES_TYPED = ['text' => 'Not below 4,500 SAR', 'op' => 'at_least', 'kind' => 'price'];

it('adds, lists, changes and deletes a rule, in the order they were added', function () {
    $w = rulesFile();
    $first = rulesCall($this, $w, 'POST', '', RULES_TYPED)->assertCreated()->assertHeader('Cache-Control', 'no-store, private')->json('data');
    $second = rulesCall($this, $w, 'POST', '', ['text' => 'قسطوں میں نہیں', 'op' => 'never', 'kind' => 'payment'])->assertCreated()->json('data');

    expect($first)->toMatchArray(['kind' => 'price', 'op' => 'at_least', 'value' => ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR'], 'text' => 'Not below 4,500 SAR',
        'language' => 'en', 'topic_id' => null, 'private' => true])
        ->and($second)->toMatchArray(['kind' => 'payment', 'op' => 'never', 'value' => null, 'language' => 'ur']);

    $this->travel(1)->minutes();
    $changed = rulesCall($this, $w, 'PUT', "/{$first['id']}", ['text' => 'At most 7,777 SAR', 'op' => 'at_most', 'kind' => 'payment', 'updated_at' => $first['updated_at']])->assertOk()->json('data');
    expect($changed)->toMatchArray(['id' => $first['id'], 'op' => 'at_most', 'kind' => 'payment', 'value' => ['kind' => 'amount', 'value' => 7777, 'unit' => 'SAR']])
        ->and($changed['updated_at'])->not->toBe($first['updated_at'])
        // The same place in the list, and the old words are nowhere, not even under a seal.
        ->and(rulesCall($this, $w, 'GET')->assertOk()->json('data'))->toBe([$changed, $second])
        ->and(rulesDatabase(opened: true))->toContain('At most 7,777 SAR')->not->toContain('Not below 4,500 SAR');

    rulesCall($this, $w, 'DELETE', "/{$first['id']}")->assertNoContent();
    expect(rulesCall($this, $w, 'GET')->json('data'))->toBe([$second])->and(rulesDatabase(opened: true))->not->toContain('At most 7,777 SAR');
    rulesCall($this, $w, 'DELETE', "/{$first['id']}")->assertNotFound();
    rulesCall($this, $w, 'PUT', "/{$first['id']}", RULES_TYPED)->assertNotFound();
});

it('reads the words back and saves nothing', function () {
    $w = rulesFile();

    rulesCall($this, $w, 'POST', '/read-back', ['text' => 'Not below 4,500 SAR'])->assertOk()
        ->assertExactJson(['data' => ['kind' => 'price', 'op' => 'at_least', 'value' => ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR'], 'language' => 'en', 'which_money' => false]]);
    // What the words do not say for sure is null: the person picks it.
    rulesCall($this, $w, 'POST', '/read-back', ['text' => '50% before the work starts'])->assertOk()->assertJsonPath('data.op', null)->assertJsonPath('data.kind', null)
        ->assertJsonPath('data.value', ['kind' => 'percent', 'value' => 50]);
    rulesCall($this, $w, 'POST', '/read-back', ['text' => 'Not below 4,500 or 5,000 SAR'])->assertStatus(422)->assertJsonPath('code', 'rule_one_number');
    expect(DB::table('client_rules')->count())->toBe(0);
});

it('answers a clear error with a key and never the words, and saves nothing', function (string $path, array $typed, string $code) {
    $w = rulesFile();
    $answer = rulesCall($this, $w, 'POST', $path, [...RULES_TYPED, ...$typed])->assertStatus(422)->assertJsonPath('code', $code);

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

    rulesCall($this, $w, 'POST', '', ['text' => 'Not below 4,500 SAR', 'kind' => 'price'])->assertStatus(422)->assertJsonPath('errors.op.0', fn (string $said): bool => $said !== '');
    rulesCall($this, $w, 'POST', '', ['text' => 'Not below 4,500 SAR', 'op' => 'at_least'])->assertStatus(422)->assertJsonPath('errors.kind.0', fn (string $said): bool => $said !== '');
    // With a topic the kind is the topic's.
    rulesCall($this, $w, 'POST', '', ['text' => 'At most 10%', 'op' => 'at_most', 'topic_id' => $topic])->assertCreated()->assertJsonPath('data.kind', 'price')->assertJsonPath('data.topic_id', $topic);
});

it('takes a bare number in the money of the file\'s own facts', function () {
    $w = rulesFile();
    $door = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, $w['user']->id);
    $door->addFact(['kind' => 'price', 'value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'SAR'], 'status' => 'said', 'source_type' => 'user', 'quote' => 'five thousand', 'language' => 'en',
        'happened_at' => now(), 'made_by' => 'user', 'reader' => 'kf-1']);

    foreach (['Not below 4500', 'Not below 4500 riyals'] as $text) {
        rulesCall($this, $w, 'POST', '/read-back', ['text' => $text, 'kind' => 'price'])->assertOk()->assertJsonPath('data.value', ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR'])->assertJsonPath('data.which_money', false);
    }
    // Another file of the same person has no money yet.
    rulesCall($this, ['client' => Client::factory()->create(['user_id' => $w['user']->id, 'workspace_id' => $w['client']->workspace_id])] + $w, 'POST', '/read-back', ['text' => 'Not below 4500', 'kind' => 'price'])
        ->assertStatus(422)->assertJsonPath('code', 'rule_needs_money');
});

it('changes nothing when the rule was changed on another screen meanwhile', function () {
    $w = rulesFile();
    $rule = rulesCall($this, $w, 'POST', '', RULES_TYPED)->json('data');
    $this->travel(5)->seconds();
    rulesCall($this, $w, 'PUT', "/{$rule['id']}", [...RULES_TYPED, 'text' => 'Not below 4,800 SAR', 'updated_at' => $rule['updated_at']])->assertOk();

    rulesCall($this, $w, 'PUT', "/{$rule['id']}", [...RULES_TYPED, 'text' => 'Not below 4,100 SAR', 'updated_at' => $rule['updated_at']])->assertStatus(409)->assertJsonPath('code', 'rule_changed');
    expect(rulesCall($this, $w, 'GET')->json('data.0.text'))->toBe('Not below 4,800 SAR');
    // An app that does not say what it saw changes it all the same.
    rulesCall($this, $w, 'PUT', "/{$rule['id']}", [...RULES_TYPED, 'text' => 'Not below 4,100 SAR'])->assertOk()->assertJsonPath('data.text', 'Not below 4,100 SAR');
});

it('holds as many rules as the call pack takes, for each file', function () {
    config(['madad.MM-15a.rules' => 3]);
    $w = rulesFile();
    foreach (range(1, 3) as $n) {
        $last = rulesCall($this, $w, 'POST', '', [...RULES_TYPED, 'text' => "Not below {$n},000 SAR"])->assertCreated()->json('data.id');
    }

    rulesCall($this, $w, 'POST', '', RULES_TYPED)->assertStatus(422)->assertJsonPath('code', 'rules_full')->assertJsonPath('message', 'This file has 3 rules, and that is the most. Delete one first.');
    // A full file still changes a rule, and another file has its own places.
    rulesCall($this, $w, 'PUT', "/{$last}", RULES_TYPED)->assertOk();
    rulesCall($this, rulesFile($w['user']), 'POST', '', RULES_TYPED)->assertCreated();
    rulesCall($this, $w, 'DELETE', "/{$last}")->assertNoContent();
    rulesCall($this, $w, 'POST', '', RULES_TYPED)->assertCreated();
});

it('makes a rule only from typed words: no field says where it came from or shows it to others', function () {
    $w = rulesFile();
    $rule = rulesCall($this, $w, 'POST', '', [...RULES_TYPED, 'private' => false, 'value' => ['kind' => 'amount', 'value' => 1, 'unit' => 'SAR'], 'source' => 'document', 'source_type' => 'call',
        'reader' => 'x', 'user_id' => 1, 'client_id' => 'x'])->assertCreated()->json('data');

    expect($rule['private'])->toBeTrue()->and($rule['value']['value'])->toBe(4500)
        ->and((array) DB::table('client_rules')->sole())->toMatchArray(['client_id' => $w['client']->id, 'user_id' => $w['user']->id, 'reader' => 'kf-1']);
});

it('gives a teammate nothing of it, also when the project is shared with the whole team', function () {
    $w = rulesFile();
    rulesCall($this, $w, 'POST', '', RULES_TYPED)->assertCreated();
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

    $rule = rulesCall($this, $w, 'POST', '', $marked)->assertCreated()->json('data');
    rulesCall($this, $w, 'POST', '/read-back', $marked)->assertOk();
    rulesCall($this, $w, 'PUT', "/{$rule['id']}", $marked)->assertOk();
    // The ways it goes wrong leave nothing either.
    $answers = [
        rulesCall($this, $w, 'POST', '', [...$marked, 'text' => $marked['text'].' or 7,654,322 SAR'])->assertStatus(422),
        rulesCall($this, $w, 'POST', '', [...$marked, 'topic_id' => 'nowhere'])->assertNotFound(),
        rulesCall($this, $w, 'PUT', '/nowhere', $marked)->assertNotFound(),
        rulesCall($this, rulesFile(), 'PUT', "/{$rule['id']}", $marked)->assertNotFound(),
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
        ->and(array_column(rulesCall($this, $w, 'GET')->json('data'), 'text'))->toBe([$marked['text']]);
    unlink($log);
});

it('stops an app after its tries of a minute, and not its list', function () {
    // The addresses of beforeEach stand with 200 tries; a fresh set of them reads the setting again.
    config(['madad.MM-15a.a_minute' => 3]);
    madadOpen(base_path('routes/madad'));
    $w = rulesFile();
    foreach (range(1, 3) as $ignored) {
        rulesCall($this, $w, 'POST', '/read-back', RULES_TYPED)->assertOk();
    }

    rulesCall($this, $w, 'POST', '', RULES_TYPED)->assertStatus(429)->assertHeader('Retry-After');
    rulesCall($this, $w, 'GET')->assertOk();
    $this->travel(61)->seconds();
    rulesCall($this, $w, 'POST', '', RULES_TYPED)->assertCreated();
});

it('gives the website\'s tab the same list through the same class', function () {
    $w = rulesFile();
    $rules = Rules::of($w['client']);
    $rule = $rules->add(RULES_TYPED);

    expect($rules->all())->toBe([$rule])->and(rulesCall($this, $w, 'GET')->json('data'))->toBe([$rule]);
});
