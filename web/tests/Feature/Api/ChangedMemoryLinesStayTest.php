<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Models\CallNote;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientMemoryItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\CredentialVault;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/Support/client_workspace_helpers.php';

/*
 * The notes of a call written again: what a person pinned or changed in the project's memory stays as they left it, the same
 * words are not added a second time, everything else the notes say is, and every line that nobody touched is made new.
 */
beforeEach(function () {
    Queue::fake();
    Storage::fake('recordings');
    [$this->device, $this->token] = $this->enroll();
    $this->asToken($this->token);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->client = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Acme']);
    $this->ai = fakeClientAi();
    $this->call = callAbout($this, $this->client);
});

/** A call of [$project]: what it agreed in its second line is said again 4 seconds, 10 seconds and 4 minutes later. */
function callAbout(object $test, Client $project): CaptureSession
{
    $call = clientCall($test, $project);
    $said = [0 => 'Hello', 60_000 => 'We launch in spring and the price is 5,000 riyals', 64_000 => 'Yes, in spring', 70_000 => 'Spring, and it is blue', 300_000 => 'So we start in spring'];
    $call->finalTranscript()->firstOrFail()->update(['segments' => array_map(
        fn (int $at, string $text): array => ['channel' => 2, 'speaker' => 'Client', 'start_ms' => $at, 'end_ms' => $at + 3_000, 'text' => $text], array_keys($said), $said)]);

    return $call;
}

/** What is said in the second line of the call, and in its last one. */
function callSays(object $test, string $second, string $last = 'So we start in spring'): void
{
    $transcript = $test->call->finalTranscript()->firstOrFail();
    $segments = $transcript->segments;
    [$segments[1]['text'], $segments[4]['text']] = [$second, $last];
    $transcript->update(['segments' => $segments]);
}

/**
 * The memory after notes that say [$new] at the moment of [$kept]: a line the notes wrote and a person pinned, or wrote as
 * [$before] and a person changed. The call says all of it.
 *
 * @return list<string>
 */
function besideKept(object $test, string $kept, ?string $before, string $new): array
{
    callSays($test, ($before ?? $kept).'. '.$new);
    notesSay($test, ['decisions', $before ?? $kept, 1]);
    changeMemoryLine($test, $before ?? $kept, $before === null ? ['pinned' => true] : ['text' => $kept]);
    notesSay($test, ['decisions', $new, 1]);

    return array_values(memoryWords($test->client));
}

/** The next notes of a call, each as [section, words, the line of the call it comes from], and the notes written with them. */
function notesSay(object $test, array ...$notes): void
{
    $test->ai->sections = array_fill_keys(array_keys(CallNote::SECTIONS), []);
    foreach ($notes as [$section, $text, $line]) {
        $test->ai->sections[$section][] = ['text' => $text, 'lines' => [$line], 'verify' => $section === 'to_confirm', 'kind' => 'add'];
    }
    expect(app(ClientWorkspace::class)->makeNotes($test->call)->status)->toBe('ready');
}

/** @return array<string, string> the words of every line of [$project]'s memory by its id, in the order they came */
function memoryWords(Client $project): array
{
    return ClientMemoryItem::query()->withoutGlobalScopes()->where('client_id', $project->id)->orderBy('id')->pluck('text', 'id')->all();
}

/** A person changes the line with [$words] in an app. */
function changeMemoryLine(object $test, string $words, array $change): string
{
    $id = (string) array_search($words, memoryWords($test->client), true);
    $test->patchJson("/api/clients/{$test->client->id}/memory/{$id}", $change)->assertOk();

    return $id;
}

