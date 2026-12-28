<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\ClientFile;
use App\Models\User;
use App\Services\Madad\FactProof;
use App\Services\Madad\Pack\BeforeCall;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\ProjectFacts;
use App\Services\SettingsRepository;
use App\Services\Workspaces\CurrentWorkspace;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

require_once dirname(__DIR__).'/Madad/Support/pack_world.php';

/*
| How much is known about a file (App\Services\Madad\ProjectFacts::counts), and about all files of a person in one go
| (countsFor) for the list of them. The list and the page of one file never say two things, and the list asks the database
| as often for one file as for four hundred.
*/

/** @return array<string, mixed> what the list knows about [$file] */
function factsCountsOf(Client $file): array
{
    return ProjectFacts::countsFor((int) $file->workspace_id, (int) $file->user_id)[$file->id];
}

it('counts what a file holds, and says what was agreed last and what is to settle first', function () {
    $story = packStory();
    ['file' => $file, 'facts' => $facts] = $story;
    $paper = fn (array $of): ClientFile => ClientFile::query()->create(['workspace_id' => $file->workspace_id, 'user_id' => $file->user_id, 'client_id' => $file->id, 'name' => 'x', 'mime' => 'x', 'size_bytes' => 1, 'path' => 'x', 'status' => 'ready', ...$of]);
    packCall($file, '2026-12-18 09:00:00', app: SourceApp::VoiceNote);
    packCall($file, '2026-12-19 09:00:00')->delete();
    CaptureSession::factory()->open()->create(['user_id' => $file->user_id, 'workspace_id' => $file->workspace_id, 'client_id' => $file->id, 'started_at' => now()]);
    $paper(['status' => 'failed']);
    $paper(['path' => null]); // Typed instructions are no document.
    $names = fn (string $topic): array => ['id' => $story['topics'][$topic]->slug, 'kind' => $story['topics'][$topic]->kind, 'names' => $story['topics'][$topic]->names];

    $counts = ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id)->counts();
    expect($counts)->toEqual([
        'calls' => 3, 'voice_notes' => 1, 'documents' => 2, 'last_call_at' => packTime('2026-12-15 10:00:00'), 'read' => ['done' => 5, 'of' => 5],
        'knows' => 4, 'agreed' => 1, 'open' => 2,
        'last_agreed' => [['what' => 'agreed', 'id' => $facts['website']->id, 'topic' => $names('website'), 'by' => 'them', 'yes_by' => null, 'value' => $facts['website']->value, 'at' => $facts['website']->happened_at,
            'due' => null, 'late' => false, 'checked' => true, 'times' => 1]],
        'to_settle' => [
            ['what' => 'promise', 'id' => $facts['logo']->id, 'topic' => $names('logo'), 'by' => 'them', 'yes_by' => null, 'value' => $facts['logo']->value, 'at' => $facts['logo']->happened_at, 'due' => '2026-12-27', 'late' => false, 'checked' => false, 'times' => 2],
            ['what' => 'offer', 'id' => $facts['payment']->id, 'topic' => $names('payment'), 'by' => 'me', 'yes_by' => null, 'value' => $facts['payment']->value, 'at' => $facts['payment']->happened_at, 'due' => null, 'late' => false, 'checked' => false, 'times' => 1],
        ],
        'private' => ['rules' => 2],
    ])
        ->and(factsCountsOf($file))->toEqual($counts)
        // Of a rule nothing but that it is there, and that stands apart.
        ->and((string) json_encode($counts))->not->toMatch('/(?<![0-9A-Za-z])4321(?![0-9A-Za-z])/')->not->toContain('4,321')->not->toContain('discount');
});

it('gives a file with nothing in it too, and only the files of this person in this workspace', function () {
    $files = factsTwoOfEverything();
    $empty = Client::factory()->create(['user_id' => $files['A1X']['user']->id, 'workspace_id' => $files['A1X']['client']->workspace_id]);
    foreach (['A1' => ['A1X', 'A1Y'], 'A2' => ['A2X', 'A2Y'], 'B1' => ['B1X', 'B1Y'], 'B2' => ['B2X', 'B2Y']] as $of => $names) {
        $w = $files[$names[0]];
        $counts = ProjectFacts::countsFor((int) $w['client']->workspace_id, (int) $w['user']->id);
        $own = array_map(fn (string $name): string => $files[$name]['client']->id, $names);
        expect(array_keys($counts))->toEqualCanonicalizing($of === 'A1' ? [...$own, $empty->id] : $own);
        foreach ($names as $name) {
            expect(factsForeignMarkers($counts[$files[$name]['client']->id], $files, $name))->toBe([])
                ->and((string) json_encode($counts[$files[$name]['client']->id]))->toContain("MARKTOPIC{$name}")->not->toContain('MARKRULE')->not->toContain('MARKFACT');
        }
    }
    expect(factsCountsOf($empty))->toBe(['calls' => 0, 'voice_notes' => 0, 'documents' => 0, 'last_call_at' => null, 'read' => ['done' => 0, 'of' => 0], 'knows' => 0, 'agreed' => 0, 'open' => 0,
        'last_agreed' => [], 'to_settle' => [], 'private' => ['rules' => 0]]);
});

