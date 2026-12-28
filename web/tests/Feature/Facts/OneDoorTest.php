<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\ClientFact;
use App\Models\User;
use App\Services\Madad\ProjectFacts;
use App\Services\Workspaces\CurrentWorkspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Support/fact_world.php';

/*
| One door (App\Services\Madad\ProjectFacts): a project's topics, facts, rules, agreements and sources are read and
| written through one class only, and it opens only with the project, its workspace and its person together. A query
| that forgets one of them would bring one customer's facts into another customer's call.
*/

/** The owner's own answer to a page, which reads their own rules too: beside a wish that breaks one, and before anything is sent. */
const ONE_DOOR_ANSWER = 'app/Services/Madad/Answering/AnswerPage.php';

/** The models and tables behind the door, and the files that may name them: the door, the models, what builds the tables. */
const ONE_DOOR_BEHIND = '/\b(ClientTopic|ClientFact|ClientFactSource|ClientRule|ClientAgreement|ClientAgreementEvent|ClientSentences)\b|\bclient_(topics|topic_covers|facts|fact_sources|rules|agreements|agreement_events|sentences)\b/';
const ONE_DOOR_FILES = ['app/Models/ClientTopic.php', 'app/Models/ClientFact.php', 'app/Models/ClientFactSource.php', 'app/Models/ClientRule.php',
    'app/Models/ClientAgreement.php', 'app/Models/ClientAgreementCode.php', 'app/Models/ClientAgreementEvent.php', 'app/Models/ClientAgreementPaper.php', 'app/Models/ClientAgreementSignature.php', 'app/Models/ClientAgreementSigning.php', 'app/Models/ClientSentences.php',
    // A page after a call as its rows, for the door only (see ONE_DOOR_PAGE_ROWS).
    'app/Services/Madad/Agreed/PageRows.php', 'app/Services/Madad/FactProof.php', 'app/Services/Madad/OpenPoints.php', 'app/Services/Madad/ProjectFacts.php',
    // "Export my data": every row of the project's own maker at once, where the door gives one project's. Its test counts the rows.
    'app/Services/Madad/KnownForExport.php',
    'database/migrations/2027_03_01_000001_create_client_facts_tables.php', 'database/migrations/2027_03_09_000001_topics_keep_when_they_were_answered.php',
    'database/migrations/2027_03_10_000001_add_second_to_client_facts.php', 'database/migrations/2027_03_12_000001_a_long_call_remembers_its_part.php', 'database/migrations/2027_03_13_000001_create_client_sentences_table.php',
    'database/migrations/2027_03_14_000001_a_paper_remembers_its_pages.php', 'database/migrations/2027_03_16_000001_a_page_keeps_every_press.php',
    'database/migrations/2027_03_17_000001_an_agreed_page_keeps_its_pdf.php', 'database/migrations/2027_03_21_000001_an_agreement_keeps_its_signatures.php', 'database/migrations/2027_03_22_000001_a_signed_agreement_keeps_its_pdf.php',
    'database/migrations/2027_03_28_000001_a_page_knows_that_its_call_left.php'];

