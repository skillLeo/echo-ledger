<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreement;
use App\Models\ClientFact;
use App\Models\ClientFile;
use App\Models\ClientMemoryItem;
use App\Models\ClientRule;
use App\Models\ClientTopic;
use App\Models\Transcript;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\AccountEraser;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Projects\ProjectTree;
use App\Services\Workspaces\CurrentWorkspace;
use App\Services\Workspaces\WorkspaceEraser;
use App\Services\Workspaces\Workspaces;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/../Api/Support/client_workspace_helpers.php';

/*
| Facts with proof (People & projects): the new tables only add, every row keeps to one project and its maker, and
| everything goes with the project, the person, the workspace or the words it quotes. Invented people and words only.
*/

/** The migration of these tables, to take it away and bring it back inside a test. */
function factsMigration(): object
{
    return require database_path('migrations/2027_03_01_000001_create_client_facts_tables.php');
}

/**
 * A project of [$user] (a new person when null) with one finished call, its final transcript and one file.
 *
 * @param  array<string, mixed>  $project
 * @return array{user: User, client: Client, session: CaptureSession, transcript: Transcript, file: ClientFile}
 */
function factsWorld(?User $user = null, array $project = []): array
{
    $user ??= User::factory()->create();
    $client = Client::factory()->create(['user_id' => $user->id, 'name' => 'Invented Trading '.Str::random(6), ...$project]);
    $session = CaptureSession::factory()->create(['user_id' => $user->id, 'client_id' => $client->id, 'workspace_id' => $client->workspace_id]);

    return [
        'user' => $user,
        'client' => $client,
        'session' => $session,
        'transcript' => factsTranscript($session),
        'file' => ClientFile::query()->create([
            'workspace_id' => $client->workspace_id, 'user_id' => $user->id, 'client_id' => $client->id, 'name' => 'Quotation.pdf',
            'mime' => 'application/pdf', 'size_bytes' => 1200, 'status' => 'ready', 'pages' => 1, 'text' => "=== Page 1 ===\nWebsite 5,000 SAR",
        ]),
    ];
}

function factsTranscript(CaptureSession $session): Transcript
{
    return $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'en',
        'text' => 'x', 'segments' => [
            ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'The website is five thousand riyals'],
            ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 1500, 'end_ms' => 3000, 'text' => 'Yes, agreed'],
        ]]);
}

/** @param  array<string, mixed>  $attributes */
function factsFact(array $w, array $attributes = []): ClientFact
{
    return ClientFact::query()->create([
        'client_id' => $w['client']->id, 'kind' => 'price', 'value' => ['type' => 'amount', 'n' => 5000, 'unit' => 'SAR'],
        'status' => 'agreed', 'said_by' => 'me', 'speaker' => 'Me', 'source_type' => 'call', 'capture_session_id' => $w['session']->id,
        'transcript_id' => $w['transcript']->id, 'segment_index' => 0, 'start_ms' => 0, 'end_ms' => 1000, 'quote_start' => 15, 'quote_end' => 35,
        'quote' => 'five thousand riyals', 'answer' => ['segment_index' => 1, 'start_ms' => 1500, 'quote' => 'Yes, agreed'],
        'language' => 'en', 'happened_at' => now()->subDay(), 'made_by' => 'after_call', 'reader' => 'kf-1',
        ...$attributes,
    ]);
}

/** @param  array<string, mixed>  $attributes */
function factsDocumentFact(array $w, array $attributes = []): ClientFact
{
    return factsFact($w, ['source_type' => 'document', 'said_by' => null, 'speaker' => null, 'capture_session_id' => null, 'transcript_id' => null,
        'segment_index' => null, 'start_ms' => null, 'end_ms' => null, 'answer' => null, 'status' => 'said', 'client_file_id' => $w['file']->id,
        'page' => 1, 'line_ref' => 'P1:L1', 'quote' => 'Website 5,000 SAR', ...$attributes]);
}