describe('writing the notes of a call again', function () {
    it('keeps a line that a person changed or pinned, once and as it is, and makes every other one new', function (array $changes, string $words, bool $stays) {
        $say = fn () => notesSay($this, ['decisions', 'Launch in spring', 1], ['changes', 'Dark mode', 3], ['to_confirm', 'Hosting plan', 4]);
        $say();
        $first = memoryWords($this->client);
        $id = (string) array_search('Launch in spring', $first, true);
        foreach ($changes as $change) {
            $this->patchJson("/api/clients/{$this->client->id}/memory/{$id}", $change)->assertOk();
        }
        $left = ClientMemoryItem::query()->findOrFail($id)->getRawOriginal();

        foreach (['again', 'and again'] as $ignored) {
            $this->travel(1)->minutes();
            $say();
            $now = memoryWords($this->client);

            expect(array_values($now))->toEqualCanonicalizing([$words, 'Added: Dark mode', 'Hosting plan (verify)'])
                ->and(ClientMemoryItem::query()->find($id)?->getRawOriginal())->toBe($stays ? $left : null)
                ->and(array_intersect_key(array_diff_key($first, [$id => true]), $now))->toBe([]);
        }
    })->with([
        'other words' => [[['text' => 'Launch in autumn']], 'Launch in autumn', true],
        'other words, twice' => [[['text' => 'Launch in autumn'], ['text' => 'Launch in winter']], 'Launch in winter', true],
        'only a capital' => [[['text' => 'launch in spring']], 'launch in spring', true],
        'pinned' => [[['pinned' => true]], 'Launch in spring', true],
        'other words, and pinned' => [[['text' => 'Launch in autumn', 'pinned' => true]], 'Launch in autumn', true],
        'other words, pinned and unpinned' => [[['text' => 'Launch in autumn', 'pinned' => true], ['pinned' => false]], 'Launch in autumn', true],
        'pinned and unpinned' => [[['pinned' => true], ['pinned' => false]], 'Launch in spring', false],
        'the same words sent again' => [[['text' => ' Launch in spring ']], 'Launch in spring', false],
        'nothing' => [[], 'Launch in spring', false],
    ]);

    it('leaves out only a line that says the same, word for word, and adds every other one', function (array $note, ?string $added) {
        notesSay($this, ['decisions', 'Launch in spring', 1]);
        $changed = changeMemoryLine($this, 'Launch in spring', ['text' => 'Launch in autumn']);

        notesSay($this, $note);

        $now = memoryWords($this->client);
        expect(array_values($now))->toBe($added !== null ? ['Launch in autumn', $added] : ['Launch in autumn'])->and(array_key_first($now))->toBe($changed);
    })->with([
        'the words it has' => [['decisions', 'Launch in autumn', 1], null],
        'the words it has, minutes later' => [['decisions', 'Launch in autumn', 4], null],
        'the words it has, with other spaces and capitals' => [['decisions', "launch \u{00A0} in  AUTUMN", 4], null],
        'the words it had' => [['decisions', 'Launch in spring', 1], null],
        'the words it had, four seconds later' => [['decisions', 'Launch in spring', 2], null],
        'the words it had, with other spaces and capitals' => [['decisions', 'launch in  SPRING', 1], null],
        // At another moment they may be what was agreed in the end.
        'the words it had, ten seconds later' => [['decisions', 'Launch in spring', 3], 'Launch in spring'],
        'the words it had, minutes later' => [['decisions', 'Launch in spring', 4], 'Launch in spring'],
        'the words it has, as a question' => [['to_confirm', 'Launch in autumn', 1], 'Launch in autumn (verify)'],
        'the words it had, as a question' => [['to_confirm', 'Launch in spring', 1], 'Launch in spring (verify)'],
        'other words, minutes later' => [['decisions', 'The launch is in spring', 4], 'The launch is in spring'],
        'other words at its moment, of another kind' => [['changes', 'Dark mode', 1], 'Added: Dark mode'],
    ]);

    it('never leaves out what a person would miss: another word, the same number for something else, a "not"', function (string $kept, ?string $before, string $new) {
        $added = besideKept($this, $kept, $before, $new);

        // Beside a line that a person changed it has the mark, so they see which of the two to look at.
        expect($added)->toBe([$kept, $before === null ? $new : "{$new} (verify)"]);
    })->with([
        ['The price is 5,000 riyals', null, 'Ahmad pays 5,000 riyals in advance'],
        ['The price is 5,000 riyals', null, 'The price is 5,000 riyals a month'],
        ['The price is 5,000 riyals', null, 'The price is not 5,000 riyals'],
        ['The price is 5,000 riyals', null, 'A deposit of 5,000 riyals is paid back'],
        ['Ahmad pays Ali 5,000 riyals', null, 'Ali pays Ahmad 5,000 riyals'],
        ['We launch on 5 March', null, 'We stop on 5 March'],
        ['The price is 4,500 riyals', 'The price is 5,000 riyals', 'Delivery costs 5,000 riyals'],
        ['Half now, 50% on delivery', null, '50% on delivery'],
        ['Launch in autumn', 'Launch in spring', 'Launch in winter'],
        ['Ahmad pays the hosting', 'Ahmd pays the hosting', 'Ali pays the hosting'],
        ['Ahmad pays the hosting', 'Ahmd pays the hosting', 'Ahmad does not pay the hosting'],
        ['Dark mode for the shop', 'Dark mode', 'No dark mode'],
        ['The shop opens in the morning', 'The shop opens early', 'The shop closes in the morning'],
        ['Qeemat mazboot hai', 'Qeemat theek hai', 'Qeemat kamzor hai'],
        ['Payment before delivery', 'Payment on delivery', 'Payment after delivery'],
    ]);

    it('lets a point stand there in other words too: a line too many, never one too few', function (string $kept, ?string $before, string $new) {
        expect(besideKept($this, $kept, $before, $new))->toBe([$kept, $before === null ? $new : "{$new} (verify)"]);
    })->with([
        ['The price is 5,000 riyals', null, 'It costs 5,000 riyals'],
        ['The price is 5,000 riyals', null, 'Price agreed: five thousand riyals'],
        ['Launch on December 1', 'Launch on November 15', 'Launch is planned for November 15'],
        ['Launch in autumn', 'Launch in spring', 'They go live in spring'],
        ['The price is 4,500 riyals', 'The price is 5,000 riyals', 'Qeemat 5,000 riyal hai'],
    ]);

    it('adds another number beside a pinned line and beside a changed one', function (array $change, string $heard, string $note, array $left) {
        callSays($this, 'Ahmd pays 5,000 riyals');
        notesSay($this, ['decisions', 'Ahmd pays 5,000 riyals', 1]);
        changeMemoryLine($this, 'Ahmd pays 5,000 riyals', $change);

        callSays($this, $heard); // a better transcript
        notesSay($this, ['decisions', $note, 1]);

        expect(array_values(memoryWords($this->client)))->toBe($left);
    })->with([
        'pinned, and now 15,000' => [['pinned' => true], 'Ahmd pays 15,000 riyals', 'Ahmd pays 15,000 riyals', ['Ahmd pays 5,000 riyals', 'Ahmd pays 15,000 riyals']],
        'a name corrected, and now 15,000' => [['text' => 'Ahmad pays 5,000 riyals'], 'Ahmad pays 15,000 riyals', 'Ahmad pays 15,000 riyals', ['Ahmad pays 5,000 riyals', 'Ahmad pays 15,000 riyals (verify)']],
        'pinned, and only a date four seconds later' => [['pinned' => true], 'Delivery is on 5 March', 'Delivery is on 5 March', ['Ahmd pays 5,000 riyals', 'Delivery is on 5 March']],
        'a price corrected, and only a date' => [['text' => 'Ahmad pays 4,500 riyals'], 'Delivery is on 5 March', 'Delivery is on 5 March', ['Ahmad pays 4,500 riyals', 'Delivery is on 5 March (verify)']],
    ]);

    it('keeps a pinned question beside the decision it has become, and "added" beside "removed"', function () {
        notesSay($this, ['to_confirm', 'The price is 5,000 riyals', 1], ['changes', 'Dark mode', 3]);
        changeMemoryLine($this, 'The price is 5,000 riyals (verify)', ['pinned' => true]);
        changeMemoryLine($this, 'Added: Dark mode', ['pinned' => true]);

        $this->ai->sections['to_confirm'] = [];
        $this->ai->sections['decisions'][] = ['text' => 'The price is 5,000 riyals', 'lines' => [1], 'verify' => false];
        $this->ai->sections['changes'][0]['kind'] = 'remove';
        app(ClientWorkspace::class)->makeNotes($this->call);

        expect(array_values(memoryWords($this->client)))->toBe(['Added: Dark mode', 'The price is 5,000 riyals (verify)', 'The price is 5,000 riyals', 'Removed: Dark mode']);
    });

    it('marks what now stands beside a changed line at the same moment, and not what stood there before, word for word', function (array $notes, array $added) {
        notesSay($this, ['decisions', 'Launch in spring', 1], ['decisions', 'The price is 5,000 riyals', 1]);
        changeMemoryLine($this, 'Launch in spring', ['text' => 'Launch in autumn']);

        foreach (['again', 'and again'] as $ignored) { // the mark neither goes nor doubles
            notesSay($this, ...array_map(fn (string $text): array => ['decisions', $text, 1], $notes));
            expect(array_values(memoryWords($this->client)))->toBe(['Launch in autumn', ...$added]);
        }
    })->with([
        'both as they were' => [['Launch in spring', 'The price is 5,000 riyals'], ['The price is 5,000 riyals']],
        'the changed one in other words' => [['The launch is in spring', 'The price is 5,000 riyals'], ['The launch is in spring (verify)', 'The price is 5,000 riyals']],
        'both in other words' => [['Price: 5,000 riyals', 'The launch is in spring'], ['Price: 5,000 riyals (verify)', 'The launch is in spring (verify)']],
        'both in another language' => [['Hosting ka kharcha Ahmad dega', 'Bahar mein shuru karenge'], ['Hosting ka kharcha Ahmad dega (verify)', 'Bahar mein shuru karenge (verify)']],
        'a number that nobody said, marked already' => [['The launch is on 7 May'], ['The launch is on 7 May (verify)']],
        'only the untouched one' => [['The price is 5,000 riyals'], ['The price is 5,000 riyals']],
        'none' => [[], []],
    ]);

    it('marks nothing beside a pinned line, of another kind, seconds further on, or beside an old line of which nobody knows whether it was changed', function () {
        notesSay($this, ['decisions', 'Launch in spring', 1]);
        $line = changeMemoryLine($this, 'Launch in spring', ['pinned' => true]);
        notesSay($this, ['decisions', 'The launch is in spring', 1]);
        expect(array_values(memoryWords($this->client)))->toBe(['Launch in spring', 'The launch is in spring']);

        // As the update marks a line of before it.
        ClientMemoryItem::query()->whereKey($line)->update(['pinned' => false, 'edited_at' => now()]);
        notesSay($this, ['decisions', 'The launch is in spring', 1]);
        expect(array_values(memoryWords($this->client)))->toBe(['Launch in spring', 'The launch is in spring']);

        $this->patchJson("/api/clients/{$this->client->id}/memory/{$line}", ['text' => 'Launch in autumn'])->assertOk();
        notesSay($this, ['decisions', 'The launch is in spring', 3], ['changes', 'Dark mode', 1]);
        expect(array_values(memoryWords($this->client)))->toBe(['Launch in autumn', 'The launch is in spring', 'Added: Dark mode']);
    });

    it('gives the mark of a line that is left out to one that was only pinned, once, and never to a person\'s words', function (array $change, string $note, string $left) {
        callSays($this, 'The price is 5,000 riyals');
        notesSay($this, ['decisions', 'The price is 5,000 riyals', 1]);
        $id = changeMemoryLine($this, 'The price is 5,000 riyals', $change);

        callSays($this, 'The price is fine'); // now nobody has said a number: the notes mark it
        foreach (['again', 'and again'] as $ignored) {
            notesSay($this, ['decisions', $note, 1]);
            expect(memoryWords($this->client))->toBe([$id => $left]);
        }
        // The notes' mark is no change by a person.
        expect(ClientMemoryItem::query()->sole()->pinned)->toBe($change['pinned'] ?? false)->and(ClientMemoryItem::query()->sole()->edited_at !== null)->toBe(isset($change['text']));
    })->with([
        'pinned' => [['pinned' => true], 'The price is 5,000 riyals', 'The price is 5,000 riyals (verify)'],
        'changed, and the notes say the same now' => [['text' => 'The price is 4,500 riyals'], 'The price is 4,500 riyals', 'The price is 4,500 riyals'],
        'changed, and the notes say what it was' => [['text' => 'The price is 4,500 riyals'], 'The price is 5,000 riyals', 'The price is 4,500 riyals'],
        'changed and pinned' => [['text' => 'The price is 4,500 riyals', 'pinned' => true], 'The price is 4,500 riyals', 'The price is 4,500 riyals'],
    ]);

    it('does not bring back a mark that a person took away', function () {
        notesSay($this, ['to_confirm', 'Hosting plan', 4]);
        $id = changeMemoryLine($this, 'Hosting plan (verify)', ['text' => 'Hosting plan']);

        notesSay($this, ['to_confirm', 'Hosting plan', 4]);

        expect(memoryWords($this->client))->toBe([$id => 'Hosting plan']);
    });

    it('knows the words the notes gave a line after two changes, and nothing in between', function () {
        notesSay($this, ['decisions', 'Launch in spring', 1]);
        changeMemoryLine($this, 'Launch in spring', ['text' => 'Launch in autumn']);
        changeMemoryLine($this, 'Launch in autumn', ['text' => 'Launch in winter']);

        notesSay($this, ['decisions', 'Launch in spring', 1]);
        expect(array_values(memoryWords($this->client)))->toBe(['Launch in winter']);

        notesSay($this, ['decisions', 'Launch in autumn', 1]);
        expect(array_values(memoryWords($this->client)))->toBe(['Launch in winter', 'Launch in autumn (verify)']);
    });

    it('knows a line without a moment by the words it has', function () {
        notesSay($this, ['decisions', 'Hello was said', 0]);
        changeMemoryLine($this, 'Hello was said', ['text' => 'Good morning was said']);
        ClientMemoryItem::query()->update(['at_ms' => null]);

        notesSay($this, ['decisions', 'Good morning was said', 0], ['decisions', 'They greet each other', 0]);
        expect(array_values(memoryWords($this->client)))->toBe(['Good morning was said', 'They greet each other']);

        // Nobody can tell whether it is the moment of these words.
        notesSay($this, ['decisions', 'Hello was said', 0]);
        expect(array_values(memoryWords($this->client)))->toBe(['Good morning was said', 'Hello was said']);
    });

    it('takes away the second one of a pinned line that stands there twice since before', function () {
        notesSay($this, ['decisions', 'Launch in spring', 1]);
        changeMemoryLine($this, 'Launch in spring', ['pinned' => true]);
        $pinned = ClientMemoryItem::query()->sole();
        ClientMemoryItem::query()->create([...$pinned->only(['workspace_id', 'client_id', 'kind', 'text', 'happened_on', 'source_type', 'source_id', 'at_ms']), 'pinned' => false]);

        notesSay($this, ['decisions', 'Launch in spring', 1]);

        expect(memoryWords($this->client))->toBe([$pinned->id => 'Launch in spring']);
    });

    it('goes on after notes without the point, and shows the old words when they come back elsewhere', function () {
        notesSay($this, ['decisions', 'The price is 5,000 riyals', 1]);
        changeMemoryLine($this, 'The price is 5,000 riyals', ['text' => 'قیمت ۴۵۰۰ ریال ہے']);
        notesSay($this);
        notesSay($this);
        expect(array_values(memoryWords($this->client)))->toBe(['قیمت ۴۵۰۰ ریال ہے']);

        notesSay($this, ['decisions', 'The price is 5,000 riyals', 1]);
        expect(array_values(memoryWords($this->client)))->toBe(['قیمت ۴۵۰۰ ریال ہے']);

        callSays($this, 'Hello', 'The price is 5,000 riyals');
        notesSay($this, ['decisions', 'The price is 5,000 riyals', 4]);
        expect(array_values(memoryWords($this->client)))->toBe(['قیمت ۴۵۰۰ ریال ہے', 'The price is 5,000 riyals']);
    });

    it('leaves what is not of these notes: a person\'s own line, another call\'s, and the line of a report about the same call', function () {
        notesSay($this, ['decisions', 'Launch in spring', 1]);
        $line = ['workspace_id' => $this->client->workspace_id, 'client_id' => $this->client->id, 'kind' => 'decision', 'happened_on' => '2026-11-03', 'at_ms' => 60_000];
        $others = [
            ClientMemoryItem::query()->create([...$line, 'text' => 'Written by hand', 'source_type' => 'user', 'at_ms' => null]),
            ClientMemoryItem::query()->create([...$line, 'text' => 'Of another call', 'source_type' => 'call', 'source_id' => clientCall($this, $this->client)->id]),
            ClientMemoryItem::query()->create([...$line, 'text' => 'My action: Ask about the start date', 'source_type' => 'call', 'source_id' => $this->call->id, 'assist_session_id' => (string) Str::ulid()]),
        ];

        notesSay($this, ['decisions', 'The launch is in spring', 1]);

        expect(array_values(memoryWords($this->client)))->toBe([...array_column($others, 'text'), 'The launch is in spring'])
            ->and(ClientMemoryItem::query()->findMany(array_column($others, 'id')))->toHaveCount(3);
    });

    it('finds room beside many changed lines, and adds no more lines each time', function () {
        // More than the apps are shown (300) and Ask reads (200), all changed by a person, of a call a day earlier.
        $old = ['workspace_id' => $this->client->workspace_id, 'client_id' => $this->client->id, 'kind' => 'decision', 'happened_on' => $this->call->started_at->copy()->subDay()->toDateString(),
            'pinned' => false, 'source_type' => 'call', 'source_id' => (string) Str::ulid(), 'at_ms' => 60_000, 'edited_at' => now()->subDay(), 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()];
        ClientMemoryItem::query()->insert(array_map(fn (int $n): array => [...$old, 'id' => strtolower((string) Str::ulid()), 'text' => "Changed by hand {$n}"], range(1, 320)));
        notesSay($this, ['decisions', 'Launch in spring', 1], ['changes', 'Dark mode', 3], ['to_confirm', 'Hosting plan', 4]);
        changeMemoryLine($this, 'Launch in spring', ['text' => 'Launch in autumn']);

        foreach (range(1, 3) as $ignored) {
            notesSay($this, ['decisions', 'Launch in spring', 1], ['changes', 'Dark mode', 3], ['to_confirm', 'Hosting plan', 4]);
        }

        $shown = array_column($this->getJson("/api/clients/{$this->client->id}/workspace")->assertOk()->json('data.memory'), 'text');
        app(ClientWorkspace::class)->ask($this->client->fresh(), 'When is the launch?', 'en');
        $read = implode("\n", collect($this->ai->calls)->firstWhere(0, 'ask')[1]['memory']);
        expect(array_slice($shown, 0, 3))->toEqualCanonicalizing(['Launch in autumn', 'Added: Dark mode', 'Hosting plan (verify)'])
            ->and($read)->toContain('Launch in autumn')->toContain('Dark mode')->toContain('Hosting plan (verify)')
            ->and(memoryWords($this->client))->toHaveCount(323);
    });
});