/** Who may open the door. Add a new caller here with the reason; staff pages, exports for others and public pages never. */
const ONE_DOOR_CALLERS = [
    // The app's addresses for the client's link: which agreement is the asking person's own, and that it was sent (MM-13b).
    'app/Http/Controllers/Api/Madad/AgreementLinkController.php',
    // Which saved agreement is the one of the asking person's own call: its id, its versions and the moment of the yes (MM-12b).
    'app/Http/Controllers/Api/Madad/AgreementOfCallController.php',
    // What both sides agreed in a call, with the ids of the call's own row.
    'app/Http/Controllers/Api/Madad/CallAgreementController.php',
    // The person's answers to a fact: Right, Fix, Not important, and which of two values is right.
    'app/Http/Controllers/Api/Madad/FactAnswerController.php',
    // Which project a page is of whose owner presses "only this change" (AG-12).
    'app/Http/Controllers/Madad/OnlyThisChangeController.php',
    // A call that is moved: what it agreed is taken back, with the ids of its own row.
    'app/Models/CaptureSession.php',
    // Takes the door's list of what can be deleted, and no row: a restored backup repeats those deletions.
    'app/Services/Deletions/DeletedKinds.php',
    // Their own page after a call.
    'app/Services/Madad/AfterCall.php',
    // The draft of a page after a call, which only its owner sees: made from the facts of their own call.
    'app/Services/Madad/Agreed/Draft/PageMaker.php',
    // "Check": its owner makes the page of what they looked at, and sees what was heard in their own call while it is prepared.
    'app/Services/Madad/Checking/CheckPage.php', 'app/Services/Madad/Checking/HeardSoFar.php',
    // What they typed in place of a value.
    // The bell of an agreed day: it asks which projects have an agreed page, and no fact.
    'app/Services/Madad/Agreed/AgreedDays.php',
    // What the pages both sides said yes to mean for the facts of their own project: it takes the shape of a fact and of a topic, and asks for nothing.
    'app/Services/Madad/Agreed/AgreedMemory.php',
    'app/Services/Madad/Correction.php',
    // Old calls as a source: their price, how far the reading is, and which voice is the person's.
    'app/Services/Madad/OldCalls.php',
    // Papers that wait for a yes to their price: what each costs and how far its reading is; no fact's words.
    'app/Services/Madad/OldPapers.php',
    // What the relay gets for a call that runs, and what a file knows, for it and for the person's own pages.
    'app/Services/Madad/Pack/AgreedInPack.php', 'app/Services/Madad/Pack/CallPack.php', 'app/Services/Madad/Pack/Known.php',
    // The names an engine is told before it hears a call, and how they are written in the other alphabets.
    'app/Services/Madad/Pack/LikelyNames.php', 'app/Services/Madad/Pack/NameForms.php',
    // The sentences before a call: what they are made from, the check of each one, and the one question for them.
    'app/Services/Madad/Pack/SentenceCheck.php', 'app/Services/Madad/Pack/SentencePoint.php', 'app/Services/Madad/Pack/Sentences.php',
    // The same draft: which of the call's people its owner is.
    'app/Services/Madad/PageDrafts.php',
    // The PDF of a page that everybody said yes to: the page of the ids it was asked with, and no other row.
    'app/Services/Madad/Papers/AgreedPapers.php',
    // The person's own list of people, and the page of one of them.
    'app/Services/Madad/People.php', 'app/Services/Madad/ProjectFacts.php',
    // What reads a finished call or a paper of the file, and saves what it found there.
    'app/Services/Madad/Reading/CallReader.php', 'app/Services/Madad/Reading/Corrected.php', 'app/Services/Madad/Reading/FactModel.php',
    'app/Services/Madad/Reading/FactPrompt.php', 'app/Services/Madad/Reading/NamedTopic.php', 'app/Services/Madad/Reading/PaperReader.php', 'app/Services/Madad/Reading/ReadForFacts.php', 'app/Services/Madad/Reading/ReadPapers.php', 'app/Services/Madad/Reading/Saver.php',
    // "Your rules": the person's own list, and what they type into it.
    'app/Services/Madad/Rules.php',
    // "Send" of a page after a call: the asking person's own page, and who must say yes with the press that sends it.
    'app/Services/Madad/Sending/SendPage.php',
    // The tab Agreed of one person: it takes the shape of a fact, and asks for nothing.
    'app/Services/Madad/Shown/AgreedView.php',
    // An agreement to sign: the asking person's own confirmed page, the agreement made from it with their signature, and where its lines come from.
    'app/Services/Madad/Signing/AgreementMaker.php', 'app/Services/Madad/Signing/LineTags.php', 'app/Services/Madad/Signing/OwnerSigns.php',
    // "Teach Madad": how far each call and file of the person's own project is read; no fact's words.
    'app/Services/Madad/Teach.php',
    // The question before a call which of two values is right.
    'app/Services/Madad/TwoValues.php',
    // The bell of a page's owner: who answered it, and with what. No price and no word of theirs.
    'app/Services/Madad/AgreementNotices.php',
    // The owner's own answer to a page that they sent: that page, the presses on it, and the rules only they may see.
    ONE_DOOR_ANSWER, 'app/Services/Madad/Answering/OwnRules.php',
];

/**
 * The public page of an agreement, behind the client's link: it may name one method of the door, `onPage`, which gives
 * it one version of one agreement and takes one answer. Only the class that finds the link belongs here.
 */
const ONE_DOOR_PAGE = ['app/Services/Madad/AgreementLinks.php'];

/**
 * The same for a page after a call, behind the link of one person of it: `pageOnLink`, that page and one press on it. What this
 * person said about it by voice asks it too, when the words are erased: with the ids of the link's own row, and only which changes
 * of this person came from them.
 */
const ONE_DOOR_PAGE_AFTER = ['app/Services/Madad/PageLinks.php', 'app/Services/Madad/Voice/PageVoices.php'];

/** Who may name the rows of these pages: the door, and the check of each night, which takes ids and no row. */
const ONE_DOOR_PAGE_ROWS = ['app/Providers/MadadServiceProvider.php', 'app/Services/Madad/ProjectFacts.php'];

/** Who may read the person's own rules through it: their screen "Your rules", the checks of their own call, the check that throws a sentence away before anybody sees it, and the draft of a page, which takes only their numbers and only to stop a line (PageDraftTest). */
const ONE_DOOR_RULE_READERS = ['app/Services/Madad/Agreed/Draft/PageMaker.php', 'app/Services/Madad/Pack/CallPack.php', 'app/Services/Madad/Pack/Sentences.php', 'app/Services/Madad/ProjectFacts.php', 'app/Services/Madad/Rules.php'];

/** @return array<string, string> path => code of everything the server runs or shows */
function oneDoorCode(): array
{
    $code = [];
    foreach (['app', 'bootstrap', 'config', 'database', 'resources/views', 'routes'] as $folder) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($folder), FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && ! str_contains($file->getPathname(), '/bootstrap/cache/')) {
                $code[Str::after($file->getPathname(), base_path().'/')] = (string) file_get_contents($file->getPathname());
            }
        }
    }

    return $code;
}

/** @return list<string> the files of [$code] that match [$pattern] */
function oneDoorNamedIn(array $code, string $pattern): array
{
    $files = array_keys(array_filter($code, fn (string $text): bool => preg_match($pattern, $text) === 1));
    sort($files);

    return $files;
}

function oneDoor(array $w): ProjectFacts
{
    return ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
}