function factsTopic(array $w, string $slug = 'website-price', string $kind = 'price'): ClientTopic
{
    return ClientTopic::query()->create(['client_id' => $w['client']->id, 'slug' => $slug, 'kind' => $kind,
        'names' => ['en' => 'Website', 'ar' => 'الموقع', 'ur' => 'ویب سائٹ'], 'made_by' => 'code']);
}

function factsRule(array $w, array $attributes = []): ClientRule
{
    return ClientRule::query()->create(['client_id' => $w['client']->id, 'kind' => 'price', 'op' => 'at_least',
        'value' => ['type' => 'amount', 'n' => 4321, 'unit' => 'SAR'], 'text' => 'Never below 4,321 riyals', ...$attributes]);
}

/** @param  array<string, mixed>  $attributes */
function factsAgreement(array $w, array $attributes = []): ClientAgreement
{
    return ClientAgreement::query()->create(['client_id' => $w['client']->id, 'capture_session_id' => $w['session']->id, 'status' => 'agreed',
        'points' => [['en' => 'Website: 5,000 SAR', 'ar' => 'الموقع: 5,000 ريال']], 'languages' => 'en,ar', 'agreed_at' => now(), ...$attributes]);
}

/**
 * Every kind of row for the project of [$w]: topics with a cover, facts from a call, a file, the web and the person
 * (one replaced by another), a rule and two versions of an agreement.
 *
 * @return array{topics: list<string>}
 */
function factsFill(array $w): array
{
    $everything = factsTopic($w, 'everything', 'scope');
    $site = factsTopic($w);
    $everything->cover($site);
    $v1 = factsAgreement($w);
    $v2 = factsAgreement($w, ['root_id' => $v1->id, 'previous_id' => $v1->id, 'version' => 2]);
    $new = factsFact($w, ['topic_id' => $site->id, 'agreement_id' => $v2->id, 'happened_at' => now()->subHour()]);
    factsFact($w, ['topic_id' => $site->id, 'agreement_id' => $v1->id, 'happened_at' => now()->subDays(9), 'replaced_at' => now(), 'replaced_by' => $new->id]);
    factsDocumentFact($w, ['topic_id' => $site->id]);
    factsFact($w, ['source_type' => 'web', 'capture_session_id' => null, 'transcript_id' => null, 'source_url' => 'https://example.test/vat', 'status' => 'said']);
    factsFact($w, ['source_type' => 'user', 'capture_session_id' => null, 'transcript_id' => null, 'made_by' => 'user', 'confirmed_at' => now()]);
    factsRule($w, ['topic_id' => $site->id]);

    return ['topics' => [$everything->id, $site->id]];
}

/** @return array<string, int> */
function factsCounts(string $clientId): array
{
    $topics = DB::table('client_topics')->where('client_id', $clientId)->pluck('id');

    return [
        'topics' => $topics->count(),
        'covers' => DB::table('client_topic_covers')->whereIn('topic_id', $topics)->count(),
        'facts' => DB::table('client_facts')->where('client_id', $clientId)->count(),
        'rules' => DB::table('client_rules')->where('client_id', $clientId)->count(),
        'agreements' => DB::table('client_agreements')->where('client_id', $clientId)->count(),
    ];
}

const FACTS_NONE = ['topics' => 0, 'covers' => 0, 'facts' => 0, 'rules' => 0, 'agreements' => 0];

/**
 * What the apps get for these addresses, and every old row of a project's tables (the new column left out).
 *
 * @param  list<string>  $urls
 * @return array<string, mixed>
 */
function factsAnswers(object $test, array $urls): array
{
    $answers = [];
    foreach ($urls as $url) {
        $response = $test->getJson($url);
        $answers[$url] = [$response->status(), $response->json()];
    }
    foreach (['clients', 'client_files', 'client_memory_items', 'client_keyterms', 'capture_sessions', 'transcripts', 'call_notes'] as $table) {
        $answers[$table] = DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => array_diff_key((array) $row, ['kind' => true]))->all();
    }

    return $answers;
}