describe('a changed line', function () {
    it('is one whose words a person changed: not a pinned one, and the answer stays as it was', function (array $change, bool $changed) {
        notesSay($this, ['decisions', 'Launch in spring', 1]);
        $line = ClientMemoryItem::query()->sole();
        $this->freezeSecond();

        $answer = $this->patchJson("/api/clients/{$this->client->id}/memory/{$line->id}", $change)->assertOk()->json('data');

        expect(ClientMemoryItem::query()->sole()->edited_at?->toDateTimeString())->toBe($changed ? now()->toDateTimeString() : null)
            ->and($answer)->toBe(['id' => $line->id, 'kind' => 'decision', 'text' => trim($change['text'] ?? 'Launch in spring'), 'happened_on' => $line->happened_on->toDateString(),
                'pinned' => $change['pinned'] ?? false, 'source' => ['type' => 'call', 'id' => $this->call->id, 'at_ms' => 60_000]]);
    })->with([
        'other words' => [['text' => 'Launch in autumn'], true],
        'other words, and pinned' => [['text' => 'Launch in autumn', 'pinned' => true], true],
        'pinned' => [['pinned' => true], false],
        'the same words' => [['text' => 'Launch in spring '], false],
        'nothing' => [[], false],
    ]);

    it('keeps no second copy of the words it had: only a fingerprint that nobody can read or guess', function () {
        notesSay($this, ['decisions', 'Launch in spring', 1]);
        changeMemoryLine($this, 'Launch in spring', ['text' => 'Launch in autumn']);

        $row = json_encode(ClientMemoryItem::query()->sole()->getRawOriginal(), JSON_THROW_ON_ERROR);
        expect($row)->not->toContain('spring');
        foreach (['Launch in spring', 'launch in spring'] as $words) {
            foreach (['md5', 'sha1', 'sha256'] as $plain) {
                expect($row)->not->toContain(hash($plain, $words));
            }
        }
    });

    it('is the person\'s own: nobody of their team changes it, and the notes of a teammate\'s call leave it alone', function () {
        $mate = User::factory()->create();
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($this->client->workspace_id), $mate, WorkspaceRole::Admin);
        app(Workspaces::class)->switchTo($mate, Workspace::query()->findOrFail($this->client->workspace_id));
        notesSay($this, ['decisions', 'Launch in spring', 1]);
        $line = ClientMemoryItem::query()->sole();

        $theirs = Fx::device($mate->fresh(), ['workspace_id' => $this->client->workspace_id]);
        $this->asToken(Fx::token($theirs))->patchJson("/api/clients/{$this->client->id}/memory/{$line->id}", ['text' => 'Launch in autumn'])->assertNotFound();
        expect($line->fresh()->getRawOriginal())->toBe($line->getRawOriginal());

        // Filed in this project before every person had their own (v1.5): a line of the teammate's call, at the same moment.
        $call = Fx::session($mate->fresh(), $theirs, ['client_id' => $this->client->id]);
        $old = ClientMemoryItem::query()->withoutGlobalScopes()->create([...$line->only(['workspace_id', 'client_id', 'kind', 'happened_on', 'source_type', 'at_ms']), 'text' => 'Of a teammate', 'source_id' => $call->id])->fresh();
        $this->asToken($this->token);
        changeMemoryLine($this, 'Launch in spring', ['text' => 'Launch in autumn']);
        $this->patchJson("/api/clients/{$this->client->id}/memory/{$old->id}", ['text' => 'Launch in winter'])->assertNotFound()->assertJsonPath('code', 'memory_not_found');
        notesSay($this, ['decisions', 'Launch in spring', 1]);

        expect(array_values(memoryWords($this->client)))->toBe(['Launch in autumn', 'Of a teammate'])
            ->and($old->fresh()->getRawOriginal())->toBe($old->getRawOriginal());
    });
});
