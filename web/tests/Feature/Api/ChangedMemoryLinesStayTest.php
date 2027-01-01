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
 * The notes of a call written again: what a person pinned or changed in the project's memory stays as they left it, the
 * point it stands for is not added a second time, and every line that nobody touched is made new.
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

    it('adds a point again only when the changed line does not stand for it', function (array $note, ?string $added) {
        notesSay($this, ['decisions', 'Launch in spring', 1]);
        $changed = changeMemoryLine($this, 'Launch in spring', ['text' => 'Launch in autumn']);

        notesSay($this, $note);

        $now = memoryWords($this->client);
        expect(array_values($now))->toBe($added !== null ? ['Launch in autumn', $added] : ['Launch in autumn'])->and(array_key_first($now))->toBe($changed);
    })->with([
        'the same moment in other words' => [['decisions', 'They go live when it gets warm', 1], null],
        'four seconds later' => [['decisions', 'They go live when it gets warm', 2], null],
        'ten seconds later' => [['decisions', 'They go live when it gets warm', 3], 'They go live when it gets warm'],
        'another moment, with the words it has' => [['decisions', 'Launch in autumn', 4], null],
        'another moment, with the words it had' => [['decisions', 'Launch in spring', 4], null],
        'another moment, with other spaces and capitals' => [['decisions', "launch \u{00A0} in  SPRING", 4], null],
        'another moment, as a point to check' => [['to_confirm', 'Launch in spring', 4], null],
        'another moment in other words' => [['decisions', 'They go live when it gets warm', 4], 'They go live when it gets warm'],
        'the same moment, of another kind' => [['to_confirm', 'Who pays the launch', 1], 'Who pays the launch (verify)'],
    ]);

    it('leaves the person\'s price where the notes say another one, and merges nothing', function (string $price) {
        notesSay($this, ['decisions', 'The price is 5,000 riyals', 1]);
        changeMemoryLine($this, 'The price is 5,000 riyals', ['text' => 'The price is 4,500 riyals']);

        notesSay($this, ['decisions', $price, 1]);

        expect(array_values(memoryWords($this->client)))->toBe(['The price is 4,500 riyals']);
    })->with(['The price is 5,000 riyals', 'It costs 5,000 riyals']);

    it('leaves out only what the changed line stands for when one sentence of the call has two points', function (array $notes, array $added) {
        notesSay($this, ['decisions', 'Launch in spring', 1], ['decisions', 'The price is 5,000 riyals', 1]);
        changeMemoryLine($this, 'Launch in spring', ['text' => 'Launch in autumn']);

        notesSay($this, ...array_map(fn (string $text): array => ['decisions', $text, 1], $notes));

        expect(array_values(memoryWords($this->client)))->toBe(['Launch in autumn', ...$added]);
    })->with([
        'both again' => [['Launch in spring', 'The price is 5,000 riyals'], ['The price is 5,000 riyals']],
        'both in other words' => [['The launch is in spring', 'Price: 5,000 riyals'], ['Price: 5,000 riyals']],
        'both in other words, the other way round' => [['Price: 5,000 riyals', 'The launch is in spring'], ['Price: 5,000 riyals']],
        'only the untouched one' => [['The price is 5,000 riyals'], ['The price is 5,000 riyals']],
        'only the untouched one, in other words' => [['Price: 5,000 riyals'], ['Price: 5,000 riyals']],
        'only the changed one, in other words' => [['The launch is in spring'], []],
        'a third point' => [['The launch is in spring', 'Price: 5,000 riyals', 'Blue is the colour'], ['Price: 5,000 riyals', 'Blue is the colour']],
        'a third point, and the changed one as it was' => [['Launch in spring', 'Price: 5,000 riyals', 'Blue is the colour'], ['Price: 5,000 riyals', 'Blue is the colour']],
        // Nobody can tell whose place it takes: it stands there rather than nowhere.
        'one that is like neither' => [['Somebody pays for it'], ['Somebody pays for it']],
        'none' => [[], []],
    ]);

    it('tells two points seconds apart by what is nearer, and two that a person touched each stand for their own', function (array $second, array $notes, array $left) {
        notesSay($this, ['decisions', 'Launch in spring', 1], ['decisions', 'Blue is the colour', 2]);
        changeMemoryLine($this, 'Launch in spring', ['text' => 'Launch in autumn']);
        $second === [] ?: changeMemoryLine($this, 'Blue is the colour', $second);

        notesSay($this, ...array_map(fn (array $note): array => ['decisions', ...$note], $notes));

        expect(array_values(memoryWords($this->client)))->toBe($left);
    })->with([
        'nearer to the changed one' => [[], [['They go live when it gets warm', 1]], ['Launch in autumn']],
        'nearer to the untouched one' => [[], [['They like it dark', 2]], ['Launch in autumn', 'They like it dark']],
        'the untouched one, now at the moment of the other' => [[], [['Blue is the colour', 1]], ['Launch in autumn', 'Blue is the colour']],
        'the untouched one, now minutes later' => [[], [['They go live when it gets warm', 1], ['Blue is the colour', 4]], ['Launch in autumn', 'Blue is the colour']],
        'both touched' => [['pinned' => true], [['They like it dark', 2], ['They go live when it gets warm', 1]], ['Launch in autumn', 'Blue is the colour']],
        'both touched, and a new point' => [['pinned' => true], [['They like it dark', 2], ['They go live when it gets warm', 1], ['Somebody pays for it', 1]], ['Launch in autumn', 'Blue is the colour', 'Somebody pays for it']],
    ]);

    it('knows an untouched line by its words when the notes now name the moment of the changed one', function () {
        notesSay($this, ['decisions', 'Launch in spring', 1], ['decisions', 'Blue is the colour', 4]);
        changeMemoryLine($this, 'Launch in spring', ['text' => 'Launch in autumn']);

        notesSay($this, ['decisions', 'Blue is the colour', 1]);

        expect(array_values(memoryWords($this->client)))->toBe(['Launch in autumn', 'Blue is the colour']);
    });

    it('knows the words the notes gave a line after two changes, and a point that is now a question too', function () {
        notesSay($this, ['decisions', 'Launch in spring', 1]);
        changeMemoryLine($this, 'Launch in spring', ['text' => 'Launch in autumn']);
        changeMemoryLine($this, 'Launch in autumn', ['text' => 'Launch in winter']);

        notesSay($this, ['decisions', 'Launch in spring', 4]);
        expect(array_values(memoryWords($this->client)))->toBe(['Launch in winter']);

        // The question has the line's old words, the decision its moment.
        notesSay($this, ['to_confirm', 'Launch in spring', 1], ['decisions', 'They go live when it gets warm', 1]);
        expect(array_values(memoryWords($this->client)))->toBe(['Launch in winter']);
    });

    it('takes a line without a moment for the same point only by its words', function () {
        notesSay($this, ['decisions', 'Hello was said', 0]);
        changeMemoryLine($this, 'Hello was said', ['pinned' => true]);
        ClientMemoryItem::query()->update(['at_ms' => null]);

        notesSay($this, ['decisions', 'They greet each other', 0]);
        expect(array_values(memoryWords($this->client)))->toBe(['Hello was said', 'They greet each other']);

        notesSay($this, ['decisions', 'Hello was said', 0]);
        expect(array_values(memoryWords($this->client)))->toBe(['Hello was said']);
    });

    it('takes away the second one of a pinned line that stands there twice since before', function () {
        notesSay($this, ['decisions', 'Launch in spring', 1]);
        changeMemoryLine($this, 'Launch in spring', ['pinned' => true]);
        $pinned = ClientMemoryItem::query()->sole();
        ClientMemoryItem::query()->create([...$pinned->only(['workspace_id', 'client_id', 'kind', 'text', 'happened_on', 'source_type', 'source_id', 'at_ms']), 'pinned' => false]);

        notesSay($this, ['decisions', 'The launch is in spring', 1]);

        expect(memoryWords($this->client))->toBe([$pinned->id => 'Launch in spring']);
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
