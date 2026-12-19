<?php

declare(strict_types=1);

use App\Exceptions\ApiError;
use App\Jobs\BuildAssistPrepJob;
use App\Jobs\ReadAssistPrepItemJob;
use App\Models\AssistLibraryFile;
use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\AssistUsage;
use App\Models\Device;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Assist\AssistPrepBuild;
use App\Services\Assist\AssistPrepWork;
use App\Services\Assist\AssistRecords;
use App\Services\Assist\PrepLimits;
use App\Services\Documents\DocumentText;
use App\Services\Storage\StorageMeter;
use App\Services\Workspaces\WorkspaceEraser;
use App\Services\Workspaces\Workspaces;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/prep_helpers.php';

uses(ApiClient::class);

/*
 * Get ready's guards (V23-14): one build at a time, a few reads waiting, the month's budget before every model call,
 * deletes that win over a running build, files that are what they say, storage that counts them, atomic voice notes,
 * and a preparation that keeps only what the person gave.
 */

beforeEach(function () {
    assistRelaySetUp();
    Storage::fake('recordings');
});

/** @return array{0: mixed, 1: string, 2: Device} */
function safePrep(object $test, string $plan = 'pro'): array
{
    $device = assistPerson($plan);
    $api = (fn () => $this->api(Fx::token($device)))->call($test);
    $id = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview', 'my_name' => 'Ayesha'])->json('id');
    $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'job', 'text' => 'Sales Executive at Mehran Foods, Faisalabad. About 40 shops on one route.'])->assertCreated();

    return [$api, $id, $device];
}

function spendPrep(Device $device, float $usd): void
{
    AssistUsage::query()->create(['assist_session_id' => null, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id,
        'suggestion_id' => 'spent-'.uniqid(), 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'mode' => 'light', 'kind' => 'prep_read',
        'cost_usd' => $usd, 'occurred_at' => now()]);
}

function runPushed(string $job): void
{
    foreach (Queue::pushed($job) as $pushed) {
        $pushed->handle(app(AssistPrepWork::class));
    }
}

it('refuses a second Get ready or a correction while one is being built, and a build of another prep meanwhile', function () {
    Queue::fake();
    fakePrepAi();
    [$api, $id, $device] = safePrep($this);

    $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202)->assertJsonPath('prep.status', 'building');
    $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(409)->assertJsonPath('code', 'prep_building');
    $api->postJson("/api/assist/preps/{$id}/correct", ['text' => 'It was 40 shops.'])->assertStatus(409)->assertJsonPath('code', 'prep_building');
    $other = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview'])->json('id');
    $api->postJson("/api/assist/preps/{$other}/prepare", [])->assertStatus(429)->assertJsonPath('code', 'prep_busy')->assertJsonPath('limit', 'queued_builds');
    Queue::assertPushed(BuildAssistPrepJob::class, 1);

    // A build whose job was lost doesn't hold the prep for ever.
    $this->travel(11)->minutes();
    $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202);
});

it('checks the month\'s budget just before the build\'s model call, and before every read', function () {
    Queue::fake();
    $ai = fakePrepAi();
    [$api, $id, $device] = safePrep($this);
    $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202);
    $photo = $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => prepPhoto()], ['Accept' => 'application/json'])->assertCreated()->json('id');

    // Spent past Pro's 2 dollars while both waited on the queue.
    spendPrep($device, 2.5);
    runPushed(BuildAssistPrepJob::class);
    runPushed(ReadAssistPrepItemJob::class);

    expect($ai->calls)->toBe([], 'no model was asked')
        ->and($api->getJson("/api/assist/preps/{$id}")->json('prep'))->toMatchArray(['status' => 'failed', 'error' => 'budget_exhausted'])
        ->and(AssistPrepItem::query()->withoutGlobalScopes()->findOrFail($photo))->status->toBe('failed')
        ->and(AssistPrepItem::query()->withoutGlobalScopes()->findOrFail($photo)->error)->toBe('budget_exhausted');
});