describe('only adds', function () {
    it('gives old projects the same answers before the new tables, with them filled, and after a rollback', function () {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Changes the schema inside the test transaction (SQLite only); WorkspaceMigrationCycleTest takes it down and up on this driver.');
        }
        $this->freezeTime();
        [$this->device, $token] = $this->enroll(platform: 'android');
        $this->asToken($token);
        $migration = factsMigration();
        $migration->down();
        expect(Schema::hasTable('client_facts'))->toBeFalse()->and(Schema::hasColumn('clients', 'kind'))->toBeFalse();

        // Projects made while the tables did not exist: one with a subproject, memory, a file and a finished call.
        $project = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Invented Trading']);
        $child = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Phase two', 'parent_id' => $project->id]);
        ClientMemoryItem::query()->create(['workspace_id' => $project->workspace_id, 'client_id' => $project->id, 'kind' => 'decision', 'text' => 'Launch in spring', 'source_type' => 'user']);
        $session = clientCall($this, $project);
        $w = ['user' => User::query()->findOrFail($this->device->user_id), 'client' => $project, 'session' => $session,
            'transcript' => Transcript::query()->where('capture_session_id', $session->id)->sole(), 'file' => ClientFile::query()->create([
                'workspace_id' => $project->workspace_id, 'user_id' => $project->user_id, 'client_id' => $project->id, 'name' => 'Brief.pdf',
                'mime' => 'application/pdf', 'size_bytes' => 900, 'status' => 'ready', 'pages' => 1, 'text' => "=== Page 1 ===\nScope",
            ])];
        $urls = ['/api/clients', "/api/clients/{$project->id}/workspace", "/api/clients/{$project->id}/overview", "/api/clients/{$project->id}/bundle",
            "/api/clients/{$project->id}/rules", "/api/clients/{$project->id}/members", "/api/clients/{$child->id}/workspace", '/api/library'];
        $before = factsAnswers($this, $urls);
        expect($before['/api/clients'][0])->toBe(200)
            ->and($before["/api/clients/{$project->id}/workspace"][0])->toBe(200)
            ->and($before['/api/library'][0])->toBe(200);

        $migration->up();
        expect(factsAnswers($this, $urls))->toBe($before);

        factsFill($w);
        expect(factsAnswers($this, $urls))->toBe($before);

        $migration->down();
        expect(factsAnswers($this, $urls))->toBe($before)
            ->and(Schema::hasTable('client_topics'))->toBeFalse()
            ->and(Schema::hasTable('client_rules'))->toBeFalse();
        $migration->up();
    });
});

