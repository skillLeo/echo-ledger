<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\ClientFactSource;
use App\Models\UnsavedCall;
use App\Services\InterfaceFlags;
use App\Services\UnsavedCalls;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/after_world.php';

/*
| The page after a call (docs/MADAD_API.md, MM-04a): what was promised in it, what is still open, and at most five things
| that were learned, each with its proof. A yes in the call waits for the person: nothing here calls it a deal.
*/

uses(ApiClient::class);

/** @return list<string> the topics of [$part], in the order of the page */
function afterTopics(array $story, string $part, ?string $call = null): array
{
    return array_map(fn (array $entry): string => $entry['topic']['id'] ?? '-', afterAsk($story, $call)->assertOk()->json($part));
}

it('shows the promises of the call, what is still open, and what was learned, each with where it was said', function () {
    $story = afterStory();
    $heard = $story['heard'];
    $line = fn (int $ms, string $by, string $quote, string $at): array => ['kind' => 'call', 'recording_id' => $story['after']->id, 'start_ms' => $ms, 'end_ms' => $ms + 3000,
        'said_by' => $by, 'quote' => $quote, 'quote_lang' => 'en', 'at' => $at, 'playable' => true];
    $topic = fn (string $slug, string $kind, string $name): array => ['id' => $slug, 'kind' => $kind, 'names' => ['en' => $name]];

    $page = afterAsk($story)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    expect($page->json('kept'))->toBeTrue()
        ->and($page->json('state'))->toBe('ready')
        ->and($page->json('file'))->toBe(['id' => $story['file']->id, 'name' => 'James · Harbor Foods', 'kind' => 'client'])
        ->and($page->json('steps'))->toEqual([
            ['what' => 'promise', 'id' => $heard['contract']->id, 'topic' => $topic('contract', 'promise', 'Contract'), 'by' => 'me', 'due' => '2026-12-28', 'late' => false, 'checked' => false, 'times' => 1,
                'proof' => [$line(240_000, 'me', 'I will send the contract on Monday.', '2026-12-25T10:04:00+03:00')]],
            ['what' => 'promise', 'id' => $heard['photos']->id, 'topic' => $topic('photos', 'promise', 'Photos'), 'by' => 'them', 'late' => false, 'checked' => false, 'times' => 1,
                'proof' => [$line(300_000, 'them', 'The photos, soon.', '2026-12-25T10:05:00+03:00')]],
        ])
        ->and($page->json('learned'))->toEqual([
            ['id' => $heard['website']->id, 'topic' => ['id' => 'website', 'kind' => 'price', 'names' => ['en' => 'Website', 'ar' => 'الموقع', 'ur' => 'ویب سائٹ']], 'kind' => 'price', 'by' => 'me',
                'value' => ['kind' => 'amount', 'value' => 6000, 'unit' => 'SAR'], 'status' => 'accepted', 'yes_by' => 'them', 'at' => '2026-12-25T10:02:00+03:00', 'checked' => false,
                'proof' => [$line(120_000, 'me', 'Then the website for six thousand.', '2026-12-25T10:02:00+03:00'),
                    ['end_ms' => 125_500] + $line(124_000, 'them', 'Yes, fine.', '2026-12-25T10:02:04+03:00')]],
            ['id' => $heard['pages']->id, 'topic' => $topic('pages', 'quantity', 'Pages'), 'kind' => 'quantity', 'by' => 'them', 'value' => ['kind' => 'number', 'value' => 12], 'status' => 'said',
                'at' => '2026-12-25T10:01:00+03:00', 'checked' => false, 'proof' => [$line(60_000, 'them', 'Twelve pages in all.', '2026-12-25T10:01:00+03:00')]],
            ['id' => $heard['contact']->id, 'topic' => $topic('contact', 'person', 'Contact'), 'kind' => 'person', 'by' => 'them', 'status' => 'said',
                'at' => '2026-12-25T10:03:00+03:00', 'checked' => false, 'proof' => [$line(180_000, 'them', 'Sara signs for us.', '2026-12-25T10:03:00+03:00')]],
        ])
        // From before this call: the logo they promised twice, and our offer nobody answered.
        ->and(array_map(fn (array $open): array => [$open['what'], $open['id']], $page->json('open')))->toBe([['promise', $story['facts']['logo']->id], ['offer', $story['facts']['payment']->id]]);
});

it('says who said the yes, so the page never says that they agreed when we did', function () {
    $story = afterStory();
    packDeal($story['after'], $story['topics']['app'], 400_000, 'We can pay two thousand for the app.', 2000, ['status' => 'accepted', 'closed_by' => null, 'verdict' => null, 'confirmed_at' => null]);

    expect(array_map(fn (array $entry): array => [$entry['topic']['id'], $entry['by'], $entry['status'], $entry['yes_by'] ?? null], array_slice(afterAsk($story)->json('learned'), 0, 2)))
        ->toBe([['mobile-app', 'them', 'accepted', 'me'], ['website', 'me', 'accepted', 'them']]);
});