it('counts for nobody else who is signed in, and never without the workspace and the person', function () {
    $w = factsWorld();
    $teammate = User::factory()->create();
    [$workspace, $person] = [(int) $w['client']->workspace_id, (int) $w['user']->id];
    $count = fn (): array => ProjectFacts::countsFor($workspace, $person);

    expect(fn () => ProjectFacts::countsFor(null, $person))->toThrow(LogicException::class)
        ->and(fn () => ProjectFacts::countsFor($workspace, null))->toThrow(LogicException::class)
        ->and(fn () => CurrentWorkspace::runAs($workspace, $count, $teammate->id))->toThrow(LogicException::class)
        ->and(fn () => CurrentWorkspace::runAs((int) $teammate->current_workspace_id, $count, $person))->toThrow(LogicException::class)
        ->and(CurrentWorkspace::runAs($workspace, $count, $person))->toHaveCount(1)
        ->and($count())->toHaveCount(1);
});

it('has a yes in the list that the page before a call asks about in its question of two prices', function () {
    $this->travelTo(packTime('2026-12-25 11:00:00'));
    $file = Client::factory()->create(['user_id' => User::factory()->create(['timezone' => 'Asia/Riyadh'])->id]);
    $call = packCall($file, '2026-12-20 10:00:00');
    [$two, $three] = [packTopic($file, 'two', 'price', ['en' => 'two']), packTopic($file, 'three', 'price', ['en' => 'three'])];
    $promise = packSaid($call, $two, 1000, 'x', ['kind' => 'promise', 'value' => ['kind' => 'day', 'value' => 'next week', 'due' => '2026-12-28']]);
    $yes = fn (int $ms, string $by, int $price): ClientFact => packSaid($call, $three, $ms, 'x', ['status' => 'accepted', 'said_by' => $by, 'value' => ['kind' => 'amount', 'value' => $price, 'unit' => 'SAR'], 'answer' => ['segment_index' => 1, 'quote' => 'Yes']]);
    [$theirs, $ours] = [$yes(2000, 'them', 1000), $yes(3000, 'me', 2000)];
    $counts = factsCountsOf($file);
    $page = BeforeCall::of($file->fresh());

    expect(array_column($counts['to_settle'], 'id'))->toBe([$ours->id, $theirs->id, $promise->id])
        ->and($page['which']['topic']['id'])->toBe('three')->and(array_column($page['which']['facts'], 'id'))->toBe([$ours->id, $theirs->id])
        ->and(array_column($page['open'], 'id'))->toBe([$promise->id]) // Nothing is asked twice.
        ->and($counts['open'])->toBe(3)->and($page['counts']['open'])->toBe(3);
});