describe('one project and its maker', function () {
    it('takes the workspace and the maker from the project, whoever is signed in', function () {
        $w = factsWorld();
        $stranger = User::factory()->create();

        // A job runs with nobody signed in; a request may come from somebody signed in to another workspace.
        $quiet = factsFact($w);
        $signedIn = CurrentWorkspace::runAs($stranger->current_workspace_id, fn (): ClientFact => factsFact($w, ['segment_index' => 1]), $stranger->id);
        $topic = CurrentWorkspace::runAs($stranger->current_workspace_id, fn (): ClientTopic => factsTopic($w), $stranger->id);
        $rule = CurrentWorkspace::runAs($stranger->current_workspace_id, fn (): ClientRule => factsRule($w), $stranger->id);

        foreach (['client_facts' => [$quiet->id, $signedIn->id], 'client_topics' => [$topic->id], 'client_rules' => [$rule->id]] as $table => $ids) {
            foreach (DB::table($table)->whereIn('id', $ids)->get() as $row) {
                expect((int) $row->workspace_id)->toBe($w['client']->workspace_id, $table)->and((int) $row->user_id)->toBe($w['user']->id, $table);
            }
        }
    });

    it('refuses another workspace, another maker or a project that is not there', function () {
        $w = factsWorld();
        $other = User::factory()->create();

        expect(fn () => factsFact($w, ['user_id' => $other->id]))->toThrow(LogicException::class)
            ->and(fn () => factsFact($w, ['workspace_id' => $other->current_workspace_id]))->toThrow(LogicException::class)
            ->and(fn () => factsFact($w, ['client_id' => (string) Str::ulid()]))->toThrow(LogicException::class)
            ->and(fn () => factsTopic(['client' => new Client(['id' => (string) Str::ulid()])]))->toThrow(LogicException::class)
            ->and(DB::table('client_facts')->count())->toBe(0);
    });

    it('refuses a topic, recording, transcript, file, fact or agreement of another project', function () {
        $w = factsWorld();
        $o = factsWorld($w['user']);
        $cases = [
            ['topic_id' => factsTopic($o)->id],
            ['capture_session_id' => $o['session']->id],
            ['transcript_id' => $o['transcript']->id],
            ['replaced_by' => factsFact($o)->id],
            ['agreement_id' => factsAgreement($o)->id],
        ];
        foreach ($cases as $case) {
            expect(fn () => factsFact($w, $case))->toThrow(LogicException::class);
        }
        expect(fn () => factsDocumentFact($w, ['client_file_id' => $o['file']->id]))->toThrow(LogicException::class)
            ->and(fn () => factsRule($w, ['topic_id' => factsTopic($o, 'their-topic')->id]))->toThrow(LogicException::class)
            ->and(fn () => factsAgreement($w, ['capture_session_id' => $o['session']->id]))->toThrow(LogicException::class)
            ->and(fn () => factsAgreement($w, ['root_id' => factsAgreement($o)->id, 'version' => 2]))->toThrow(LogicException::class)
            ->and(fn () => factsAgreement($w, ['previous_id' => factsAgreement($o)->id, 'version' => 2]))->toThrow(LogicException::class)
            ->and(factsCounts($w['client']->id))->toBe(FACTS_NONE);
    });

    it("refuses a teammate's recording filed in a shared project", function () {
        $w = factsWorld();
        $teammate = User::factory()->create();
        $theirs = CaptureSession::factory()->create(['user_id' => $teammate->id, 'client_id' => $w['client']->id, 'workspace_id' => $w['client']->workspace_id]);

        expect(fn () => factsFact($w, ['capture_session_id' => $theirs->id, 'transcript_id' => factsTranscript($theirs)->id]))->toThrow(LogicException::class)
            ->and(fn () => factsAgreement($w, ['capture_session_id' => $theirs->id]))->toThrow(LogicException::class)
            ->and(factsCounts($w['client']->id))->toBe(FACTS_NONE);
    });

    it('never moves a row to another project or person, and other changes still work', function () {
        $w = factsWorld();
        $o = factsWorld($w['user']);
        $fact = factsFact($w);

        expect($fact->fresh()->proof_state)->toBe('ok')
            ->and(fn () => $fact->fresh()->update(['client_id' => $o['client']->id]))->toThrow(LogicException::class)
            ->and(fn () => $fact->fresh()->update(['user_id' => User::factory()->create()->id]))->toThrow(LogicException::class)
            ->and(fn () => factsTopic($w)->update(['client_id' => $o['client']->id]))->toThrow(LogicException::class);

        // The call moved to another file afterwards: the fact keeps its verdicts, but no longer opens there.
        CaptureSession::query()->whereKey($w['session']->id)->update(['client_id' => $o['client']->id]);
        $fact->fresh()->update(['verdict' => 'right', 'confirmed_at' => now()]);
        expect($fact->fresh()->verdict)->toBe('right')
            ->and(ClientFact::query()->ofProjectMaker($w['client'])->withOpenProof()->count())->toBe(0);
    });

    it('keeps to its fixed words and needs what opens its proof', function () {
        $w = factsWorld();
        $wrong = [['status' => 'maybe'], ['status' => 'kept'], ['kind' => 'salary'], ['said_by' => 'Client'], ['said_by' => 'rule'], ['outcome' => 'done'],
            ['source_type' => 'rule'], ['made_by' => 'model'], ['proof_state' => 'fine'], ['verdict' => 'wrong']];
        foreach ($wrong as $case) {
            expect(fn () => factsFact($w, $case))->toThrow(LogicException::class);
        }
        $noProof = [['transcript_id' => null], ['capture_session_id' => null, 'transcript_id' => null],
            ['source_type' => 'voice_note', 'transcript_id' => null], ['source_type' => 'web', 'capture_session_id' => null, 'transcript_id' => null]];
        foreach ($noProof as $case) {
            expect(fn () => factsFact($w, $case))->toThrow(LogicException::class);
        }
        expect(fn () => factsDocumentFact($w, ['client_file_id' => null]))->toThrow(LogicException::class)
            ->and(fn () => ClientTopic::query()->create(['client_id' => $w['client']->id, 'slug' => 'x', 'kind' => 'price', 'names' => ['en' => 'X'], 'made_by' => 'model']))->toThrow(LogicException::class)
            ->and(fn () => factsRule($w, ['op' => 'below']))->toThrow(LogicException::class)
            ->and(fn () => factsAgreement($w, ['status' => 'maybe']))->toThrow(LogicException::class)
            ->and(fn () => factsAgreement($w, ['client_answer' => 'no']))->toThrow(LogicException::class)
            ->and(factsCounts($w['client']->id))->toBe(FACTS_NONE);

        // Unknown side and a kept promise are allowed words.
        $promise = factsFact($w, ['kind' => 'promise', 'said_by' => null, 'status' => 'said', 'answer' => null]);
        $promise->update(['outcome' => 'kept', 'outcome_at' => now()]);
        expect($promise->fresh()->outcome)->toBe('kept');
    });

    it("reads only the file's own facts: never a parent's, a subproject's, another person's or another workspace's", function () {
        $w = factsWorld();
        $child = factsWorld($w['user'], ['parent_id' => $w['client']->id]);
        $other = factsWorld();
        $teammate = User::factory()->create();
        $mine = factsFact($w);
        $childs = factsFact($child);
        $theirs = factsFact($other);
        factsRule($w);
        factsTopic($w);
        factsAgreement($w);

        // Code without a signed-in person names the file: exactly its own rows.
        expect(ClientFact::query()->ofProjectMaker($w['client'])->pluck('id')->all())->toBe([$mine->id])
            ->and(ClientFact::query()->ofProjectMaker($child['client'])->pluck('id')->all())->toBe([$childs->id])
            ->and(ClientFact::query()->ofProjectMaker($other['client'])->pluck('id')->all())->toBe([$theirs->id]);

        // Signed in, a person sees only their own rows; a teammate of the same workspace sees none of them.
        $asOwner = fn (Closure $read) => CurrentWorkspace::runAs($w['client']->workspace_id, $read, $w['user']->id);
        $asTeammate = fn (Closure $read) => CurrentWorkspace::runAs($w['client']->workspace_id, $read, $teammate->id);
        expect($asOwner(fn () => ClientFact::query()->pluck('id')->sort()->values()->all()))->toBe(collect([$mine->id, $childs->id])->sort()->values()->all())
            ->and($asTeammate(fn () => ClientFact::query()->count() + ClientRule::query()->count() + ClientTopic::query()->count() + ClientAgreement::query()->count()))->toBe(0)
            ->and(CurrentWorkspace::runAs($other['client']->workspace_id, fn () => ClientFact::query()->pluck('id')->all(), $other['user']->id))->toBe([$theirs->id])
            ->and(CurrentWorkspace::runAs($other['client']->workspace_id, fn () => ClientRule::query()->count(), $other['user']->id))->toBe(0);
    });

    it('lets a topic hold only other topics of its own file', function () {
        $w = factsWorld();
        $o = factsWorld($w['user']);
        $everything = factsTopic($w, 'everything', 'scope');
        $site = factsTopic($w, 'website');
        $app = factsTopic($w, 'app');
        $everything->cover($site);
        $everything->cover($app);
        $everything->cover($site);

        expect($everything->covers()->pluck('client_topics.id')->sort()->values()->all())->toBe(collect([$site->id, $app->id])->sort()->values()->all())
            ->and(fn () => $everything->cover(factsTopic($o, 'website')))->toThrow(LogicException::class)
            ->and(fn () => $everything->cover($everything))->toThrow(LogicException::class)
            ->and(fn () => factsTopic($w, 'website'))->toThrow(UniqueConstraintViolationException::class);

        $site->delete();
        expect($everything->covers()->pluck('client_topics.id')->all())->toBe([$app->id]);
    });
});