it('says "about" where the value was said so, and nothing where it was not', function () {
    $story = afterStory();
    packSaid($story['after'], packTopic($story['file'], 'hosting', 'price', ['en' => 'Hosting']), 400_000, 'Hosting is about nine hundred.',
        ['value' => ['kind' => 'amount', 'value' => 900, 'unit' => 'SAR', 'soft' => true]]);
    $learned = afterAsk($story)->assertOk()->json('learned');
    $of = array_combine(array_map(fn (array $entry): string => $entry['topic']['id'], $learned), $learned);

    expect($of['hosting'])->toMatchArray(['value' => ['kind' => 'amount', 'value' => 900, 'unit' => 'SAR'], 'soft' => true])
        ->and($of['website'])->not->toHaveKey('soft');
});

it('shows five things at most, one for each topic, with what waits for an answer first', function () {
    $story = afterStory();
    ['file' => $file, 'after' => $call] = $story;
    foreach (range(1, 4) as $n) {
        packSaid($call, packTopic($file, "extra-{$n}", 'quantity', ['en' => "Extra {$n}"]), 400_000 + $n, "Extra {$n}.", ['value' => ['kind' => 'number', 'value' => $n]]);
    }
    // Said again later in the call, and an offer: neither takes a place of its own.
    packSaid($call, $story['topics']['website'], 500_000, 'Six thousand and one hundred, hm.', ['value' => ['kind' => 'amount', 'value' => 6100, 'unit' => 'SAR']]);
    packSaid($call, $story['topics']['app'], 510_000, 'Two thousand for the app?', ['status' => 'offered', 'value' => ['kind' => 'amount', 'value' => 2000, 'unit' => 'SAR']]);

    expect(afterTopics($story, 'learned'))->toBe(['website', 'extra-4', 'extra-3', 'extra-2', 'extra-1'])
        ->and(afterAsk($story)->json('learned.0.value.value'))->toBe(6000);
});

it('keeps every card at its place with its answer, and shows a correction beside what was heard', function () {
    $story = afterStory();
    $before = afterTopics($story, 'learned');
    factAnswer($story, $story['heard']['website']->id, ['answer' => 'fix', 'text' => '5,800'])->assertOk();
    factAnswer($story, $story['heard']['pages']->id, ['answer' => 'not_important'])->assertOk();
    factAnswer($story, $story['heard']['contact']->id, ['answer' => 'right'])->assertOk();

    $learned = afterAsk($story)->json('learned');
    expect(array_map(fn (array $entry): string => $entry['topic']['id'], $learned))->toBe($before)
        ->and(array_column($learned, 'answer'))->toBe(['fixed', 'not_important', 'right'])
        ->and($learned[0]['value']['value'])->toBe(6000)
        ->and($learned[0]['now'])->toMatchArray(['value' => ['kind' => 'amount', 'value' => 5800, 'unit' => 'SAR'], 'status' => 'agreed'])
        ->and($learned[1])->not->toHaveKey('now');
});

it('leaves a kept promise and one that is not important out of the next steps', function () {
    $story = afterStory();
    $story['heard']['photos']->update(['outcome' => 'kept', 'outcome_at' => now()]);
    factAnswer($story, $story['heard']['contract']->id, ['answer' => 'not_important'])->assertOk();

    expect(afterTopics($story, 'steps'))->toBe([]);
});

it('says whether more may still come', function (Closure $state, string $expected, int $learned) {
    $story = afterStory();
    $state($story['after'], $story['after']->finalTranscript);

    $page = afterAsk($story)->assertOk();
    expect($page->json('state'))->toBe($expected)->and($page->json('learned'))->toHaveCount($learned);
})->with([
    'the facts are read' => [fn () => null, 'ready', 3],
    'they are being read: what is there already is shown' => [fn (CaptureSession $call) => ClientFactSource::query()->where('capture_session_id', $call->id)->update(['state' => 'reading']), 'reading', 3],
    'they wait to be read' => [fn (CaptureSession $call) => ClientFactSource::query()->where('capture_session_id', $call->id)->update(['state' => 'waiting']), 'reading', 3],
    'they could not be read' => [fn (CaptureSession $call) => ClientFactSource::query()->where('capture_session_id', $call->id)->update(['state' => 'failed']), 'ready', 3],
    'nobody began, and the words are new' => [fn (CaptureSession $call, $words) => [ClientFactSource::query()->where('capture_session_id', $call->id)->delete(), $words->update(['completed_at' => now()->subMinute()])], 'reading', 3],
    'nobody began, and the words are old' => [fn (CaptureSession $call, $words) => [ClientFactSource::query()->where('capture_session_id', $call->id)->delete(), $words->update(['completed_at' => now()->subHour()])], 'ready', 3],
    'the sound is still on its way' => [fn (CaptureSession $call) => $call->update(['status' => SessionStatus::Uploading]), 'reading', 3],
    'its words are being written' => [fn (CaptureSession $call, $words) => [$call->update(['status' => SessionStatus::Processing]), $words->update(['status' => TranscriptStatus::Processing])], 'reading', 3],
    'no words could be written' => [fn (CaptureSession $call, $words) => [$call->update(['status' => SessionStatus::Failed]), $words->update(['status' => TranscriptStatus::Failed])], 'ready', 3],
]);