it('keeps at most three files waiting to be read per person', function () {
    Queue::fake();
    fakePrepAi();
    [$api, $id] = safePrep($this);
    for ($i = 0; $i < 3; $i++) {
        $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => prepPhoto()], ['Accept' => 'application/json'])->assertCreated();
    }

    $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'extra', 'file' => prepPhoto()], ['Accept' => 'application/json'])
        ->assertStatus(429)->assertJsonPath('code', 'prep_busy')->assertJsonPath('limit', 'queued_reads');
    $api->post('/api/assist/library', ['file' => prepPhoto()], ['Accept' => 'application/json'])->assertStatus(429);
    expect(AssistPrepItem::query()->withoutGlobalScopes()->where('kind', 'file')->count())->toBe(3);
});

it('throttles Get ready and uploads per person by name', function () {
    Queue::fake();
    fakePrepAi();
    config(['assist_prep.per_minute.upload' => 2]);
    [$api, $id] = safePrep($this);
    $text = fn () => UploadedFile::fake()->createWithContent('n.txt', 'Field sales to shops.');

    $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => $text()], ['Accept' => 'application/json'])->assertCreated();
    $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => $text()], ['Accept' => 'application/json'])->assertCreated();
    $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => $text()], ['Accept' => 'application/json'])->assertStatus(429);
});

it('writes nothing back when the prep is deleted during its build', function () {
    $ai = fakePrepAi();
    [$api, $id] = safePrep($this);
    $ai->duringBuild = function () use ($id): void {
        AssistRecords::erasePrep(AssistPrep::query()->withoutGlobalScopes()->findOrFail($id));
    };

    $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202);

    $prep = AssistPrep::query()->withoutGlobalScopes()->withTrashed()->findOrFail($id);
    expect($prep->trashed())->toBeTrue()
        ->and($prep->prep_result)->toBeNull()->and($prep->prep_pack)->toBeNull()
        ->and($prep->prep_status)->toBe('none')->and($prep->title)->toBeNull();
});

it('shows a read that failed for good as unreadable', function () {
    Queue::fake();
    fakePrepAi();
    [$api, $id] = safePrep($this);
    $photo = $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => prepPhoto()], ['Accept' => 'application/json'])->json('id');

    (new ReadAssistPrepItemJob($photo))->failed(new RuntimeException('timed out'));

    expect(AssistPrepItem::query()->withoutGlobalScopes()->findOrFail($photo))->status->toBe('failed')
        ->and(AssistPrepItem::query()->withoutGlobalScopes()->findOrFail($photo)->error)->toBe('file_unreadable');
});

it('refuses a file whose first bytes are not what its name says', function () {
    $ai = fakePrepAi();
    [$api, $id] = safePrep($this);
    $send = fn (string $name, string $bytes) => $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => UploadedFile::fake()->createWithContent($name, $bytes)], ['Accept' => 'application/json']);

    $send('cv.pdf', '<html><body>not a pdf</body></html>')->assertStatus(422)->assertJsonPath('code', 'file_type_not_supported');
    $send('cv.png', '<?php echo "hi";')->assertStatus(422)->assertJsonPath('code', 'file_type_not_supported');
    $send('cv.docx', "%PDF-1.4\n")->assertStatus(422)->assertJsonPath('code', 'file_type_not_supported');
    $send('notes.txt', "MZ\0\0\x90binary")->assertStatus(422)->assertJsonPath('code', 'file_type_not_supported');
    expect(AssistPrepItem::query()->withoutGlobalScopes()->where('kind', 'file')->count())->toBe(0)->and($ai->calls)->toBe([]);
});

it('reads Word and text before storing anything, and answers a code when it can\'t', function () {
    fakePrepAi();
    [$api, $id] = safePrep($this);
    $send = fn (string $name, string $bytes) => $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => UploadedFile::fake()->createWithContent($name, $bytes)], ['Accept' => 'application/json']);

    // A zip that names word/document.xml but is broken.
    $send('cv.docx', "PK\x03\x04broken word/document.xml")->assertStatus(422)->assertJsonPath('code', 'file_unreadable');
    $send('empty.txt', "  \n ")->assertStatus(422)->assertJsonPath('code', 'file_unreadable');
    // A Word body that unpacks past its cap.
    $path = tempnam(sys_get_temp_dir(), 'docx');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('word/document.xml', str_repeat('a', DocumentText::MAX_WORD_BODY_BYTES + 10));
    $zip->close();
    $send('huge.docx', (string) file_get_contents($path))->assertStatus(422)->assertJsonPath('code', 'file_too_large');
    unlink($path);

    expect(AssistPrepItem::query()->withoutGlobalScopes()->where('kind', 'file')->count())->toBe(0)
        ->and(Storage::disk('recordings')->allFiles())->toBe([]);
});