describe('goes with what it belongs to', function () {
    it('leaves nothing when a project is deleted, and keeps the facts of the subprojects it moves up', function () {
        $w = factsWorld();
        $child = factsWorld($w['user'], ['parent_id' => $w['client']->id]);
        $filled = factsFill($w);
        factsFill($child);
        $childRows = factsCounts($child['client']->id);
        expect(factsCounts($w['client']->id))->toBe(['topics' => 2, 'covers' => 1, 'facts' => 5, 'rules' => 1, 'agreements' => 2]);

        app(ProjectTree::class)->delete($w['client']);

        expect(factsCounts($w['client']->id))->toBe(FACTS_NONE)
            ->and(DB::table('client_topic_covers')->whereIn('topic_id', $filled['topics'])->orWhereIn('covered_topic_id', $filled['topics'])->count())->toBe(0)
            ->and(factsCounts($child['client']->id))->toBe($childRows)
            ->and($child['client']->fresh()->parent_id)->toBeNull()
            ->and($w['session']->fresh()->client_id)->toBeNull();
    });

    it('goes with the person and with the workspace', function () {
        $a = factsWorld();
        factsFill($a);
        $b = factsWorld();
        factsFill($b);
        $c = factsWorld();
        factsFill($c);
        $kept = factsCounts($c['client']->id);

        app(AccountEraser::class)->erase($a['user']);
        // A workspace can be deleted while its owner keeps another one.
        app(Workspaces::class)->createFor($b['user'], 'Second');
        app(WorkspaceEraser::class)->erase(Workspace::query()->findOrFail($b['client']->workspace_id), $b['user']->fresh());

        expect(factsCounts($a['client']->id))->toBe(FACTS_NONE)
            ->and(factsCounts($b['client']->id))->toBe(FACTS_NONE)
            ->and(factsCounts($c['client']->id))->toBe($kept);
    });

    it('erases its facts with the words they quote, and keeps the agreement', function () {
        $w = factsWorld();
        $call = factsFact($w);
        $document = factsDocumentFact($w);
        $agreement = factsAgreement($w);

        // Emptying the bin and erasing a recording take its transcripts: the words quoted from it go with them.
        $w['session']->purgeMedia();
        expect(ClientFact::query()->find($call->id))->toBeNull()
            ->and(ClientFact::query()->find($document->id))->not->toBeNull();

        $w['session']->forceDelete();
        expect($agreement->fresh())->not->toBeNull()
            ->and($agreement->fresh()->capture_session_id)->toBeNull();

        app(ClientWorkspace::class)->deleteFile($w['file']);
        expect(ClientFact::query()->find($document->id))->toBeNull();
    });

    it('hides a fact whose call is in Trash or in another file, or whose words were read from a transcript put aside', function () {
        $w = factsWorld();
        $o = factsWorld($w['user']);
        $fact = factsFact($w);
        $open = fn (): array => ClientFact::query()->ofProjectMaker($w['client'])->withOpenProof()->pluck('id')->sort()->values()->all();
        expect($open())->toBe([$fact->id]);

        $w['session']->delete();
        expect($open())->toBe([]);
        $w['session']->restore();
        expect($open())->toBe([$fact->id]);

        $w['session']->update(['client_id' => $o['client']->id]);
        expect($open())->toBe([]);
        $w['session']->update(['client_id' => $w['client']->id]);

        $w['transcript']->update(['kind' => TranscriptKind::Previous]);
        expect($open())->toBe([]);
        $w['transcript']->update(['kind' => TranscriptKind::Final]);

        foreach (['waiting', 'changed', 'gone'] as $state) {
            $fact->update(['proof_state' => $state]);
            expect($open())->toBe([], $state);
        }
        $fact->update(['proof_state' => 'ok']);

        $document = factsDocumentFact($w);
        $web = factsFact($w, ['source_type' => 'web', 'capture_session_id' => null, 'transcript_id' => null, 'source_url' => 'https://example.test/vat', 'status' => 'said']);
        $own = factsFact($w, ['source_type' => 'user', 'capture_session_id' => null, 'transcript_id' => null, 'made_by' => 'user']);
        expect($open())->toBe(collect([$fact->id, $document->id, $web->id, $own->id])->sort()->values()->all());
    });

    it('never deletes a replaced fact or an earlier version with the one that replaced it', function () {
        $w = factsWorld();
        $old = factsFact($w, ['happened_at' => now()->subDays(10)]);
        $new = factsFact($w, ['happened_at' => now()->subDay(), 'value' => ['type' => 'amount', 'n' => 6000, 'unit' => 'SAR'], 'quote' => 'six thousand riyals']);
        $old->update(['replaced_at' => now(), 'replaced_by' => $new->id]);

        $new->delete();
        $old->refresh();
        // Replaced stays replaced: Madad stays quiet instead of bringing the old price back as the deal.
        expect($old->replaced_by)->toBeNull()
            ->and($old->replaced_at)->not->toBeNull()
            ->and(ClientFact::query()->ofProjectMaker($w['client'])->standing()->count())->toBe(0);

        $v1 = factsAgreement($w);
        $v2 = factsAgreement($w, ['root_id' => $v1->id, 'previous_id' => $v1->id, 'version' => 2]);
        expect(fn () => factsAgreement($w, ['root_id' => $v1->id, 'previous_id' => $v1->id, 'version' => 2]))->toThrow(UniqueConstraintViolationException::class);
        $v1->delete();
        expect($v2->fresh())->not->toBeNull()
            ->and($v2->fresh()->root_id)->toBeNull()
            ->and($v2->fresh()->previous_id)->toBeNull();
    });
});

