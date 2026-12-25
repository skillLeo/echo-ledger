<?php

declare(strict_types=1);

use App\Models\ClientFact;
use App\Services\Madad\FactProof;
use App\Services\Madad\ProjectFacts;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Support/fact_world.php';

/*
| Where a fact was said or written, in the shape a card shows (docs/MADAD_CONTRACT.md, 6.1). No proof, no card: a proof
| that cannot be shown whole is none.
*/

/** @return list<array<string, mixed>> the proof of [$fact], from the door */
function proofOf(array $w, ClientFact $fact): array
{
    $facts = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id)->facts();

    return collect($facts)->firstWhere('id', $fact->id)['proof'];
}

it('shows both lines of a yes in a call, each with its minute, in the time zone of the person', function () {
    $w = factsWorld();
    $w['user']->forceFill(['timezone' => 'Asia/Karachi'])->save();
    $w['session']->update(['started_at' => '2026-12-01 10:00:00']);
    $fact = factsFact($w, ['start_ms' => 61_000, 'end_ms' => 63_500, 'happened_at' => '2026-12-01 10:01:01',
        'answer' => ['segment_index' => 1, 'said_by' => 'them', 'start_ms' => 65_000, 'end_ms' => 66_000, 'quote' => 'Yes, agreed']]);
    $line = ['kind' => 'call', 'recording_id' => $w['session']->id];

    expect(proofOf($w, $fact))->toBe([
        [...$line, 'start_ms' => 61_000, 'end_ms' => 63_500, 'said_by' => 'me', 'quote' => 'five thousand riyals', 'quote_lang' => 'en', 'at' => '2026-12-01T15:01:01+05:00', 'playable' => false],
        [...$line, 'start_ms' => 65_000, 'end_ms' => 66_000, 'said_by' => 'them', 'quote' => 'Yes, agreed', 'quote_lang' => 'en', 'at' => '2026-12-01T15:01:05+05:00', 'playable' => false],
    ]);
});

it('says that it can be played only while the sound is there', function (array $recording, array $session, bool $playable) {
    $w = factsWorld();
    $w['session']->recordings()->create(['role' => 'primary', 'mime' => 'audio/ogg', 'channels' => 2, 'declared_size_bytes' => 10, 'sha256' => str_repeat('a', 64), 'chunk_size_bytes' => 10,
        'total_chunks' => 1, 'received_chunks' => [0], 'upload_status' => 'ready', 'stored_path' => 'x', ...$recording]);
    $w['session']->forceFill($session)->save();

    expect(array_column(proofOf($w, factsFact($w)), 'playable'))->each->toBe($playable);
})->with([
    'there' => [[], [], true],
    'still being sent' => [['upload_status' => 'uploading', 'stored_path' => null], [], false],
    'the sound was deleted, the words kept' => [[], ['audio_deleted_at' => '2026-12-20 10:00:00'], false],
]);

it('shows a document with its name and page, a value the person typed as their own word, and a web page not yet', function () {
    $w = factsWorld();
    $w['user']->forceFill(['timezone' => 'Asia/Riyadh'])->save();
    $noCall = ['capture_session_id' => null, 'transcript_id' => null, 'start_ms' => null, 'end_ms' => null, 'said_by' => null, 'answer' => null];
    $written = factsDocumentFact($w, ['happened_at' => '2026-12-01 09:00:00', 'page' => 2]);
    $typed = factsFact($w, ['source_type' => 'user', 'made_by' => 'user', 'quote' => 'The website is 5,000.', 'happened_at' => null, 'confirmed_at' => '2026-12-02 09:00:00', ...$noCall]);
    $web = factsFact($w, ['source_type' => 'web', 'source_url' => 'https://example.test/vat', 'status' => 'said', ...$noCall]);

    expect(proofOf($w, $written))->toBe([['kind' => 'document', 'file_id' => $w['file']->id, 'name' => 'Quotation.pdf', 'page' => 2, 'quote' => 'Website 5,000 SAR', 'quote_lang' => 'en', 'at' => '2026-12-01T12:00:00+03:00']])
        ->and(proofOf($w, $typed))->toBe([['kind' => 'user', 'text' => 'The website is 5,000.', 'at' => '2026-12-02T12:00:00+03:00']])
        ->and(proofOf($w, $web))->toBe([]);
});

it('never says who spoke when nobody knows it: only what the person said is right is left', function () {
    $w = factsWorld();
    $unknown = ['said_by' => null, 'speaker' => 'Speaker'];
    $said = factsFact($w, ['status' => 'said', 'answer' => null, ...$unknown]);
    $right = factsFact($w, ['status' => 'said', 'answer' => null, 'verdict' => 'right', 'confirmed_at' => '2026-12-02 09:00:00', ...$unknown]);

    expect(proofOf($w, $said))->toBe([])
        ->and(proofOf($w, $right))->toHaveCount(1)
        ->and(proofOf($w, $right)[0])->toMatchArray(['kind' => 'user', 'text' => 'five thousand riyals'])->not->toHaveKey('said_by')->not->toHaveKey('recording_id');
});

it('asks the database once for all of them', function () {
    expect(FactProof::WITH)->toBe(['captureSession.primaryRecording', 'clientFile:id,name']);
    $w = factsWorld();
    $count = function () use ($w): int {
        $asked = 0;
        // The settings are read once for all, not for a fact.
        DB::listen(function (QueryExecuted $query) use (&$asked): void {
            $asked += str_contains($query->sql, 'settings') ? 0 : 1;
        });
        ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id)->facts();

        return $asked;
    };
    factsFact($w);
    factsDocumentFact($w);
    $two = $count();
    foreach (range(1, 20) as $n) {
        factsFact($w, ['start_ms' => $n * 1000, 'end_ms' => $n * 1000 + 500]);
    }

    expect($count())->toBe($two);
});