/** Everything the door gives of one file, as one text. */
function oneDoorAll(ProjectFacts $door): string
{
    $alone = fn (array $fact): array => [$door->fact($fact['id']), $door->heardIn((string) $fact['source']['recording_id'])];

    return json_encode([$door->topics(), $facts = $door->facts(), array_map($alone, $facts), $door->deal(), $door->waiting(), $door->privateRules(), $door->agreements(), $door->counts()], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

it('lets nothing in the application name the tables or models behind the door', function () {
    $code = oneDoorCode();
    $named = oneDoorNamedIn($code, ONE_DOOR_BEHIND);
    [$allowed, $callers, $readers] = [ONE_DOOR_FILES, ONE_DOOR_CALLERS, [ONE_DOOR_ANSWER, ...ONE_DOOR_RULE_READERS]];
    sort($allowed);
    sort($callers);
    sort($readers);

    // Everything of the door but the one method of each public page. The comments of the page's classes name it too.
    $more = array_map(fn (string $text): string => str_replace(['use App\Services\Madad\ProjectFacts;', 'ProjectFacts::onPage(', 'ProjectFacts::pageOnLink(', 'door of a project (ProjectFacts)'], '', $text), $code);

    // The search finds what is there: every allowed file names them, and no other file does.
    expect($named)->toBe($allowed)
        ->and(oneDoorNamedIn($more, '/\bProjectFacts\b/'))->toBe($callers)
        ->and(oneDoorNamedIn($code, '/ProjectFacts::onPage\(/'))->toBe(ONE_DOOR_PAGE)
        ->and(oneDoorNamedIn($code, '/ProjectFacts::pageOnLink\(/'))->toBe(ONE_DOOR_PAGE_AFTER)
        ->and(oneDoorNamedIn($code, '/\bPageRows::/'))->toBe(ONE_DOOR_PAGE_ROWS)
        ->and(oneDoorNamedIn($code, '/\bprivateRules\b/'))->toBe($readers);
});

it('opens only with the project, its workspace and its person together, in 500 tries with swapped ids', function () {
    $files = factsTwoOfEverything();
    $refused = 0;
    foreach ($files as $name => $w) {
        foreach ($files as $other => $o) {
            // Every mix of the ids of two files: the same three open, every other mix throws and gives nothing.
            foreach ([[$w, $w, $o], [$w, $o, $w], [$w, $o, $o], [$o, $w, $w], [$o, $w, $o], [$o, $o, $w]] as [$ofProject, $ofWorkspace, $ofPerson]) {
                $ids = [$ofProject['client']->id, (int) $ofWorkspace['client']->workspace_id, (int) $ofPerson['user']->id];
                $together = $ids[1] === (int) $ofProject['client']->workspace_id && $ids[2] === (int) $ofProject['user']->id;
                if ($together) {
                    $real = array_search($ids[0], array_map(fn (array $f): string => $f['client']->id, $files), true);
                    expect(factsForeignMarkers(oneDoorAll(ProjectFacts::of(...$ids)), $files, $real))->toBe([], "{$name} with {$other}");
                } else {
                    expect(fn () => ProjectFacts::of(...$ids))->toThrow(LogicException::class);
                    $refused++;
                }
            }
        }
    }
    expect($refused)->toBeGreaterThan(200);

    // The search for markers finds them: each file gives its own, of every kind.
    foreach ($files as $name => $w) {
        $all = oneDoorAll(oneDoor($w));
        foreach (['MARKTOPIC', 'MARKFACT', 'MARKRULE', 'MARKDEAL'] as $kind) {
            expect($all)->toContain($kind.$name);
        }
    }
});

it('refuses every id of another file, also of the same person and workspace', function () {
    $files = factsTwoOfEverything();
    $all = fn (): array => array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()->toArray(), ['client_topics', 'client_facts', 'client_rules', 'client_agreements', 'client_fact_sources']);
    // Every call and paper is being read just now, by a job that has these values.
    DB::table('client_fact_sources')->update(['state' => 'reading', 'tries' => 1, 'text_hash' => 'h1']);
    $taken = fn (array $of, int $source): array => ['id' => $of['sources'][$source], 'text_hash' => 'h1', 'try' => 1, 'my_speaker' => null, 'links' => []];
    $with = ['text_hash' => 'h2', 'reader' => 'kf-1', 'prompt' => 'p-1'];
    $before = $all();
    $tries = 0;
    foreach ($files as $name => $w) {
        $door = oneDoor($w);
        foreach ($files as $other => $o) {
            if ($other === $name) {
                continue;
            }
            $cases = [
                fn () => $door->facts($o['topics'][1]),
                fn () => $door->holdTopic($w['topics'][0], $o['topics'][1]),
                fn () => $door->holdTopic($o['topics'][0], $w['topics'][1]),
                fn () => $door->confirm($o['facts'][0]),
                fn () => $door->fix($o['facts'][0], '4,500', ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR']),
                fn () => $door->notImportant($o['facts'][0]),
                fn () => $door->choose($o['topics'][1], $o['facts'][0]),
                fn () => $door->choose($w['topics'][1], $o['facts'][0]),
                fn () => $door->choose($o['topics'][1], $w['facts'][0]),
                fn () => $door->askedAbout($o['topics'][1]),
                fn () => $door->removeRule($o['rules'][0]),
                fn () => $door->changeRule($o['rules'][0], ['kind' => 'price', 'op' => 'at_least', 'text' => 'x']),
                fn () => $door->changeRule($w['rules'][0], ['kind' => 'price', 'op' => 'at_least', 'text' => 'x', 'topic_id' => $o['topics'][1]]),
                fn () => $door->markSent($o['agreements'][0]),
                fn () => $door->takeBack($o['agreements'][0]),
                fn () => $door->addRule(['kind' => 'price', 'op' => 'at_least', 'text' => 'x', 'topic_id' => $o['topics'][1]]),
                fn () => $door->addAgreement(factsShown(), [], ['capture_session_id' => $o['session']->id]),
                fn () => $door->addAgreement(factsShown(), [], ['root_id' => $o['agreements'][0], 'version' => 3]),
                fn () => $door->addFact(['kind' => 'other', 'status' => 'said', 'quote' => 'x', 'source_type' => 'user', 'made_by' => 'user', 'topic_id' => $o['topics'][1]]),
            ];
            foreach ($cases as $case) {
                expect($case)->toThrow(LogicException::class);
                $tries++;
            }
            // What only reads, and a job that comes late, get nothing.
            $call = ['source_type' => 'call', 'capture_session_id' => $o['session']->id, 'transcript_id' => $o['transcript']->id];
            expect($door->fact($o['facts'][0]))->toBeNull()
                ->and($door->heardIn($o['session']->id))->toBe(['state' => null, 'facts' => []])
                ->and($door->takeToRead($call, $with))->toBeNull()
                ->and($door->takeToRead([...$call, 'capture_session_id' => $w['session']->id], $with))->toBeNull()
                ->and($door->takeToRead([...$call, 'transcript_id' => $w['transcript']->id], $with))->toBeNull()
                ->and($door->takeToRead(['source_type' => 'document', 'client_file_id' => $o['file']->id], $with))->toBeNull()
                ->and($door->wasRead($taken($o, 0), 'read'))->toBeFalse()
                ->and($door->wasRead($taken($o, 1), 'read'))->toBeFalse();
        }
    }

    expect($tries)->toBeGreaterThan(500)->and($all())->toEqual($before);
    // The same values of its own rows are taken: it is the file that is refused, not the values.
    foreach ($files as $w) {
        expect(oneDoor($w)->wasRead($taken($w, 0), 'read'))->toBeTrue()->and(oneDoor($w)->wasRead($taken($w, 1), 'read'))->toBeTrue()
            ->and(oneDoor($w)->fact($w['facts'][0]))->not->toBeNull()->and(oneDoor($w)->heardIn($w['session']->id)['facts'])->not->toBe([]);
    }
});

it('finds the file of one of its rows only for the person and the workspace it is of', function () {
    $files = factsTwoOfEverything();
    $ways = ['agreements' => ProjectFacts::ofAgreement(...), 'facts' => ProjectFacts::ofFact(...), 'topics' => ProjectFacts::ofTopic(...)];
    foreach ($files as $name => $w) {
        foreach ($files as $o) {
            [$workspace, $person] = [(int) $o['client']->workspace_id, (int) $o['user']->id];
            $own = $workspace === (int) $w['client']->workspace_id && $person === (int) $w['user']->id;
            foreach ($ways as $rows => $open) {
                foreach ($w[$rows] as $id) {
                    expect($open($id, $workspace, $person)?->projectId)->toBe($own ? $w['client']->id : null);
                }
            }
        }
        expect(factsForeignMarkers($all = oneDoorAll(ProjectFacts::ofFact($w['facts'][0], (int) $w['client']->workspace_id, (int) $w['user']->id)), $files, $name))->toBe([])
            ->and($all)->toContain("MARKFACT{$name}");
        // One of another kind, one that never was, and an address that forgets who asks.
        [$workspace, $person] = [(int) $w['client']->workspace_id, (int) $w['user']->id];
        // Somebody else in the same workspace, and this person in a workspace the row is not of.
        foreach ($files as $o) {
            foreach ([[$workspace, (int) $o['user']->id], [(int) $o['client']->workspace_id, $person]] as $mixed) {
                if ($mixed !== [$workspace, $person]) {
                    expect(ProjectFacts::ofFact($w['facts'][0], ...$mixed))->toBeNull()->and(ProjectFacts::ofAgreement($w['agreements'][0], ...$mixed))->toBeNull()
                        ->and(ProjectFacts::ofTopic($w['topics'][0], ...$mixed))->toBeNull();
                }
            }
        }
        expect(ProjectFacts::ofAgreement($w['facts'][0], $workspace, $person))->toBeNull()
            ->and(ProjectFacts::ofFact((string) Str::ulid(), $workspace, $person))->toBeNull()
            ->and(fn () => ProjectFacts::ofFact($w['facts'][0], null, $person))->toThrow(LogicException::class)
            ->and(fn () => ProjectFacts::ofTopic($w['topics'][0], $workspace, null))->toThrow(LogicException::class);
    }
});

it('throws for a job that names no workspace, no person or no project, and never answers with rows', function () {
    $w = factsWorld();
    factsFill($w);
    [$project, $workspace, $person] = [$w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id];

    foreach ([[null, $workspace, $person], ['', $workspace, $person], [$project, null, $person], [$project, $workspace, null], [$project, null, null],
        [(string) Str::ulid(), $workspace, $person], [$project, CurrentWorkspace::NONE, $person]] as $ids) {
        expect(fn () => ProjectFacts::of(...$ids))->toThrow(LogicException::class);
    }
    // All of them, the replaced one too: what was agreed before stays readable.
    expect(ProjectFacts::of($project, $workspace, $person)->facts())->toHaveCount(5);
});

it('opens for nobody else who is signed in, a teammate and the owner of the workspace included', function () {
    $w = factsWorld();
    factsFill($w);
    $teammate = User::factory()->create();
    [$project, $workspace, $person] = [$w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id];
    $open = fn (): ProjectFacts => ProjectFacts::of($project, $workspace, $person);

    // The right ids, asked for while somebody else is signed in: a page that takes the maker's id from the project.
    expect(fn () => CurrentWorkspace::runAs($workspace, $open, $teammate->id))->toThrow(LogicException::class)
        ->and(fn () => CurrentWorkspace::runAs((int) $teammate->current_workspace_id, $open, $person))->toThrow(LogicException::class)
        ->and(CurrentWorkspace::runAs($workspace, fn (): int => count($open()->facts()), $person))->toBe(5);

    $this->actingAs($teammate, 'web');
    expect($open)->toThrow(LogicException::class);
    $this->actingAs($w['user']->fresh(), 'web');
    expect($open()->facts())->toHaveCount(5);
});

it("never uses a parent's or a subproject's facts", function () {
    $w = factsWorld();
    factsFill($w, 'PARENT');
    $child = factsWorld($w['user'], ['parent_id' => $w['client']->id]);
    factsFill($child, 'CHILD');
    $files = ['PARENT' => $w, 'CHILD' => $child];

    expect(factsForeignMarkers(oneDoorAll(oneDoor($w)), $files, 'PARENT'))->toBe([])
        ->and(factsForeignMarkers(oneDoorAll(oneDoor($child)), $files, 'CHILD'))->toBe([]);
});

/**
 * A deal of [$topic] in the call of [$w], as the job after a call saves it: 5,000 riyals, closed in a read back on [$day]
 * of the last 30 days.
 *
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function oneDoorDeal(array $w, string $topic, int $day, array $more = []): array
{
    return ['topic_id' => $topic, 'kind' => 'price', 'status' => 'agreed', 'closed_by' => 'read_back', 'said_by' => 'them', 'source_type' => 'call', 'capture_session_id' => $w['session']->id,
        'transcript_id' => $w['transcript']->id, 'segment_index' => $day, 'quote' => "day {$day}", 'answer' => ['quote' => 'yes'], 'value' => ['kind' => 'amount', 'value' => 5000, 'unit' => 'SAR'],
        'happened_at' => now()->subDays(30 - $day), 'made_by' => 'after_call', 'fingerprint' => ClientFact::fingerprint($topic, (string) $day, (string) json_encode($more)), ...$more];
}

it('gives the deal: the newest closed fact of each topic whose proof opens, and none while another value waits for the person', function () {
    $w = factsWorld();
    $door = oneDoor($w);
    $price = $door->saveTopic('website-price', 'price', ['en' => 'Website'], 'code');
    $date = $door->saveTopic('go-live', 'date', ['en' => 'Go live'], 'code');
    $fact = fn (string $topic, int $day, array $more = []): array => oneDoorDeal($w, $topic, $day, $more);
    $first = $door->addFact($fact($price, 1));
    $second = $door->addFact($fact($price, 9));
    $door->addFact($fact($price, 20, ['status' => 'offered', 'closed_by' => null, 'answer' => null]));
    $go = $door->addFact($fact($date, 5, ['kind' => 'date']));
    $deals = fn (): array => array_map(fn (array $row): string => $row['id'], $door->deal());

    // What was only offered replaces nothing, and neither does a deal about something else.
    expect($deals())->toBe([$price => $second, $date => $go])
        ->and(ClientFact::query()->findOrFail($first)->replaced_by)->toBe($second)
        ->and(ClientFact::query()->whereNotNull('replaced_at')->count())->toBe(1)
        // Read again: the same words of the same line are there already.
        ->and($door->addFact($fact($price, 9)))->toBeNull()
        ->and($door->saveTopic('website-price', 'scope', ['en' => 'Another name'], 'ai'))->toBe($price)
        ->and($door->topics()[1]['names'])->toBe(['en' => 'Website']);

    // A yes in a call that nobody read back: said earlier it changes nothing; the same value again neither.
    $accepted = ['status' => 'accepted', 'closed_by' => null];
    $less = ['value' => ['kind' => 'amount', 'value' => 4500, 'unit' => 'SAR']];
    $before = $door->addFact($fact($price, 4, [...$accepted, ...$less]));
    $again = $door->addFact($fact($price, 21, $accepted));
    expect($deals())->toBe([$price => $second, $date => $go])
        ->and(array_column($door->waiting(), 'id'))->toBe([$again, $before]);

    // Another value, said later: the old one is not sure any more, and the new one is no deal before the person says so.
    $later = $door->addFact($fact($price, 25, [...$accepted, ...$less]));
    expect($deals())->toBe([$date => $go])
        ->and($door->waiting()[0]['id'])->toBe($later)
        ->and($door->waiting())->toHaveCount(3)
        ->and(ClientFact::query()->findOrFail($second)->replaced_at)->toBeNull();
    ClientFact::query()->findOrFail($later)->update(['verdict' => 'not_important']);
    expect($deals())->toBe([$price => $second, $date => $go]);
    ClientFact::query()->findOrFail($later)->update(['verdict' => null]);
    $door->confirm((string) $later);
    expect($deals())->toBe([$price => $later, $date => $go])->and($door->waiting())->toHaveCount(2);

    // The call goes to Trash: no proof, no deal.
    CaptureSession::query()->findOrFail($w['session']->id)->delete();
    expect($door->deal())->toBe([])->and($door->facts())->toBe([])->and($door->waiting())->toBe([]);
});

it('lets the deal that was said last stand, whatever order the calls are read in, and brings no older one back', function (array $read, ?int $deal) {
    $w = factsWorld();
    $door = oneDoor($w);
    $topic = $door->saveTopic('website-price', 'price', ['en' => 'Website'], 'code');
    $ids = [];
    foreach ($read as [$day, $amount]) {
        $ids[$day] = $door->addFact(oneDoorDeal($w, $topic, $day, $amount === null ? ['status' => 'cancelled', 'value' => null] : ['value' => ['kind' => 'amount', 'value' => $amount, 'unit' => 'SAR']]));
    }
    $standing = ClientFact::query()->whereNull('replaced_at')->pluck('id')->all();

    expect(array_map(fn (array $row): mixed => $row['value']['value'], $door->deal()))->toBe($deal === null ? [] : [$topic => $deal])
        ->and($standing)->toBe([$ids[max(array_keys($ids))]]);

    // The newest one goes with its call: Madad is quiet. No older price comes back, also not from a call read after it.
    ClientFact::query()->findOrFail($standing[0])->delete();
    expect($door->deal())->toBe([]);
    $door->addFact(oneDoorDeal($w, $topic, 0, ['value' => ['kind' => 'amount', 'value' => 4000, 'unit' => 'SAR']]));
    expect($door->deal())->toBe([]);
})->with([
    'in their order' => [[[1, 5000], [20, 6000]], 6000],
    'the older call read last' => [[[20, 6000], [1, 5000]], 6000],
    'three of them, the middle one last' => [[[20, 6000], [1, 5000], [9, 5500]], 6000],
    'cancelled later' => [[[1, 5000], [20, null]], null],
    'cancelled later, the older call read last' => [[[20, null], [1, 5000]], null],
    'agreed again after it was cancelled' => [[[9, null], [20, 7000], [1, 5000]], 7000],
]);

it('takes a corrected value of the same moment in place of the one it corrects, and gives no weight to one the person marked', function () {
    $w = factsWorld();
    $door = oneDoor($w);
    $topic = $door->saveTopic('website-price', 'price', ['en' => 'Website'], 'code');
    $deal = oneDoorDeal($w, $topic, 9, ['start_ms' => 61_000, 'end_ms' => 62_000]);
    $wrong = $door->addFact($deal);
    $fixed = $door->addFact(['topic_id' => $topic, 'kind' => 'price', 'status' => 'agreed', 'closed_by' => 'user', 'quote' => '5,500', 'value' => ['kind' => 'amount', 'value' => 5500, 'unit' => 'SAR'],
        'source_type' => 'user', 'made_by' => 'user', 'happened_at' => $deal['happened_at'], 'confirmed_at' => now()]);
    expect($door->deal()[$topic]['id'])->toBe($fixed)->and(ClientFact::query()->findOrFail($wrong)->replaced_by)->toBe($fixed);

    // "Not important": it is no deal and takes no other one's place, also of a call that is read after it.
    $app = $door->saveTopic('app-price', 'price', ['en' => 'App'], 'code');
    $marked = $door->addFact(oneDoorDeal($w, $app, 9));
    ClientFact::query()->findOrFail($marked)->update(['verdict' => 'not_important']);
    expect($door->deal())->not->toHaveKey($app);
    $older = $door->addFact(oneDoorDeal($w, $app, 3));
    expect($door->deal()[$app]['id'])->toBe($older);

    // What the person types without a day counts from now.
    $typed = $door->addFact(['topic_id' => $topic, 'kind' => 'price', 'status' => 'agreed', 'closed_by' => 'user', 'quote' => '6,000', 'value' => ['kind' => 'amount', 'value' => 6000, 'unit' => 'SAR'], 'source_type' => 'user', 'made_by' => 'user']);
    expect($door->deal()[$topic]['id'])->toBe($typed);
});

it('makes a deal of what the person says is right, and lets it stand only when nothing was agreed after it', function () {
    $w = factsWorld();
    $door = oneDoor($w);
    $topic = $door->saveTopic('website-price', 'price', ['en' => 'Website'], 'code');
    $accepted = ['status' => 'accepted', 'closed_by' => null];
    [$offer, $early, $deal, $late] = array_map(fn (array $of): string => (string) $door->addFact(oneDoorDeal($w, $topic, $of[0], ['value' => ['kind' => 'amount', 'value' => $of[1], 'unit' => 'SAR'], ...$of[2]])),
        [[1, 4000, ['status' => 'offered', 'closed_by' => null, 'answer' => null]], [3, 4500, $accepted], [9, 5000, []], [20, 6000, $accepted]]);
    $row = fn (string $id): array => ClientFact::query()->findOrFail($id)->only(['status', 'closed_by', 'verdict', 'replaced_by']);

    // An offer that was heard right stays an offer, and an older yes is right too, but not what counts now.
    $door->confirm($offer);
    $door->confirm($early);
    expect($row($offer))->toBe(['status' => 'offered', 'closed_by' => null, 'verdict' => 'right', 'replaced_by' => null])
        ->and($row($early))->toBe(['status' => 'agreed', 'closed_by' => 'user', 'verdict' => 'right', 'replaced_by' => $deal])
        ->and($door->deal())->toBe([]); // Another value waits, said later.

    $door->confirm($late);
    expect($door->deal()[$topic]['id'])->toBe($late)
        ->and($door->deal()[$topic]['confirmed_at'])->not->toBeNull()
        ->and($row($deal))->toBe(['status' => 'agreed', 'closed_by' => 'read_back', 'verdict' => null, 'replaced_by' => $late]);

    // What was replaced stays so, also when the person says that it was right then, or when the later one goes.
    $door->confirm($deal);
    expect($door->deal()[$topic]['id'])->toBe($late);
    ClientFact::query()->findOrFail($late)->delete();
    $door->confirm($deal);
    expect($door->deal())->toBe([]);
});

it('is not sure of a deal while a later call waits to be read, and says how much is read', function (Closure $change, bool $sure, array $read) {
    $w = factsWorld();
    $door = oneDoor($w);
    factsSource($w);
    $topic = $door->saveTopic('website-price', 'price', ['en' => 'Website'], 'code');
    $w['deal'] = $door->addFact(oneDoorDeal($w, $topic, 1));
    $w['next'] = CaptureSession::factory()->create(['user_id' => $w['user']->id, 'client_id' => $w['client']->id, 'workspace_id' => $w['client']->workspace_id,
        'started_at' => now()->subDays(5), 'ended_at' => now()->subDays(5)->addMinutes(10)]);
    $w['words'] = factsTranscript($w['next']);
    $change($w);

    expect(array_keys($door->deal()))->toBe($sure ? [$topic] : [])
        ->and(array_slice($door->reading(), 0, 2))->toBe(['done' => $read[0], 'of' => $read[1]]);
})->with([
    'nobody read it' => [fn (array $w) => null, false, [1, 2]],
    'it waits' => [fn (array $w) => oneDoorNextSource($w, ['state' => 'waiting']), false, [1, 2]],
    'it is being read' => [fn (array $w) => oneDoorNextSource($w, ['state' => 'reading']), false, [1, 2]],
    'reading it failed' => [fn (array $w) => oneDoorNextSource($w, ['state' => 'failed']), false, [1, 2]],
    'it is still sent' => [fn (array $w) => $w['next']->update(['status' => 'uploading']), false, [1, 2]],
    'it is being written down' => [fn (array $w) => $w['next']->update(['status' => 'processing']), false, [1, 2]],
    'it is over and waits for the person to keep it' => [fn (array $w) => $w['next']->update(['status' => 'recording']), false, [1, 2]],
    'writing it down failed' => [function (array $w): void {
        $w['next']->update(['status' => 'failed']);
        $w['words']->update(['status' => 'failed', 'error_code' => 'provider_error']);
    }, false, [1, 2]],
    'only its sound was kept' => [function (array $w): void {
        $w['next']->update(['status' => 'audio_only']);
        $w['words']->delete();
    }, false, [1, 2]],
    'the person said "Right" while it ran' => [fn (array $w) => ClientFact::query()->findOrFail($w['deal'])->update(['verdict' => 'right', 'confirmed_at' => $w['next']->started_at->addMinutes(5)]), false, [1, 2]],
    'it was written down again after it was read' => [function (array $w): void {
        oneDoorNextSource($w);
        $w['words']->update(['kind' => 'previous']);
        factsTranscript($w['next']);
    }, false, [1, 2]],
    'it is read' => [fn (array $w) => oneDoorNextSource($w), true, [2, 2]],
    'it has nothing to read for facts' => [fn (array $w) => oneDoorNextSource($w, ['state' => 'skipped', 'reason' => 'no_speech']), true, [1, 1]],
    'it has no words' => [fn (array $w) => $w['words']->delete(), true, [1, 1]],
    'nothing could be heard in it' => [function (array $w): void {
        $w['next']->update(['status' => 'failed']);
        $w['words']->update(['status' => 'failed', 'error_code' => 'no_audio']);
    }, true, [1, 1]],
    'it runs now' => [fn (array $w) => $w['next']->update(['status' => 'recording', 'ended_at' => null]), true, [1, 1]],
    'it is in Trash' => [fn (array $w) => $w['next']->delete(), true, [1, 1]],
    'it began before the deal was made' => [fn (array $w) => $w['next']->update(['started_at' => now()->subDays(29)->subMinutes(20)]), true, [1, 2]],
    'the person said "Right" after it' => [fn (array $w) => oneDoor($w)->confirm($w['deal']), true, [1, 2]],
    'a paper waits, which makes no deal' => [function (array $w): void {
        oneDoorNextSource($w);
        $w['file']->update(['path' => 'x']);
    }, true, [2, 3]],
    'a paper is read' => [function (array $w): void {
        oneDoorNextSource($w);
        $w['file']->update(['path' => 'x']);
        factsSource($w, ['source_type' => 'document', 'capture_session_id' => null, 'transcript_id' => null, 'client_file_id' => $w['file']->id]);
    }, true, [3, 3]],
]);

/** @param  array<string, mixed>  $more */
function oneDoorNextSource(array $w, array $more = []): void
{
    factsSource($w, ['capture_session_id' => $w['next']->id, 'transcript_id' => $w['words']->id, 'happened_at' => $w['next']->started_at, ...$more]);
}

it('takes no deal from a document, a voice note or a web page, none from a call without the yes or without knowing who spoke, and none that nobody closed, in the class and in the database', function () {
    $w = factsWorld();
    $door = oneDoor($w);
    $yes = ['quote' => 'yes'];
    $of = [
        'document' => ['client_file_id' => $w['file']->id],
        'voice_note' => ['capture_session_id' => $w['session']->id, 'transcript_id' => $w['transcript']->id],
        'web' => ['source_url' => 'https://example.test/price'],
        'call' => ['capture_session_id' => $w['session']->id, 'transcript_id' => $w['transcript']->id],
        'user' => [],
    ];
    // Source, the other side's yes, who closed it, who said it.
    $never = [['document', $yes, 'user'], ['document', null, 'user'], ['document', $yes, 'read_back'], ['voice_note', $yes, 'user'], ['web', $yes, 'user'], ['call', null, 'user'], ['call', null, 'read_back'],
        ['call', $yes, 'user', null], ['call', $yes, 'read_back', null]];
    $cases = [];
    foreach (ClientFact::DEAL_STATUSES as $status) {
        foreach ([...$never, ['call', $yes, null], ['user', null, null]] as $case) {
            $cases[] = [$status, ...$case];
        }
    }
    foreach ([['document', $yes, null], ['voice_note', $yes, null], ['web', $yes, null], ['call', null, null], ['call', $yes, null, null]] as $case) {
        $cases[] = ['accepted', ...$case];
    }
    foreach ($cases as $case) {
        [$status, $source, $answer, $closedBy] = $case;
        $by = array_key_exists(4, $case) ? $case[4] : 'them';
        $what = "{$status} from {$source}, yes: ".($answer === null ? 'no' : 'yes').', closed by: '.($closedBy ?? 'nobody').', said by: '.($by ?? 'nobody knows');
        expect(fn () => $door->addFact(['kind' => 'price', 'status' => $status, 'closed_by' => $closedBy, 'said_by' => $by, 'happened_at' => now(), 'quote' => 'Agreed price 1,000 SAR', 'answer' => $answer, 'source_type' => $source, 'made_by' => 'import', ...$of[$source]]))
            ->toThrow(LogicException::class, null, $what);
        // Past the class, straight into the table: the database refuses it too.
        $row = ['id' => (string) Str::ulid(), 'client_id' => $w['client']->id, 'workspace_id' => $w['client']->workspace_id, 'user_id' => $w['user']->id, 'kind' => 'price', 'status' => $status,
            'closed_by' => $closedBy, 'said_by' => $by, 'quote' => 'x', 'answer' => $answer === null ? null : 'x', 'source_type' => $source, 'made_by' => 'import', ...$of[$source]];
        expect(fn () => DB::transaction(fn () => DB::table('client_facts')->insert($row)))->toThrow(QueryException::class, null, $what);
    }
    expect($cases)->toHaveCount(27)->and(DB::table('client_facts')->count())->toBe(0);

    // Said or offered on paper is a fact with its proof; a later change of its status is refused as well.
    $paper = $door->addFact(['kind' => 'price', 'status' => 'offered', 'quote' => 'Agreed price 1,000 SAR', 'source_type' => 'document', 'made_by' => 'import', ...$of['document']]);
    $call = ['kind' => 'price', 'quote' => 'five thousand', 'answer' => $yes, 'said_by' => 'them', 'happened_at' => now(), 'source_type' => 'call', 'made_by' => 'live', ...$of['call']];
    // A yes is words of the other side.
    foreach ([[], ['quote' => ''], ['quote' => '  '], ['quote' => '…'], ['quote' => 'Yes.', 'said_by' => 'them']] as $none) {
        expect(fn () => $door->addFact([...$call, 'status' => 'agreed', 'closed_by' => 'user', 'answer' => $none]))->toThrow(LogicException::class, null, (string) json_encode($none))
            ->and(fn () => $door->addFact([...$call, 'status' => 'accepted', 'answer' => $none]))->toThrow(LogicException::class, null, (string) json_encode($none));
    }
    expect(fn () => $door->addFact([...$call, 'status' => 'said', 'answer' => null, 'happened_at' => null]))->toThrow(LogicException::class);
    expect(fn () => DB::transaction(fn () => DB::table('client_facts')->where('id', $paper)->update(['status' => 'agreed', 'closed_by' => 'user'])))->toThrow(QueryException::class)
        ->and($door->deal())->toBe([])
        ->and($door->addFact([...$call, 'status' => 'accepted']))->not->toBeNull()
        ->and($door->addFact([...$call, 'status' => 'agreed', 'closed_by' => 'read_back']))->not->toBeNull()
        // The same words with the same standing are the same fact, whoever closed it; other words are another one.
        ->and($door->addFact([...$call, 'status' => 'agreed', 'closed_by' => 'user']))->toBeNull()
        ->and($door->addFact([...$call, 'quote' => 'five thousand for the website', 'status' => 'agreed', 'closed_by' => 'user']))->not->toBeNull()
        ->and($door->addFact(['kind' => 'price', 'status' => 'agreed', 'closed_by' => 'user', 'quote' => 'five thousand', 'source_type' => 'user', 'made_by' => 'user']))->not->toBeNull();
});