it('makes a long bubble\'s digest on the prep queue, never in the request', function () {
    Queue::fake();
    $ai = fakePrepAi();
    config(['assist_prep.digest_over_tokens' => 10]);
    [$api, $id] = safePrep($this);

    $item = $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'job', 'file' => UploadedFile::fake()->createWithContent('long.txt', str_repeat('Field sales to shops. ', 200))], ['Accept' => 'application/json'])
        ->assertCreated()->json();

    expect($item['status'])->toBe('ready')->and($ai->calls)->toBe([]);
    Queue::assertPushed(ReadAssistPrepItemJob::class, fn (ReadAssistPrepItemJob $job): bool => $job->digest && $job->id === $item['id']);
    runPushed(ReadAssistPrepItemJob::class);
    expect(AssistPrepItem::query()->withoutGlobalScopes()->findOrFail($item['id'])->digest)->toStartWith('Digest: ');
});

it('reads a long PDF in parts, counting its pages with qpdf, not from the model', function () {
    $ai = fakePrepAi();
    $ai->pages = 1;
    config(['assist_prep.pdf_part_pages' => 10]);
    [$api, $id] = safePrep($this);

    $item = $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => prepPdf(25)], ['Accept' => 'application/json'])->assertCreated()->json();

    expect(collect($ai->calls)->where('call', 'pdf'))->toHaveCount(3)
        ->and($item['pages'])->toBe(25)
        ->and(AssistUsage::query()->where('assist_prep_id', $id)->where('kind', 'prep_read')->count())->toBe(3);
});

it('keeps at most five files in one box', function () {
    fakePrepAi();
    [$api, $id] = safePrep($this);
    $text = fn (int $i) => UploadedFile::fake()->createWithContent("n{$i}.txt", "Field sales to shops {$i}.");
    for ($i = 0; $i < 5; $i++) {
        $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => $text($i)], ['Accept' => 'application/json'])->assertCreated();
    }

    $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => $text(6)], ['Accept' => 'application/json'])
        ->assertStatus(403)->assertJsonPath('code', 'limit_reached')->assertJsonPath('limit', 'files_per_box');
    $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'extra', 'file' => $text(7)], ['Accept' => 'application/json'])->assertCreated();
});

it('counts prep files and saved CVs in the person\'s storage, added and deleted', function () {
    fakePrepAi();
    [$api, $id, $device] = safePrep($this);
    $used = fn (): int => (int) User::query()->whereKey($device->user_id)->value('used_bytes');
    $before = $used();

    $item = $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => UploadedFile::fake()->createWithContent('cv.txt', str_repeat('x', 5000))], ['Accept' => 'application/json'])->json('id');
    $cv = $api->post('/api/assist/library', ['file' => UploadedFile::fake()->createWithContent('cv.md', str_repeat('y', 3000))], ['Accept' => 'application/json'])->json('id');
    expect($used())->toBe($before + 8000)
        ->and(app(StorageMeter::class)->count($device->user_id)['total'])->toBe($before + 8000);

    $api->deleteJson("/api/assist/preps/{$id}/items/{$item}")->assertNoContent();
    $api->deleteJson("/api/assist/library/{$cv}")->assertNoContent();
    expect($used())->toBe($before);
});