describe('the deal', function () {
    it('is the newest agreed fact by when it was said, whatever order the calls were read in, never a newer offer', function () {
        $w = factsWorld();
        $topic = factsTopic($w);
        $deal = fn (): ?string => ClientFact::query()->ofProjectMaker($w['client'])->where('topic_id', $topic->id)->standing()->withOpenProof()->newestFirst()->value('id');

        // Read first, said later; read later (an old call taught afterwards), said earlier; then a newer offer.
        $later = factsFact($w, ['topic_id' => $topic->id, 'happened_at' => now()->subDays(2), 'value' => ['type' => 'amount', 'n' => 6000, 'unit' => 'SAR']]);
        $earlier = factsFact($w, ['topic_id' => $topic->id, 'happened_at' => now()->subDays(9)]);
        factsFact($w, ['topic_id' => $topic->id, 'status' => 'offered', 'happened_at' => now()->subHour(), 'answer' => null]);
        expect($deal())->toBe($later->id);

        $later->update(['verdict' => 'not_important']);
        expect($deal())->toBe($earlier->id);

        // The same moment: the later minute of the call wins.
        $sameTime = now()->subDays(9);
        $earlier->update(['happened_at' => $sameTime]);
        $laterMinute = factsFact($w, ['topic_id' => $topic->id, 'happened_at' => $sameTime, 'start_ms' => 60_000, 'end_ms' => 61_000]);
        expect($deal())->toBe($laterMinute->id);
    });
});