it('says the same as the page of each file, whatever happened in it', function (int $seed) {
    // Dice of its own: the maker of invented names of an older test sows mt_rand() anew when PHP clears it away, also in the middle of this one.
    $dice = new Randomizer(new Mt19937($seed));
    $this->travelTo(packTime('2026-12-25 11:00:00'));
    $one = fn (array $of): mixed => $of[$dice->getInt(0, count($of) - 1)];
    $user = User::factory()->create(['timezone' => $one(['Asia/Riyadh', 'America/New_York', 'Pacific/Auckland'])]);
    $files = [];
    for ($n = 0; $n < 4; $n++) {
        $files[] = $file = Client::factory()->create(['user_id' => $user->id]);
        $calls = [];
        for ($c = $dice->getInt(1, 4); $c > 0; $c--) {
            $calls[] = $call = packCall($file, '2026-12-'.$dice->getInt(1, 24).' '.$dice->getInt(8, 20).':00:00', read: $dice->getInt(0, 3) > 0, app: $one([SourceApp::Zoom, SourceApp::Zoom, SourceApp::VoiceNote]));
            match ($dice->getInt(0, 9)) {
                0 => $call->update(['status' => SessionStatus::AudioOnly]),
                1 => $call->finalTranscript->update(['status' => TranscriptStatus::Failed, 'error_code' => TranscriptErrorCode::NoAudio->value]),
                2 => $call->update(['ended_at' => null, 'duration_ms' => 90_500]),
                3 => $call->finalTranscript->delete(),
                default => null,
            };
        }
        $topics = array_map(fn (string $slug): string => packTopic($file, $slug, 'price', ['en' => $slug])->id, ['one', 'two', 'three']);
        $calls = array_values(array_filter($calls, fn (CaptureSession $call): bool => $call->refresh()->finalTranscript !== null));
        for ($f = $calls === [] ? 0 : 9; $f > 0; $f--) {
            $call = $one($calls);
            $status = $call->source_app === SourceApp::VoiceNote ? $one(['said', 'offered']) : $one(ClientFact::STATUSES);
            $deal = in_array($status, ClientFact::DEAL_STATUSES, true);
            packSaid($call, null, $dice->getInt(0, 60) * 1000, 'x', [
                'topic_id' => $one([null, ...$topics, ...$topics]), 'kind' => $one(['price', 'promise', 'promise']), 'status' => $status, 'closed_by' => $deal ? $one(ClientFact::CLOSED_BY) : null,
                'said_by' => $status === 'said' ? $one(['me', 'them', null]) : $one(['me', 'them']), 'outcome' => $one([null, null, null, 'kept', 'broken']),
                'value' => $one([null, ['kind' => 'amount', 'value' => $dice->getInt(1, 3) * 1000, 'unit' => 'SAR', 'due' => $one([null, '2026-12-24', '2026-12-25', '2026-12-28'])]]),
                'answer' => $deal || $status === 'accepted' ? ['segment_index' => 1, 'quote' => 'Yes'] : null, 'verdict' => $one([null, null, null, 'right', 'not_important']),
                'confirmed_at' => $one([null, $call->started_at, now()]), 'replaced_at' => $dice->getInt(0, 4) === 0 ? now() : null,
            ]);
        }
    }
    $list = ProjectFacts::countsFor((int) $files[0]->workspace_id, $user->id);

    $seen = ['open' => 0, 'agreed' => 0];
    foreach ($files as $n => $file) {
        $counts = $list[$file->id];
        $page = BeforeCall::of($file->fresh());
        $known = Known::of($file);
        $short = fn (array $point): array => [$point['what'], $point['id'], $point['topic']['id'] ?? null, $point['by'] ?? null, $point['yes_by'] ?? null, $point['due'] ?? null, $point['late'] ?? false, $point['times'] ?? 1];
        $all = array_map($known->open(...), $known->points()->all(now($known->zone)->toDateString()));
        // Of a yes to the thing that the page asks "Which one is right?" about, the question speaks: it is not in `open` too.
        $asked = $page['which']['topic']['id'] ?? null;
        $unasked = array_values(array_filter($all, fn (array $point): bool => $asked === null || $point['what'] !== 'yes_waits' || ($point['topic']['id'] ?? null) !== $asked));
        expect($counts)->toEqual($known->door->counts(), "file {$n}")
            ->and($counts['read'])->toBe($page['read'], "file {$n}")
            ->and($page['counts'])->toBe([...Arr::only($counts, ['calls', 'voice_notes', 'documents', 'knows', 'agreed', 'open']), 'last_call_at' => $known->at($counts['last_call_at'])], "file {$n}")
            ->and($counts['agreed'])->toBe(count($known->deals), "file {$n}")
            ->and($counts['last_agreed'][0]['id'] ?? null)->toBe($page['last_agreed']['id'] ?? null, "file {$n}")
            ->and($counts['open'])->toBe(count($known->points()->all(now($known->zone)->toDateString())), "file {$n}")
            ->and(array_map($short, $counts['to_settle']))->toBe(array_map($short, array_slice($all, 0, 3)), "file {$n}")
            ->and(array_map($short, $page['open']))->toBe(array_map($short, array_slice($unasked, 0, 6)), "file {$n}")
            ->and($counts['knows'])->toBe(count(array_unique(array_filter(array_column($known->facts, 'topic_id')))), "file {$n}");
        $seen = ['open' => $seen['open'] + $counts['open'], 'agreed' => $seen['agreed'] + $counts['agreed']];
    }
    expect($seen['open'])->toBeGreaterThan(0); // The files are not all empty.
})->with(range(1, 8));

it('asks the database at most eight times, for one file and for many', function () {
    $asked = function (Client $file): int {
        app(SettingsRepository::class)->displayTimezone(); // Loaded once for every request, whatever it asks.
        DB::flushQueryLog();
        DB::enableQueryLog();
        ProjectFacts::countsFor((int) $file->workspace_id, (int) $file->user_id);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $w = factsWorld();
    factsFill($w);
    $one = $asked($w['client']);
    foreach (range(1, 9) as $n) {
        factsFill(factsWorld($w['user']), "N{$n}");
    }

    expect($asked($w['client']))->toBe($one)->toBeLessThanOrEqual(8)
        ->and(ProjectFacts::countsFor((int) $w['client']->workspace_id, (int) $w['user']->id))->toHaveCount(10);
});

it('knows without its words whether a fact has a proof to show', function () {
    $w = factsWorld();
    foreach (ClientFact::SOURCES as $source) {
        foreach ([null, 'them'] as $by) {
            foreach ([null, 0] as $ms) {
                foreach ([null, now()] as $said) {
                    $fact = factsFact($w, ['source_type' => $source, 'status' => 'said', 'answer' => null, 'said_by' => $by, 'start_ms' => $ms, 'end_ms' => $ms === null ? null : 900, 'confirmed_at' => $said,
                        'client_file_id' => $source === 'document' ? $w['file']->id : null, 'source_url' => $source === 'web' ? 'https://example.test' : null]);
                    expect(FactProof::isWhole($fact))->toBe(FactProof::of($fact->load(FactProof::WITH), 'UTC') !== [], json_encode([$source, $by, $ms, $said !== null], JSON_THROW_ON_ERROR));
                }
            }
        }
    }
});
