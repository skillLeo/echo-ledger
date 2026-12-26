<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Models\AssistPrep;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Madad\PageSwitch;
use App\Services\Madad\People;
use App\Services\Madad\ProjectFacts;
use App\Services\SettingsRepository;
use App\Services\ShareLinks;
use App\Services\Sharing\Teammates;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/pack_world.php';

/*
| People & projects (docs/MADAD_API.md, MM-04b): everybody a person talks with in one answer, one file with what is known
| in it, and its label. The list, the page and the counts never say two things, and of a private rule nothing goes out but
| how many there are.
*/

uses(ApiClient::class);

/** What the app of [$user] gets for [$path]. */
function peopleAsk(User $user, string $path = '', string $method = 'GET', array $body = []): TestResponse
{
    return test()->api(Fx::token(Fx::device($user)))->json($method, "/api/madad/projects{$path}", $body);
}

/** @return array<string, mixed> the row of [$file] in its maker's list */
function peopleRow(Client $file): array
{
    return array_column(People::all((int) $file->workspace_id, (int) $file->user_id)['projects'], null, 'id')[$file->id];
}

/** @return array<string, array<string, mixed>> what is known in [$file], by topic */
function peopleKnows(Client $file): array
{
    return array_column(array_map(fn (array $row): array => ['of' => $row['topic']['id'] ?? '-', ...$row], People::one($file->fresh())['topics']), null, 'of');
}

/** A call of [$user] in no file. */
function peopleLoose(User $user, array $call = []): CaptureSession
{
    return CaptureSession::factory()->create(['user_id' => $user->id, 'workspace_id' => $user->current_workspace_id, 'client_id' => null, 'source_app' => SourceApp::WhatsApp,
        'status' => SessionStatus::Completed, 'title' => null, 'started_at' => now()->subHour(), 'ended_at' => now(), ...$call]);
}