describe('private and secret', function () {
    it('keeps words, values, points and rules encrypted, and a rule private by default', function () {
        $w = factsWorld();
        $fact = factsFact($w, ['quote' => 'four thousand five hundred riyals', 'value' => ['type' => 'amount', 'n' => 4500, 'unit' => 'SAR'],
            'answer' => ['segment_index' => 1, 'quote' => 'yes that works']]);
        $rule = factsRule($w);
        $agreement = factsAgreement($w, ['points' => [['fact' => $fact->id, 'en' => 'Website 4,500 SAR']], 'lines' => ['yes' => ['quote' => 'yes that works']],
            'client_note' => 'the logo is extra']);

        $raw = json_encode([
            DB::table('client_facts')->where('id', $fact->id)->first(),
            DB::table('client_rules')->where('id', $rule->id)->first(),
            DB::table('client_agreements')->where('id', $agreement->id)->first(),
        ], JSON_UNESCAPED_UNICODE);
        foreach (['4500', '4,500', '4321', '4,321', 'riyals', 'thousand', 'yes that works', 'logo', 'Website', 'SAR'] as $plain) {
            expect($raw)->not->toContain($plain);
        }
        expect($fact->fresh()->value['n'])->toBe(4500)
            ->and($fact->fresh()->answer['quote'])->toBe('yes that works')
            ->and($rule->fresh()->text)->toBe('Never below 4,321 riyals')
            ->and($rule->fresh()->private)->toBeTrue()
            ->and($agreement->fresh()->client_note)->toBe('the logo is extra');
    });

    it('gives the same fact the same keyed fingerprint, and keeps it once per file', function () {
        $parts = ['call', 'session', 'seg:4', 'website-price', 'five thousand riyals'];
        $print = ClientFact::fingerprint(...$parts);
        expect($print)->toBe(ClientFact::fingerprint(...$parts))
            ->toHaveLength(64)
            ->not->toBe(hash('sha256', implode("\u{1F}", $parts)))
            ->not->toBe(ClientFact::fingerprint('call', 'session', 'seg:5', 'website-price', 'five thousand riyals'));
        $key = config('app.key');
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        expect(ClientFact::fingerprint(...$parts))->not->toBe($print);
        config(['app.key' => $key]);

        $w = factsWorld();
        $o = factsWorld($w['user']);
        factsFact($w, ['fingerprint' => $print]);
        expect(fn () => factsFact($w, ['fingerprint' => $print]))->toThrow(UniqueConstraintViolationException::class);
        factsFact($o, ['fingerprint' => $print]);
        expect(DB::table('client_facts')->where('fingerprint', $print)->count())->toBe(2);
    });

    it('does not change the project, so devices sync nothing new', function () {
        $w = factsWorld();
        $before = $w['client']->fresh()->updated_at;
        $this->travel(5)->minutes();

        $topic = factsTopic($w);
        factsFact($w, ['topic_id' => $topic->id]);
        factsRule($w);
        factsAgreement($w);

        expect($w['client']->fresh()->updated_at->equalTo($before))->toBeTrue();
    });

    it('shows the admin no topic, fact, rule or agreement', function () {
        $words = ['ClientTopic', 'ClientFact', 'ClientRule', 'ClientAgreement', 'client_topics', 'client_topic_covers', 'client_facts', 'client_rules', 'client_agreements'];
        $found = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Filament/Admin'), FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';
            foreach ($words as $word) {
                if (str_contains($code, $word)) {
                    $found[] = $file->getFilename().': '.$word;
                }
            }
        }

        expect($found)->toBe([]);
    });
});