it('erases a workspace\'s preps with their files, and keeps the person\'s saved CVs', function () {
    fakePrepAi();
    $owner = Fx::user();
    $team = app(Workspaces::class)->createFor($owner, 'Team');
    $prep = AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $team->id, 'user_id' => $owner->id, 'meeting_type' => 'interview',
        'hint_level' => 'natural', 'mode' => 'balanced', 'language_help' => 'off']);
    $work = app(AssistPrepWork::class);
    $item = $work->addFile($prep, 'cv', UploadedFile::fake()->createWithContent('cv.txt', 'Field sales to shops.'));
    $cv = $work->addLibraryFile($team->id, $owner->id, UploadedFile::fake()->createWithContent('cv.txt', 'My CV.'));
    Storage::disk('recordings')->assertExists((string) $item->path);

    app(WorkspaceEraser::class)->erase($team->fresh(), $owner->fresh());

    expect(Workspace::query()->find($team->id))->toBeNull()
        ->and(AssistPrep::query()->withoutGlobalScopes()->withTrashed()->find($prep->id))->toBeNull()
        ->and(AssistPrepItem::query()->withoutGlobalScopes()->count())->toBe(0);
    Storage::disk('recordings')->assertMissing((string) $item->path);
    $kept = AssistLibraryFile::query()->withoutGlobalScopes()->findOrFail($cv->id);
    expect($kept->workspace_id)->toBeNull()->and($kept->text)->toBe('My CV.');
    Storage::disk('recordings')->assertExists((string) $kept->path);
});

it('takes the last voice note once when two are added at the same time, and never gives one back', function () {
    $voice = fakePrepVoice();
    [$api, $id, $device] = safePrep($this, 'free');
    $limits = app(PrepLimits::class);
    // Two requests that both read the prep with 2 of its 3 voice notes used.
    $first = AssistPrep::query()->withoutGlobalScopes()->findOrFail($id);
    AssistPrep::query()->withoutGlobalScopes()->whereKey($id)->update(['voice_notes_added' => 2]);
    $second = AssistPrep::query()->withoutGlobalScopes()->findOrFail($id);
    $first->voice_notes_added = 2;

    $limits->reserveVoiceNote($first);
    expect(fn () => $limits->reserveVoiceNote($second))->toThrow(ApiError::class);
    expect(AssistPrep::query()->withoutGlobalScopes()->findOrFail($id)->voice_notes_added)->toBe(3)
        ->and($limits->voiceNotesThisMonth($device->user_id))->toBe(1, 'the refused one took nothing');

    // Through the API: a second note arriving while the first is being heard can't take the same last slot.
    $other = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview'])->json('id');
    AssistPrep::query()->withoutGlobalScopes()->whereKey($other)->update(['voice_notes_added' => 2]);
    $inner = null;
    $voice->whileHearing = function () use (&$inner, $other, $limits, $voice): void {
        $voice->whileHearing = null;
        try {
            $limits->reserveVoiceNote(AssistPrep::query()->withoutGlobalScopes()->findOrFail($other)->forceFill(['voice_notes_added' => 2]));
            $inner = 'taken';
        } catch (ApiError $e) {
            $inner = $e->apiCode();
        }
    };
    $note = $api->post("/api/assist/preps/{$other}/items/voice", ['section' => 'extra', 'audio' => prepAudio()], ['Accept' => 'application/json'])->assertCreated()->json('id');
    expect($inner)->toBe('limit_reached');

    // Deleting notes gives none back, in the prep or in the month.
    $month = $limits->voiceNotesThisMonth($device->user_id);
    $api->deleteJson("/api/assist/preps/{$other}/items/{$note}")->assertNoContent();
    $api->deleteJson("/api/assist/preps/{$other}")->assertNoContent();
    expect($limits->voiceNotesThisMonth($device->user_id))->toBe($month);
});