it('lists a person with what was agreed last and what is to settle', function () {
    ['user' => $user, 'file' => $file, 'facts' => $facts] = packStory();
    packDoor();

    peopleAsk($user)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson([
        'projects' => [[
            'id' => $file->id, 'parent_id' => null, 'name' => 'James · Harbor Foods', 'kind' => 'client', 'pinned' => false,
            'calls' => 3, 'voice_notes' => 0, 'documents' => 1, 'read' => ['done' => 4, 'of' => 4], 'knows' => 4, 'agreed' => 1, 'open' => 2,
            'last_call_at' => '2026-12-15T10:00:00+03:00', 'next_call_at' => null,
            'last_agreed' => [['what' => 'agreed', 'id' => $facts['website']->id, 'topic' => ['id' => 'website', 'kind' => 'price', 'names' => ['en' => 'Website', 'ar' => 'الموقع', 'ur' => 'ویب سائٹ']],
                'by' => 'them', 'value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'riyal'], 'tax' => 'plus', 'at' => '2026-12-01T15:12:00+03:00']],
            'to_settle' => [
                ['what' => 'promise', 'id' => $facts['logo']->id, 'topic' => ['id' => 'logo-payment', 'kind' => 'promise', 'names' => ['en' => 'Logo payment', 'ar' => 'دفعة الشعار', 'ur' => 'لوگو کی ادائیگی']],
                    'by' => 'them', 'value' => ['kind' => 'day', 'value' => 'next week'], 'at' => '2026-12-15T10:03:44+03:00', 'due' => '2026-12-27', 'late' => false, 'checked' => false, 'times' => 2],
                ['what' => 'offer', 'id' => $facts['payment']->id, 'topic' => ['id' => 'first-payment', 'kind' => 'payment', 'names' => ['en' => 'First payment', 'ar' => 'الدفعة الأولى', 'ur' => 'پہلی ادائیگی']],
                    'by' => 'me', 'value' => ['kind' => 'percent', 'value' => 50], 'at' => '2026-12-08T10:06:10+03:00', 'checked' => false],
            ],
        ]],
        'loose' => ['count' => 0, 'calls' => []],
        'suggestion' => null,
    ]);
});

it('shows one person: what is known, the calls, the documents and how many rules there are', function () {
    ['user' => $user, 'file' => $file, 'facts' => $facts, 'calls' => $calls, 'paper' => $paper] = packStory();
    packDoor();
    $line = fn (string $call, int $ms, string $by, string $quote, string $at, int $long = 3000): array => ['kind' => 'call', 'recording_id' => $calls[$call]->id, 'start_ms' => $ms, 'end_ms' => $ms + $long,
        'said_by' => $by, 'quote' => $quote, 'quote_lang' => 'en', 'at' => $at, 'playable' => true];
    $topic = fn (string $id, string $kind, string $en, string $ar, string $ur): array => ['id' => $id, 'kind' => $kind, 'names' => ['en' => $en, 'ar' => $ar, 'ur' => $ur]];
    [$offer, $promise] = [
        ['id' => $facts['payment']->id, 'topic' => $topic('first-payment', 'payment', 'First payment', 'الدفعة الأولى', 'پہلی ادائیگی'), 'by' => 'me', 'value' => ['kind' => 'percent', 'value' => 50],
            'at' => '2026-12-08T10:06:10+03:00', 'checked' => false, 'proof' => [$line('second', 370_000, 'me', 'Fifty percent before we start.', '2026-12-08T10:06:10+03:00')]],
        ['id' => $facts['logo']->id, 'topic' => $topic('logo-payment', 'promise', 'Logo payment', 'دفعة الشعار', 'لوگو کی ادائیگی'), 'by' => 'them'],
    ];
    $third = $line('third', 224_000, 'them', 'The logo, next week.', '2026-12-15T10:03:44+03:00');
    $call = fn (string $of, string $at, int $facts): array => ['id' => $calls[$of]->id, 'title' => $calls[$of]->displayTitle(), 'title_source' => $calls[$of]->titleSource(), 'source_app' => 'zoom',
        'started_at' => $at, 'duration_ms' => $calls[$of]->duration_ms, 'facts' => $facts];

    peopleAsk($user, "/{$file->id}")->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson([
        'project' => ['id' => $file->id, 'name' => 'James · Harbor Foods', 'kind' => 'client'],
        'next_call_at' => null, 'last_call_at' => '2026-12-15T10:00:00+03:00', 'read' => ['done' => 4, 'of' => 4],
        'counts' => ['calls' => 3, 'voice_notes' => 0, 'documents' => 1, 'knows' => 4, 'agreed' => 1, 'open' => 2, 'rules' => 2],
        'topics' => [
            ['state' => 'agreed', 'id' => $facts['website']->id, 'topic' => $topic('website', 'price', 'Website', 'الموقع', 'ویب سائٹ'), 'by' => 'them', 'value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'riyal'],
                'tax' => 'plus', 'at' => '2026-12-01T15:12:00+03:00', 'open' => [], 'proof' => [
                    $line('first', 872_000, 'them', 'Five thousand for the website is fine.', '2026-12-01T15:12:00+03:00'), $line('first', 876_000, 'me', 'Yes, agreed.', '2026-12-01T15:12:04+03:00', 1500)]],
            ['state' => 'document', 'id' => $facts['app']->id, 'topic' => $topic('mobile-app', 'price', 'Mobile app', 'التطبيق', 'موبائل ایپ'), 'value' => ['kind' => 'scope', 'value' => 'own_price'],
                'at' => '2026-11-20T09:00:00+03:00', 'checked' => false, 'open' => [], 'proof' => [['kind' => 'document', 'file_id' => $paper->id, 'name' => 'Quotation-v2.pdf', 'page' => 2,
                    'quote' => 'Mobile app: separate price.', 'quote_lang' => 'en', 'at' => '2026-11-20T09:00:00+03:00']]],
            ['state' => 'open', ...$promise, 'value' => ['kind' => 'day', 'value' => 'next week'], 'at' => '2026-12-15T10:03:44+03:00', 'checked' => false, 'proof' => [$third], 'open' => [
                ['what' => 'promise', ...$promise, 'due' => '2026-12-27', 'late' => false, 'checked' => false, 'times' => 2, 'proof' => [$third, $line('first', 1_204_000, 'them', 'I will pay for the logo next week.', '2026-12-01T15:17:32+03:00')]]]],
            ['state' => 'open', ...$offer, 'open' => [['what' => 'offer', ...$offer]]],
        ],
        'calls' => [$call('third', '2026-12-15T10:00:00+03:00', 1), $call('second', '2026-12-08T10:00:00+03:00', 1), $call('first', '2026-12-01T14:57:28+03:00', 2)],
        'documents' => [['id' => $paper->id, 'name' => 'Quotation-v2.pdf', 'mime' => 'application/pdf', 'pages' => 2, 'status' => 'ready', 'added_at' => '2026-11-20T09:00:00+03:00', 'facts' => 2]],
    ]);
});

it('says what changed, and what it was before on which day', function () {
    ['file' => $file, 'calls' => $calls, 'topics' => $topics] = packStory();
    $door = ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id);
    $deal = fn (string $call, int $amount, array $more = []): ?string => $door->addFact([...packDeal($calls[$call], $topics['website'], 90_000, "It is {$amount}.", $amount)->getAttributes(), 'value' => ['kind' => 'amount', 'value' => $amount, 'unit' => 'riyal'],
        'quote' => "It is {$amount}.", 'answer' => ['segment_index' => 1, 'said_by' => 'me', 'quote' => 'Yes.'], ...$more]);
    // The helper's own row was only for its columns; the door puts a new deal in the place of the old one.
    $change = function (string $call, int $amount) use ($deal): string {
        $id = $deal($call, $amount, ['id' => (string) Str::ulid()]);
        ClientFact::query()->where('quote_start', null)->whereKeyNot($id)->whereNull('replaced_at')->where('start_ms', 90_000)->delete();

        return (string) $id;
    };
    expect(peopleKnows($file)['website'])->toMatchArray(['state' => 'agreed'])->not->toHaveKey('before');

    $change('second', 4800);
    expect(peopleKnows($file)['website'])->toMatchArray(['state' => 'changed', 'value' => ['kind' => 'amount', 'value' => 4800, 'unit' => 'riyal'],
        'before' => ['value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'riyal'], 'tax' => 'plus', 'at' => '2026-12-01T15:12:00+03:00']]);

    // Said once more: still changed, from the value before and not from the same one. A correction was never the deal.
    $again = $change('third', 4800);
    expect(peopleKnows($file)['website']['before']['value']['value'])->toBe(5000);
    $door->fix($again, '4,900', ['kind' => 'amount', 'value' => 4900, 'unit' => 'riyal']);
    expect(peopleKnows($file)['website'])->toMatchArray(['state' => 'changed', 'value' => ['kind' => 'amount', 'value' => 4900, 'unit' => 'riyal']])
        ->and(peopleKnows($file)['website']['before'])->toBe(['value' => ['kind' => 'amount', 'value' => 4800, 'unit' => 'riyal'], 'at' => '2026-12-08T10:01:30+03:00']);
});

it('never calls a deal agreed that a newer call may have changed', function (Closure $happens, string $state, array $open) {
    $story = packStory();
    $happens($story);
    $knows = peopleKnows($story['file']);

    expect($knows['website']['state'])->toBe($state)
        ->and(array_column($knows['website']['open'], 'what'))->toBe($open)
        ->and(peopleRow($story['file'])['agreed'])->toBe(count(array_filter($knows, fn (array $row): bool => in_array($row['state'], ['agreed', 'changed'], true))));
})->with([
    'a newer call nobody read yet' => [fn (array $s) => packCall($s['file'], '2026-12-20 10:00:00', read: false), 'unsure', []],
    'a yes to another price that waits' => [fn (array $s) => packSaid($s['calls']['third'], $s['topics']['website'], 5000, 'Four thousand, yes?', ['status' => 'accepted', 'value' => ['kind' => 'amount', 'value' => 4000, 'unit' => 'riyal'],
        'answer' => ['segment_index' => 1, 'said_by' => 'me', 'quote' => 'Yes.']]), 'unsure', ['yes_waits']],
    'an offer below it, nobody answered' => [fn (array $s) => packSaid($s['calls']['third'], $s['topics']['website'], 5000, 'Can we say four thousand?', ['status' => 'offered', 'value' => ['kind' => 'amount', 'value' => 4000, 'unit' => 'riyal']]), 'agreed', ['offer']],
    'called off' => [function (array $s): void {
        packDeal($s['calls']['third'], $s['topics']['website'], 5000, 'Then no website.', 5000, ['status' => 'cancelled']);
        $s['facts']['website']->update(['replaced_at' => now()]);
    }, 'cancelled', []],
]);

it('says who said or wrote it where nothing was agreed', function () {
    ['file' => $file, 'calls' => $calls] = packStory();
    $topic = fn (string $slug) => packTopic($file, $slug, 'other', ['en' => $slug]);
    packSaid($calls['first'], $topic('hours'), 1000, 'I work nine to five.', ['value' => ['kind' => 'text', 'value' => 'nine to five']]);
    packSaid($calls['first'], $topic('mine'), 2000, 'Written by hand', ['source_type' => 'user', 'said_by' => null, 'made_by' => 'user', 'confirmed_at' => now()]);
    packSaid($calls['first'], $topic('kept'), 3000, 'I sent it.', ['kind' => 'promise', 'outcome' => 'kept']);
    // An amount and a promise about one thing: the amount stands, the promise is open.
    packSaid($calls['first'], $photos = $topic('photos'), 4000, 'The photos cost 300.', ['value' => ['kind' => 'amount', 'value' => 300, 'unit' => 'SAR']]);
    packSaid($calls['second'], $photos, 5000, 'I send them on Monday.', ['kind' => 'promise', 'value' => ['kind' => 'day', 'value' => 'Monday', 'due' => '2026-12-21']]);
    packSaid($calls['third'], null, 6000, 'And that too?', ['status' => 'accepted', 'answer' => ['segment_index' => 1, 'said_by' => 'me', 'quote' => 'Yes.']]);
    packSaid($calls['third'], null, 7000, 'About nothing we know.');
    $knows = peopleKnows($file);

    expect(array_map(fn (array $row): string => $row['state'], $knows))->toMatchArray(['hours' => 'said', 'mine' => 'noted', 'kept' => 'said', 'photos' => 'said', '-' => 'open'])
        ->and($knows['hours']['by'])->toBe('them')
        ->and($knows['kept'])->toMatchArray(['outcome' => 'kept', 'open' => []])
        ->and($knows['photos']['value']['value'])->toBe(300)
        ->and(Arr::only($knows['photos']['open'][0], ['what', 'due', 'late']))->toBe(['what' => 'promise', 'due' => '2026-12-21', 'late' => true])
        ->and($knows['-'])->not->toHaveKey('topic')->and($knows['-']['open'][0]['what'])->toBe('yes_waits');
});

it('says the same in the list, in the counts and on the page, whatever happened', function (int $seed) {
    mt_srand($seed);
    $this->travelTo(packTime('2026-12-25 11:00:00'));
    $one = fn (array $of): mixed => $of[mt_rand(0, count($of) - 1)];
    $file = Client::factory()->create();
    $topics = array_map(fn (string $slug): string => packTopic($file, $slug, 'price', ['en' => $slug])->id, ['one', 'two', 'three', 'four']);
    $calls = array_map(fn (): CaptureSession => packCall($file, '2026-12-'.mt_rand(1, 24).' '.mt_rand(8, 20).':00:00', read: mt_rand(0, 4) > 0), range(1, 4));
    foreach (range(1, 14) as $n) {
        $status = $one(ClientFact::STATUSES);
        $deal = in_array($status, ClientFact::DEAL_STATUSES, true);
        packSaid($one($calls), null, mt_rand(0, 60) * 1000, "x{$n}", ['topic_id' => $one([null, ...$topics, ...$topics]), 'kind' => $one(['price', 'price', 'promise']), 'status' => $status, 'closed_by' => $deal ? 'user' : null,
            'said_by' => $one(['me', 'them']), 'outcome' => $one([null, null, 'kept']), 'value' => $one([null, ['kind' => 'amount', 'value' => mt_rand(1, 3) * 1000, 'unit' => 'SAR', 'due' => $one([null, '2026-12-24', '2026-12-28'])]]),
            'answer' => $deal || $status === 'accepted' ? ['segment_index' => 1, 'quote' => 'Yes'] : null, 'verdict' => $one([null, null, null, 'right', 'not_important']), 'replaced_at' => mt_rand(0, 4) === 0 ? now() : null]);
    }
    $page = People::one($file->fresh());
    $row = peopleRow($file);
    $agreed = array_filter($page['topics'], fn (array $topic): bool => in_array($topic['state'], ['agreed', 'changed'], true));

    expect(Arr::only($page['counts'], ['calls', 'documents', 'knows', 'agreed', 'open']))->toBe(Arr::only($row, ['calls', 'documents', 'knows', 'agreed', 'open']))
        ->and(count(array_filter($page['topics'], fn (array $topic): bool => isset($topic['topic']))))->toBe($row['knows'])
        ->and(count($agreed))->toBe($row['agreed'])
        ->and(array_sum(array_map(fn (array $topic): int => count($topic['open']), $page['topics'])))->toBe($row['open'])
        ->and(array_slice(array_column($agreed, 'id'), 0, 1))->toBe(array_slice(array_column($row['last_agreed'], 'id'), 0, 1))
        ->and(array_filter($page['topics'], fn (array $topic): bool => $topic['proof'] === []))->toBe([]);
})->with(range(1, 12));

it('leaves out a fact whose proof does not open, everywhere', function (Closure $gone) {
    $story = packStory();
    $gone($story);
    $page = People::one($story['file']->fresh());
    $row = peopleRow($story['file']);

    expect((string) json_encode([$page, $row], JSON_UNESCAPED_UNICODE))->not->toContain('Five thousand')->not->toContain($story['facts']['website']->id)
        ->and($row['agreed'])->toBe(0)->and($row['last_agreed'])->toBe([])->and($page['counts']['agreed'])->toBe(0);
})->with([
    'the call is in Trash' => [fn (array $s) => $s['calls']['first']->delete()],
    'the words of the call are gone' => [fn (array $s) => $s['calls']['first']->finalTranscript->delete()],
    'its words were edited and not checked again' => [fn (array $s) => $s['facts']['website']->update(['proof_state' => 'waiting'])],
    'the person said it is not important' => [fn (array $s) => $s['facts']['website']->update(['verdict' => 'not_important'])],
]);

it('puts who is called next first, then who was called last', function () {
    $this->travelTo(packTime('2026-12-25 11:00:00'));
    $user = User::factory()->create(['timezone' => 'Asia/Riyadh']);
    $file = fn (string $name, array $more = []): Client => Client::factory()->create(['user_id' => $user->id, 'name' => $name, ...$more]);
    $plan = fn (Client $of, string $at, array $more = []): AssistPrep => AssistPrep::query()->create(['workspace_id' => $of->workspace_id, 'user_id' => $user->id, 'client_id' => $of->id, 'meeting_type' => 'general',
        'title' => 'x', 'hint_level' => 'keywords', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'scheduled', 'scheduled_at' => packTime($at), ...$more]);
    [$quiet, $old, $new, $soon, $later] = [$file('A quiet'), $file('B old'), $file('C new'), $file('D soon'), $file('E later')];
    $file('F pinned', ['pinned' => true]);
    $file('G away', ['archived_at' => now()]);
    packCall($old, '2026-12-01 10:00:00');
    packCall($new, '2026-12-24 10:00:00');
    $plan($later, '2026-12-28 09:00:00');
    $plan($soon, '2026-12-26 09:00:00');
    $plan($soon, '2026-12-27 09:00:00');
    // Over, called off, or without a day: no next call.
    $plan($quiet, '2026-12-25 10:00:00');
    $plan($quiet, '2026-12-26 08:00:00', ['status' => 'cancelled']);
    $plan($quiet, '2026-12-26 08:00:00')->delete();
    $list = People::all((int) $user->current_workspace_id, $user->id)['projects'];

    expect(array_column($list, 'name'))->toBe(['F pinned', 'D soon', 'E later', 'C new', 'B old', 'A quiet'])
        ->and(array_column($list, 'next_call_at', 'name'))->toMatchArray(['D soon' => '2026-12-26T09:00:00+03:00', 'E later' => '2026-12-28T09:00:00+03:00', 'A quiet' => null])
        ->and(People::one($soon->fresh())['next_call_at'])->toBe('2026-12-26T09:00:00+03:00');
});

it('answers for everybody else when a file is deleted while the list is made', function () {
    ['user' => $user, 'file' => $file] = packStory();
    $gone = Client::factory()->create(['user_id' => $user->id, 'workspace_id' => $user->current_workspace_id]);
    packDoor();
    // Right after the list has read the files, and before anything is counted in them.
    DB::listen(function ($query) use ($gone): void {
        if (str_contains($query->sql, 'pinned') && str_starts_with($query->sql, 'select')) {
            Client::query()->whereKey($gone->id)->toBase()->delete();
        }
    });

    expect(peopleAsk($user)->assertOk()->json('projects.*.id'))->toBe([$file->id]);
});

it('shows the calls in no file, the newest first', function () {
    $this->travelTo(packTime('2026-12-25 11:00:00'));
    $user = User::factory()->create(['timezone' => 'Asia/Riyadh']);
    $first = peopleLoose($user, ['started_at' => packTime('2026-12-24 10:00:00'), 'caller_name' => 'Ahmed', 'duration_ms' => 360_000]);
    $second = peopleLoose($user, ['started_at' => packTime('2026-12-25 09:00:00'), 'source_app' => SourceApp::Zoom]);
    peopleLoose($user, ['source_app' => SourceApp::VoiceNote]);
    peopleLoose($user, ['status' => SessionStatus::Recording, 'ended_at' => null]);
    peopleLoose($user)->delete();
    packCall(Client::factory()->create(['user_id' => $user->id, 'name' => 'Sara']), '2026-12-20 10:00:00');
    peopleLoose(User::factory()->create());
    $loose = fn (): array => People::all((int) $user->current_workspace_id, $user->id)['loose'];

    expect($loose()['count'])->toBe(2)->and(array_column($loose()['calls'], 'id'))->toBe([$second->id, $first->id])
        ->and($loose()['calls'][1])->toBe(['id' => $first->id, 'title' => 'Call with Ahmed', 'title_source' => 'person', 'source_app' => 'whatsapp', 'started_at' => '2026-12-24T10:00:00+03:00', 'duration_ms' => 360_000]);
    foreach (range(1, 51) as $n) {
        peopleLoose($user);
    }
    expect($loose()['count'])->toBe(53)->and($loose()['calls'])->toHaveCount(50);
});

it('asks whose the calls in no file could be, and never guesses between two', function (array $calls, ?array $answer) {
    $user = User::factory()->create();
    $files = [];
    foreach (['ahmed' => 'Ahmed · Falcon Trading', 'sara' => 'Sara · Noor Clinic', 'sara2' => 'Sara', 'old' => 'Bilal', 'ali' => 'علی'] as $key => $name) {
        $files[$key] = Client::factory()->create(['user_id' => $user->id, 'name' => $name, 'archived_at' => $key === 'old' ? now() : null]);
    }
    $files['ahmed']->contacts()->create(['name' => 'Ahmed Khan', 'phone' => '+966 50 123 4567', 'email' => 'ahmed@falcon.test']);
    $files['ahmed']->contacts()->create(['name' => 'Ahmed in Muscat', 'phone' => '+968 9912 3456']);
    $files['sara']->contacts()->create(['name' => 'Office', 'phone' => '+966 11 000 0000']);
    $files['sara2']->contacts()->create(['name' => 'Desk', 'phone' => '011 000 0000']);
    $other = Client::factory()->create(['name' => 'Omar']);
    $other->contacts()->create(['name' => 'Omar', 'phone' => '+92 300 7654321']);
    $ids = [];
    foreach (array_values($calls) as $n => $call) {
        $ids[$n] = peopleLoose($user, ['started_at' => now()->subHours($n + 1), 'caller_name' => $call[0], 'caller_number' => $call[1] ?? null])->id;
    }

    expect(People::all((int) $user->current_workspace_id, $user->id)['suggestion'])
        ->toBe($answer === null ? null : ['project_id' => $files[$answer[0]]->id, 'reason' => $answer[1], 'call_ids' => array_map(fn (int $n): string => $ids[$n], $answer[2])]);
})->with([
    'nobody is known' => [[[null], ['Somebody', '+44 20 7946 0000']], null],
    'a number, written another way' => [[['Somebody'], [null, '050 123 4567']], ['ahmed', 'number', [1]]],
    'a number before a name, and only the calls of that number' => [[['Falcon Trading'], ['X', '0501234567'], [null, '+966501234567']], ['ahmed', 'number', [1, 2]]],
    'the same end of a number in another country is somebody else' => [[[null, '+971 50 123 4567']], null],
    'the same last eight digits are somebody else' => [[[null, '+44 7801 234567'], [null, '0780 123 4567']], null],
    'a number with eight digits, with its country and without' => [[[null, '9912 3456']], ['ahmed', 'number', [0]]],
    'a name from another keyboard' => [[['علي']], ['ali', 'name', [0]]],
    'the name of a contact' => [[['ahmed  KHAN']], ['ahmed', 'name', [0]]],
    'a part of the file\'s name' => [[['Falcon Trading'], ['Ahmed']], ['ahmed', 'name', [0, 1]]],
    'the address of a guest' => [[['Ahmed@Falcon.test']], ['ahmed', 'name', [0]]],
    'a name that two files have' => [[['Sara']], null],
    'a number that two files have' => [[[null, '+966 11 000 0000']], null],
    'an archived file' => [[['Bilal']], null],
    'somebody else\'s contact' => [[['Omar', '+92 300 7654321']], null],
]);

it('changes the label, and nothing else', function () {
    ['user' => $user, 'file' => $file] = packStory();
    packDoor();
    $before = $file->fresh()->makeHidden(['kind', 'updated_at'])->toArray();
    foreach ([...Client::KINDS, null] as $kind) {
        peopleAsk($user, "/{$file->id}", 'PATCH', ['kind' => $kind, 'name' => 'Another name', 'user_id' => 1])->assertOk()->assertExactJson(['project' => ['id' => $file->id, 'name' => $file->name, 'kind' => $kind]]);
        expect($file->fresh()->kind)->toBe($kind);
    }
    $file->fresh()->update(['kind' => 'client']);
    foreach ([['kind' => 'friend'], ['kind' => ['client']], ['kind' => ''.str_repeat('x', 300)], []] as $wrong) {
        peopleAsk($user, "/{$file->id}", 'PATCH', $wrong)->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
    }
    expect($file->fresh()->kind)->toBe('client')->and($file->fresh()->makeHidden(['kind', 'updated_at'])->toArray())->toBe($before);
});

it('shows a teammate nothing of a file, also when it is shared with them', function () {
    Mail::fake();
    ['user' => $user, 'file' => $file, 'facts' => $facts] = packStory();
    packDoor();
    $mate = User::factory()->create();
    $team = Workspace::query()->findOrFail($file->workspace_id);
    app(Workspaces::class)->addMember($team, $mate);
    app(Workspaces::class)->switchTo($mate, $team);
    $mate->refresh();
    app(Teammates::class)->send($user, $file, [$mate->email], null);
    app(ShareLinks::class)->make($file, ['audience' => 'people', 'people' => [$mate->email], 'include_audio' => true, 'allow_download' => true, 'expires_at' => null], 'x');

    foreach (['', '/before', '/where'] as $page) {
        peopleAsk($mate, "/{$file->id}{$page}")->assertNotFound();
    }
    peopleAsk($mate, "/{$file->id}", 'PATCH', ['kind' => 'team'])->assertNotFound();
    $list = peopleAsk($mate)->assertOk();
    expect($list->json())->toBe(['projects' => [], 'loose' => ['count' => 0, 'calls' => []], 'suggestion' => null])
        ->and($file->fresh()->kind)->toBe('client');
});

it('says nothing of a private rule but how many there are, and that only on the page', function () {
    ['user' => $user, 'file' => $file, 'topics' => $topics] = packStory();
    packDoor();
    factsRule(['client' => $file], ['topic_id' => $topics['app']->id, 'text' => 'MARKRULE never below 9,876', 'value' => ['kind' => 'amount', 'value' => 9876, 'unit' => 'MARKUNIT']]);
    $list = (string) peopleAsk($user)->getContent();
    $page = peopleAsk($user, "/{$file->id}");
    $saved = (string) peopleAsk($user, "/{$file->id}", 'PATCH', ['kind' => 'supplier'])->getContent();

    foreach (['MARKRULE', 'MARKUNIT', '9876', '9,876', '4321', '4,321', 'No discount', '"discount"'] as $marker) {
        expect($list.$page->getContent().$saved)->not->toContain($marker);
    }
    expect($page->json('counts.rules'))->toBe(3)->and($list)->not->toContain('rule');
});

it('answers for 200 people with 20 calls each in one go, and asks the database no more often than for one', function () {
    $this->travelTo(packTime('2026-12-25 11:00:00'));
    $user = User::factory()->create();
    $all = fn (): array => People::all((int) $user->current_workspace_id, $user->id);
    $asked = function () use ($all, $user): int {
        app(SettingsRepository::class)->displayTimezone(); // Loaded once for every request, whatever it asks.
        app(PageSwitch::class)->isOn($user, (int) $user->current_workspace_id); // As are the switches.
        DB::flushQueryLog();
        DB::enableQueryLog();
        $all();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $fill = function (Client $file): void {
        $call = packCall($file, '2026-12-20 10:00:00');
        $file->contacts()->create(['name' => "Contact {$file->name}", 'phone' => '+966 50 '.mt_rand(1000000, 9999999)]);
        packDeal($call, packTopic($file, 'website', 'price', ['en' => 'Website']), 1000, 'Fine.', 5000);
        packSaid($call, packTopic($file, 'logo', 'promise', ['en' => 'Logo']), 5000, 'Next week.', ['value' => ['kind' => 'day', 'value' => 'next week', 'due' => '2026-12-27']]);
        packSaid($call, packTopic($file, 'start', 'date', ['en' => 'Start']), 9000, 'From March?', ['status' => 'offered', 'value' => ['kind' => 'date', 'value' => '1-3', 'unit' => 2027]]);
    };
    $fill(Client::factory()->create(['user_id' => $user->id, 'name' => 'Person 0']));
    foreach (range(1, 60) as $n) {
        peopleLoose($user, ['caller_name' => "Caller {$n}", 'caller_number' => '+92 300 '.(1000000 + $n)]);
    }
    $few = $asked();

    foreach (Client::factory()->count(199)->create(['user_id' => $user->id]) as $file) {
        $fill($file);
    }
    // 19 more calls for each of them, as plain rows.
    foreach (CaptureSession::query()->whereNotNull('client_id')->toBase()->get()->chunk(20) as $some) {
        $rows = [];
        foreach ($some as $call) {
            foreach (range(1, 19) as $n) {
                $rows[] = [...(array) $call, 'id' => (string) Str::ulid(), 'client_ref' => null, 'started_at' => packTime('2026-12-19 10:00:00')->subHours($n)];
            }
        }
        DB::table('capture_sessions')->insert($rows);
    }
    $list = $all();
    expect($list['projects'])->toHaveCount(200)->and(array_sum(array_column($list['projects'], 'calls')))->toBe(4000)->and(array_unique(array_column($list['projects'], 'open')))->toBe([2])
        ->and($asked())->toBe($few);
    // What the work takes on one processor, the best of five, so that other work on the computer does not count. The goal is
    // 300 ms on a computer of today; the limit leaves room for a slower one.
    $took = array_map(function () use ($all): float {
        $used = static fn (): float => array_sum(array_map(static fn (string $of): float => getrusage()["{$of}.tv_sec"] * 1e3 + getrusage()["{$of}.tv_usec"] / 1e3, ['ru_utime', 'ru_stime']));
        $from = $used();
        $all();

        return $used() - $from;
    }, range(1, 5));
    expect(min($took))->toBeLessThan(900.0);
});