it('shows nothing whose line was edited since, and nothing of a recording that is gone', function () {
    $story = afterStory();
    $story['heard']['website']->update(['proof_state' => 'waiting']);
    expect(afterTopics($story, 'learned'))->toBe(['pages', 'contact'])
        ->and((string) afterAsk($story)->getContent())->not->toContain('six thousand');

    // The first call goes into Trash: the promise about the logo was made in the third one too, and stays with that proof.
    $story['calls']['first']->delete();
    expect(afterAsk($story)->json('open.0.times'))->toBe(1);

    $story['after']->delete();
    afterAsk($story)->assertNotFound();
});

it('answers for a call in no file, and for one in a file of somebody else, without a word of any project', function () {
    $story = afterStory();
    $loose = CaptureSession::factory()->create(['user_id' => $story['user']->id, 'workspace_id' => $story['file']->workspace_id, 'status' => SessionStatus::Completed]);
    $none = ['kept' => true, 'state' => 'ready', 'file' => null, 'steps' => [], 'open' => [], 'learned' => []];
    factsTranscript($loose);
    afterAsk($story, $loose->id)->assertOk()->assertExactJson($none);

    $theirs = packStory()['file'];
    $loose->forceFill(['client_id' => $theirs->id])->saveQuietly();
    afterAsk($story, $loose->id)->assertOk()->assertExactJson($none);
});

it('says of a call that was only read that nothing was kept, while it runs and after it', function () {
    $story = afterStory();
    app(InterfaceFlags::class)->set(UnsavedCalls::FLAG, true, 0, [], [], 'everyone');
    $app = $this->api(Fx::token(Fx::device($story['user'])));
    $nothing = ['kept' => false, 'reason' => 'keep_nothing', 'state' => 'ready', 'file' => null, 'steps' => [], 'open' => [], 'learned' => []];
    $id = $app->postJson('/api/sessions', ['client_ref' => 'read-only-7', 'keep' => 'nothing'])->assertCreated()->json('session.id');

    afterAsk($story, $id)->assertOk()->assertExactJson($nothing);
    afterAsk($story, 'read-only-7')->assertOk()->assertExactJson($nothing);
    UnsavedCall::query()->whereKey($id)->delete();
    afterAsk($story, 'read-only-7')->assertOk()->assertExactJson($nothing);

    // Somebody else learns nothing with the same words, and an unknown one is unknown.
    $this->api(Fx::token(Fx::device(Fx::user())))->getJson('/api/madad/calls/read-only-7/after')->assertNotFound();
    afterAsk($story, 'read-only-8')->assertNotFound();
});

it('shows each person their own calls only, with nothing of any other file', function () {
    $files = factsTwoOfEverything();
    packDoor();
    foreach ($files as $name => $w) {
        $token = Fx::token(Fx::device($w['user'], ['workspace_id' => $w['client']->workspace_id]));
        foreach ($files as $other => $o) {
            $answer = $this->api($token)->getJson("/api/madad/calls/{$o['session']->id}/after");
            $own = substr($name, 0, 2) === substr($other, 0, 2);
            expect($answer->status())->toBe($own ? 200 : 404, "{$name} asks for {$other}")
                ->and(factsForeignMarkers($answer->getContent(), $files, $own ? $other : 'none'))->toBe([])
                ->and(str_contains((string) $answer->getContent(), 'MARKRULE'))->toBeFalse()
                ->and(str_contains((string) $answer->getContent(), "MARKFACT{$other}"))->toBe($own);
        }
    }
});

it('asks the database as often for many facts as for few', function () {
    $story = afterStory();
    $count = function () use ($story): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        afterAsk($story)->assertOk();

        return count(DB::getQueryLog());
    };
    $count(); // The first call also fills what the server remembers for the next ones.
    $few = $count();
    foreach (range(1, 9) as $n) {
        packSaid($story['after'], packTopic($story['file'], "more-{$n}", 'quantity', ['en' => "More {$n}"]), 600_000 + $n, "More {$n}.", ['value' => ['kind' => 'number', 'value' => $n]]);
    }

    expect($count())->toBe($few);
});
