<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFactSource;
use App\Models\Transcript;
use App\Services\Madad\ProjectFacts;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Support/fact_world.php';

/*
| Which calls and papers of a file were read for facts (App\Services\Madad\ProjectFacts::takeToRead and wasRead). Reading one
| costs money and what comes of it is saved, so of two jobs one gets it, and a job that was overtaken saves nothing.
*/

const READ_WITH = ['text_hash' => 'h1', 'reader' => 'kf-1', 'prompt' => 'p-1'];

/** @return array<string, mixed> the call of [$w] and its words, as a job names them */
function readCall(array $w): array
{
    return ['source_type' => 'call', 'capture_session_id' => $w['session']->id, 'transcript_id' => $w['transcript']->id, 'happened_at' => now()->subDay()];
}

/** @return list<string> state and tries of every row there is, whoever it belongs to */
function readRows(): array
{
    return ClientFactSource::query()->withoutGlobalScopes()->orderBy('created_at')->orderBy('id')->get()->map(fn (ClientFactSource $row): string => "{$row->state} {$row->tries}")->all();
}

function readDoor(Client $file): ProjectFacts
{
    return ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id);
}

/** The call of [$w] is written down again: its old words are put aside. */
function readNewWords(array $w): Transcript
{
    Transcript::query()->whereKey($w['transcript']->id)->update(['kind' => 'previous']);

    return factsTranscript($w['session']);
}

it('gives a call to one of two jobs, and never again once these words were read', function () {
    $w = factsWorld();
    $door = readDoor($w['client']);
    expect($door->reading())->toMatchArray(['done' => 0, 'of' => 1]);

    $first = $door->takeToRead(readCall($w), READ_WITH);
    expect($first)->toMatchArray(['text_hash' => 'h1', 'try' => 1, 'my_speaker' => null])
        ->and($door->takeToRead(readCall($w), READ_WITH))->toBeNull()
        ->and($door->reading())->toMatchArray(['done' => 0, 'of' => 1]);

    expect($door->wasRead($first, 'read', ['kept' => 3, 'dropped' => ['quote' => 2]]))->toBeTrue()
        ->and($door->takeToRead(readCall($w), READ_WITH))->toBeNull()
        ->and($door->reading())->toBe(['done' => 1, 'of' => 1, 'unread' => null]);
    $row = ClientFactSource::query()->sole();
    expect($row->only(['state', 'reason', 'kept', 'dropped', 'reader', 'prompt']))->toBe(['state' => 'read', 'reason' => null, 'kept' => 3, 'dropped' => ['quote' => 2], 'reader' => 'kf-1', 'prompt' => 'p-1'])
        ->and($row->read_at)->not->toBeNull()
        // Said once: the same answer a second time changes nothing.
        ->and($door->wasRead($first, 'failed'))->toBeFalse()->and(readRows())->toBe(['read 1']);

    // A better reader or another question reads it once more.
    expect($door->takeToRead(readCall($w), [...READ_WITH, 'prompt' => 'p-2']))->toMatchArray(['try' => 1])->and(readRows())->toBe(['reading 1']);
});

it('gives it again after a failure, and when the job never came back', function () {
    $w = factsWorld();
    $door = readDoor($w['client']);
    $first = $door->takeToRead(readCall($w), READ_WITH);
    expect($door->wasRead($first, 'failed', ['reason' => 'refused']))->toBeTrue()->and($door->reading())->toMatchArray(['done' => 0, 'of' => 1]);

    $second = $door->takeToRead(readCall($w), READ_WITH);
    expect($second)->toMatchArray(['id' => $first['id'], 'try' => 2]);
    $this->travel(29)->minutes();
    expect($door->takeToRead(readCall($w), READ_WITH))->toBeNull();
    $this->travel(2)->minutes();
    $third = $door->takeToRead(readCall($w), READ_WITH);
    expect($third)->toMatchArray(['try' => 3]);

    // The second one comes back late: what it found is not saved, the third one's is.
    expect($door->wasRead($second, 'read', ['kept' => 9]))->toBeFalse()->and($door->wasRead($third, 'waiting', ['reason' => 'busy']))->toBeTrue()
        ->and($door->takeToRead(readCall($w), READ_WITH))->toMatchArray(['try' => 4]);
});