it('takes no voice note for audio refused before the engine is asked', function () {
    $voice = fakePrepVoice();
    [$api, $id, $device] = safePrep($this, 'free');
    $limits = app(PrepLimits::class);

    $api->post("/api/assist/preps/{$id}/items/voice", ['section' => 'extra', 'audio' => UploadedFile::fake()->createWithContent('n.m4a', 'not audio')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('code', 'voice_type_not_supported');
    $api->post("/api/assist/preps/{$id}/items/voice", ['section' => 'extra', 'audio' => prepAudio('long.m4a', 'LONG')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('code', 'voice_too_long');
    expect($limits->voiceNotesThisMonth($device->user_id))->toBe(0)->and($voice->paths)->toBe([]);
});

it('keeps no employer, client or person the model made up', function () {
    $input = ['parts' => [['label' => '[My CV]', 'text' => 'Ayesha Khan. Sales, 2 years at Qureshi Textiles, Faisalabad. About 40 shops.']], 'my_name' => 'Ayesha'];
    $data = [...prepInterviewResult(),
        'summary' => 'Interview at Engro Foods for sales.',
        'company' => 'Engro Foods', 'counterpart' => 'Mr Bilal', 'title' => 'Sales role at Qureshi Textiles',
        'role' => 'Sales in Faisalabad', 'project' => 'Route of 45 shops',
        'questions' => [
            ['q' => 'Tell me about yourself.', 'why' => 'The opener.', 'answer' => "I'm Ayesha. For 2 years I've sold for Qureshi Textiles.", 'type' => 'intro'],
            ['q' => 'Why leave?', 'why' => 'Motive.', 'answer' => 'I sold for Unilever before that.', 'type' => 'motive'],
        ],
        'strengths' => [['text' => 'Route sales', 'evidence' => 'About 40 shops'], ['text' => 'Key accounts', 'evidence' => 'Handled Metro Cash for 3 years']],
    ];

    $clean = AssistPrepBuild::clean($data, $input);

    expect($clean['summary'])->toBe('')->and($clean['company'])->toBe('')->and($clean['counterpart'])->toBe('')
        ->and($clean['project'])->toBe('', 'a number nobody gave')
        ->and($clean['title'])->toBe('Sales role at Qureshi Textiles')->and($clean['role'])->toBe('Sales in Faisalabad')
        ->and(collect($clean['questions'])->pluck('q')->all())->toBe(['Tell me about yourself.'])
        ->and($clean['strengths'])->toHaveCount(1);
    // A correction's words count as the person's own.
    expect(AssistPrepBuild::clean($data, $input, [], 'The company is Engro Foods.')['company'])->toBe('Engro Foods');
});

it('reads Urdu and Arabic digits as numbers, and cuts the opening at a sentence end', function () {
    expect(AssistPrepBuild::numbersIn('تنخواہ ۴۵۰۰۰ اور ٢٥٪'))->toBe(['45000', '25'])
        ->and(AssistPrepBuild::numbersIn('45,000'))->toBe(['45000']);
    $clean = AssistPrepBuild::clean([...prepInterviewResult(), 'summary' => 'تنخواہ ۴۵۰۰۰ ہے'], ['parts' => [['text' => 'Salary 45000.']]]);
    expect($clean['summary'])->toBe('تنخواہ ۴۵۰۰۰ ہے');

    $long = 'Hi everyone, quick update. '.str_repeat('Login is done and tested. ', 12).'And the rest follows';
    $cut = AssistPrepBuild::cutAtSentence($long, 60);
    expect($cut)->toEndWith('.')->and(count(preg_split('/\s+/', $cut)))->toBeLessThanOrEqual(60);
});

it('copies only the bubbles that were read', function () {
    Queue::fake();
    fakePrepAi();
    [$api, $id] = safePrep($this);
    $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => prepPhoto()], ['Accept' => 'application/json'])->assertCreated();

    $copy = $api->postJson("/api/assist/preps/{$id}/copy")->assertCreated()->json();

    expect(collect($copy['items'])->pluck('status')->all())->toBe(['ready'])->and($copy['items'][0]['kind'])->toBe('text');
});

it('marks a ready preparation stale when its bubbles or Me\'s name change, from a stored count', function () {
    fakePrepAi();
    [$api, $id] = safePrep($this);
    $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202);
    expect($api->getJson('/api/assist/preps')->json('data.0.prep.status'))->toBe('ready');

    $api->patchJson("/api/assist/preps/{$id}", ['my_name' => 'Ayesha Khan'])->assertOk();
    expect($api->getJson('/api/assist/preps')->json('data.0.prep.status'))->toBe('stale');
    $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202);
    $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'extra', 'text' => 'Notice period one month.'])->assertCreated();
    expect($api->getJson("/api/assist/preps/{$id}")->json('prep.status'))->toBe('stale');
});