it('takes new words at once, and saves nothing of the old ones', function () {
    $w = factsWorld();
    $door = readDoor($w['client']);
    $old = $door->takeToRead(readCall($w), READ_WITH);
    $words = readNewWords($w);
    expect($door->wasRead($old, 'read'))->toBeFalse();

    $new = $door->takeToRead([...readCall($w), 'transcript_id' => $words->id], [...READ_WITH, 'text_hash' => 'h2']);
    expect($new)->toMatchArray(['id' => $old['id'], 'text_hash' => 'h2', 'try' => 1])
        ->and($door->wasRead($old, 'read'))->toBeFalse()
        ->and($door->wasRead($new, 'read'))->toBeTrue()
        ->and($door->reading())->toMatchArray(['done' => 1, 'of' => 1]);

    // A line was edited: the same transcript with other words.
    expect($door->takeToRead([...readCall($w), 'transcript_id' => $words->id], [...READ_WITH, 'text_hash' => 'h3']))->toMatchArray(['try' => 1]);
});

it('reads a call in the file it was moved to, and has one row for it', function () {
    $w = factsWorld();
    $there = Client::factory()->create(['user_id' => $w['user']->id, 'workspace_id' => $w['client']->workspace_id]);
    [$here, $new] = [readDoor($w['client']), readDoor($there)];
    $taken = $here->takeToRead(readCall($w), READ_WITH);
    $w['session']->update(['client_id' => $there->id]);

    expect($here->wasRead($taken, 'read'))->toBeFalse()
        ->and($here->takeToRead(readCall($w), READ_WITH))->toBeNull();
    $again = $new->takeToRead(readCall($w), READ_WITH);
    expect($again)->toMatchArray(['try' => 1])->and($new->wasRead($again, 'read'))->toBeTrue()
        ->and(readRows())->toBe(['read 1'])
        ->and($new->reading())->toMatchArray(['done' => 1, 'of' => 1])->and($here->reading())->toMatchArray(['done' => 0, 'of' => 0]);
});

it('gives nothing that is not in the file, and writes nothing about it', function (Closure $source) {
    $w = factsWorld();
    $before = DB::table('client_fact_sources')->get()->toArray();

    expect(readDoor($w['client'])->takeToRead($source($w), READ_WITH))->toBeNull()
        ->and(DB::table('client_fact_sources')->get()->toArray())->toEqual($before);
})->with([
    'a call in Trash' => [function (array $w): array {
        $w['session']->delete();

        return readCall($w);
    }],
    'words that were put aside' => [function (array $w): array {
        readNewWords($w);

        return readCall($w);
    }],
    'the words of another call' => [fn (array $w): array => [...readCall($w), 'transcript_id' => factsTranscript(CaptureSession::factory()->create(['user_id' => $w['user']->id, 'client_id' => $w['client']->id]))->id]],
    'a call of another file of the same person' => [fn (array $w): array => readCall(factsWorld($w['user']))],
    'a call of somebody else' => [fn (array $w): array => readCall(factsWorld())],
    'a paper of somebody else' => [fn (array $w): array => ['source_type' => 'document', 'client_file_id' => factsWorld()['file']->id]],
]);

it('reads a paper once, and only what has a name can be read', function () {
    $w = factsWorld();
    $door = readDoor($w['client']);
    $paper = ['source_type' => 'document', 'client_file_id' => $w['file']->id, 'happened_at' => now()->subDays(3)];
    $taken = $door->takeToRead($paper, READ_WITH);
    expect($taken)->not->toBeNull()->and($door->takeToRead($paper, READ_WITH))->toBeNull()
        ->and($door->wasRead($taken, 'skipped', ['reason' => 'no_text']))->toBeTrue()->and($door->takeToRead($paper, READ_WITH))->toBeNull()
        ->and(ClientFactSource::query()->sole()->only(['source_type', 'state', 'reason', 'read_at']))->toBe(['source_type' => 'document', 'state' => 'skipped', 'reason' => 'no_text', 'read_at' => null]);

    expect(fn () => $door->takeToRead(['source_type' => 'call'], READ_WITH))->toThrow(LogicException::class)
        ->and(fn () => $door->wasRead([...$door->takeToRead($paper, [...READ_WITH, 'text_hash' => 'h2'])], 'done'))->toThrow(LogicException::class);
});
