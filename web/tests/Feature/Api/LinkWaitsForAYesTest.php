<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Enums\WorkspaceRole;
use App\Jobs\MakeAutoTitleJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\FilingRule;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ConsoleUploads;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\ShareLinks;
use App\Services\TranscriptStore;
use App\Services\Workspaces\Workspaces;
use App\Stt\Audio\AudioPrep;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Deletions\Support\BulkQueries;

require_once __DIR__.'/Support/request_submission_helpers.php';

uses(InteractsWithDeviceApi::class);

/*
 * docs/API.md "What comes into a project by itself". A project's share link opens what a person put into the project.
 * What came by itself (the project an app files everything in, a caller, a rule, a request link) is in the project too, and
 * waits: no link opens it before the project's maker said yes. An app that doesn't say how the project was chosen is taken
 * for the second kind.
 */

beforeEach(function () {
    Queue::fake();
    [$this->device, $this->token] = $this->enroll(platform: 'macos');
    $this->mine = ['user_id' => $this->device->user_id, 'workspace_id' => $this->device->workspace_id];
    $this->top = Client::factory()->create([...$this->mine, 'name' => 'Mehran Foods']);
    $this->project = Client::factory()->create([...$this->mine, 'name' => 'Acme', 'parent_id' => $this->top->id]);
    $this->link = fn (Client $of): string => (string) parse_url(app(ShareLinks::class)
        ->make($of, ['audience' => 'public', 'include_audio' => true, 'allow_download' => true, 'expires_at' => null], null)['url'], PHP_URL_PATH);
    $this->send = fn (array $with = []): string => (string) $this->asToken($this->token)->createSession(random_bytes(600), ['source_app' => 'phone_call', ...$with])->assertCreated()->json('session.id');
    $this->yes = fn (Client $to, bool $yes = true) => $this->asToken($this->token)->patchJson("/api/clients/{$to->id}", ['link_yes' => $yes]);
});

/** A finished recording with its sound and words, as [$id] is once it is uploaded. */
function linkReady(object $test, string $id): string
{
    $session = CaptureSession::acrossPeople()->findOrFail($id);
    DB::table('capture_sessions')->where('id', $id)->update(['status' => SessionStatus::Completed->value]);
    $session->recordings()->delete();
    $test->makeReadyRecording($session, Fixtures::audio(1000));
    $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => 'x',
        'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'The price is ours alone.']]]);

    return $id;
}

/** What a stranger gets of the recording [$id] under the link [$path]: in the list, then the answers of its page, its sound and its download. */
function linkShows(object $test, string $path, string $id): array
{
    app('auth')->forgetGuards();
    $stranger = $test->withHeaders(['Authorization' => '']);

    return [str_contains((string) $stranger->get($path)->assertOk()->getContent(), $id),
        ...array_map(fn (string $part): int => $stranger->get("{$path}/{$id}{$part}")->getStatusCode(), ['', '/audio', '/download'])];
}

/** The voice note of a message that somebody sends through a request link of the project. */
function linkMessage(object $test): string
{
    config(['echoledger.max_chunk_bytes' => 256 * 1024]);
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$test->device->user_id]);
    app()->instance(AudioPrep::class, new AudioPrep(app(SettingsRepository::class), fn (array $args): array => [0, 'time=00:00:12.00']));
    ownerLink($test, withProject: true);

    return (string) CaptureSession::acrossPeople()->where('request_submission_id', ownerSend($test)->id)->sole()->id;
}

const LINK_OPENS = [true, 200, 200, 200];
const LINK_IS_SHUT = [false, 404, 404, 404];

/** Every way into the project: [whether a person picked it for this one recording, the way]. */
function waysIntoAProject(): array
{
    $finish = fn (object $t, string $id, array $with): string => (string) $t->asToken($t->token)->postJson("/api/sessions/{$id}/finish", ['ended_at' => now()->toIso8601String(), 'duration_ms' => 60_000,
        'artifacts' => [Fixtures::artifact(random_bytes(600))], ...$with])->assertOk()->json('session.id');
    $upload = fn (object $t, array $with): string => (string) app(ConsoleUploads::class)->start($t->device->user, $t->device->workspace_id,
        ['name' => 'Weekly plan.mp3', 'size' => 900, 'sha256' => hash('sha256', random_bytes(8)), 'type' => 'audio/mpeg', ...$with], 1024 * 1024)['recording']->capture_session_id;
    $rule = fn (object $t, string $kind, string $value) => FilingRule::query()->create([...$t->mine, 'client_id' => $t->project->id, 'kind' => $kind, 'value' => $value, 'match_value' => $value]);

    return [
        'the project an app files everything in, or an older app' => [false, fn (object $t): string => ($t->send)(['client_id' => $t->project->id])],
        'the same with captions during the call' => [false, fn (object $t): string => $finish($t, $t->asToken($t->token)->openSession(['client_id' => $t->project->id]), [])],
        'the same, sent once more at the end' => [false, fn (object $t): string => $finish($t, $t->asToken($t->token)->openSession(['client_id' => $t->project->id]), ['client_id' => $t->project->id])],
        'an import of a phone, which says nothing more' => [false, function (object $t): string {
            $t->device->forceFill(['platform' => 'android'])->save();

            return ($t->send)(['client_id' => $t->project->id, 'skip_duplicate' => true]);
        }],
        'a caller who is a contact' => [false, function (object $t): string {
            $t->project->contacts()->create(['name' => 'Sara', 'phone' => '+923001234567']);

            return ($t->send)(['caller' => ['number' => '0300 1234567', 'source' => 'phone']]);
        }],
        'a caller with the project\'s name' => [false, fn (object $t): string => ($t->send)(['caller' => ['name' => 'Acme', 'source' => 'whatsapp_notification']])],
        'a rule for an app' => [false, function (object $t) use ($rule): string {
            $rule($t, 'app', 'zoom');

            return ($t->send)(['source_app' => 'zoom']);
        }],
        'a rule for a title, on the website' => [false, function (object $t) use ($rule, $upload): string {
            $rule($t, 'title', 'weekly');

            return $upload($t, []);
        }],
        'a request link' => [false, function (object $t): string {
            $url = $t->asToken($t->token)->postJson('/api/request-links', ['title' => 'Send me your files', 'client_id' => $t->project->id])->assertCreated()->json('data.url');
            app('auth')->forgetGuards();
            $t->withHeaders(['Authorization' => ''])->postJson(parse_url($url, PHP_URL_PATH).'/files', ['name' => 'note.mp3', 'size' => 900, 'sha256' => str_repeat('a', 64), 'type' => 'audio/mpeg'])->assertCreated();

            return (string) CaptureSession::acrossPeople()->where('client_id', $t->project->id)->sole()->id;
        }],

        'a message through a request link' => [false, fn (object $t): string => linkMessage($t)],
        'a message through a request link, moved by hand' => [true, function (object $t): string {
            $id = linkMessage($t);
            $submission = CaptureSession::acrossPeople()->find($id)->request_submission_id;
            foreach ([$t->top->id, $t->project->id] as $to) {
                ownerApi($t)->postJson("/api/request-submissions/{$submission}/move", ['client_id' => $to])->assertOk();
            }

            return $id;
        }],

        'picked, as the app says' => [true, fn (object $t): string => ($t->send)(['client_id' => $t->project->id, 'client_picked' => true])],
        'picked when the call was over' => [true, fn (object $t): string => $finish($t, $t->asToken($t->token)->openSession(['client_id' => $t->project->id]), ['client_id' => $t->project->id, 'client_picked' => true])],
        'picked when it began, and sent once more at the end' => [true, fn (object $t): string => $finish($t, $t->asToken($t->token)->openSession(['client_id' => $t->project->id, 'client_picked' => true]), ['client_id' => $t->project->id])],
        'an import of a computer, whose window asks for the project' => [true, fn (object $t): string => ($t->send)(['client_id' => $t->project->id, 'skip_duplicate' => true])],
        'an upload on the website into the project' => [true, fn (object $t): string => $upload($t, ['client_id' => $t->project->id])],
        'moved by hand' => [true, function (object $t): string {
            $t->asToken($t->token)->patchJson('/api/sessions/'.($id = ($t->send)()), ['client_id' => $t->project->id])->assertOk();

            return $id;
        }],
        'moved by hand with others' => [true, function (object $t): string {
            $t->asToken($t->token)->postJson('/api/sessions/bulk', ['ids' => [$id = ($t->send)()], 'action' => 'move', 'client_id' => $t->project->id])->assertOk();

            return $id;
        }],
        'came by itself, then the same project was confirmed' => [true, function (object $t): string {
            $t->asToken($t->token)->patchJson('/api/sessions/'.($id = ($t->send)(['client_id' => $t->project->id])), ['client_id' => $t->project->id])->assertOk();

            return $id;
        }],
        'came by itself, then confirmed with others' => [true, function (object $t): string {
            $t->asToken($t->token)->postJson('/api/sessions/bulk', ['ids' => [$id = ($t->send)(['client_id' => $t->project->id])], 'action' => 'move', 'client_id' => $t->project->id])->assertOk();

            return $id;
        }],
    ];
}

it('puts it into the project, and opens it under a link only when a person picked the project', function (bool $isPicked, Closure $way) {
    $id = linkReady($this, $way($this));
    expect(CaptureSession::acrossPeople()->find($id)->client_id)->toBe($this->project->id);

    // A link of the project, and one of the project above, whether they are made before or after.
    foreach ([$this->project, $this->top] as $of) {
        expect(linkShows($this, ($this->link)($of), $id))->toBe($isPicked ? LINK_OPENS : LINK_IS_SHUT);
    }
})->with(waysIntoAProject());

it('does the same when the link was open before', function (array $with, array $shows) {
    $links = [($this->link)($this->project), ($this->link)($this->top)];
    $id = linkReady($this, ($this->send)(['client_id' => $this->project->id, ...$with]));

    expect(linkShows($this, $links[0], $id))->toBe($shows)->and(linkShows($this, $links[1], $id))->toBe($shows);
})->with(['by itself' => [[], LINK_IS_SHUT], 'picked' => [['client_picked' => true], LINK_OPENS]]);

it('opens both what came before and what comes later after one yes, for every link of the project, and keeps the yes', function () {
    $before = linkReady($this, ($this->send)(['client_id' => $this->project->id]));
    $link = ($this->link)($this->project);
    ($this->yes)($this->project)->assertOk()->assertJsonPath('data.link_yes', true);
    $later = linkReady($this, ($this->send)(['caller' => ['name' => 'Acme', 'source' => 'contacts']]));

    foreach ([$before, $later] as $id) {
        expect(linkShows($this, $link, $id))->toBe(LINK_OPENS)->and(linkShows($this, ($this->link)($this->project), $id))->toBe(LINK_OPENS);
    }
});

it('shuts all of it at once when the yes is taken back, and leaves what a person put there', function () {
    $picked = linkReady($this, ($this->send)(['client_id' => $this->project->id, 'client_picked' => true]));
    $itself = linkReady($this, ($this->send)(['client_id' => $this->project->id]));
    $link = ($this->link)($this->project);
    ($this->yes)($this->project)->assertOk();
    expect(linkShows($this, $link, $itself))->toBe(LINK_OPENS);

    ($this->yes)($this->project, false)->assertOk()->assertJsonPath('data.link_yes', false);
    expect(linkShows($this, $link, $itself))->toBe(LINK_IS_SHUT)->and(linkShows($this, $link, $picked))->toBe(LINK_OPENS);
});

/** Which links show the recording [$id] now: each all of it, or nothing of it. */
function linksThatShow(object $test, array $links, string $id): array
{
    return array_map(function (string $link) use ($test, $id): bool {
        $shows = linkShows($test, $link, $id);
        expect($shows)->toBeIn([LINK_OPENS, LINK_IS_SHUT]);

        return $shows === LINK_OPENS;
    }, $links);
}

it('never shows what is in a folder under a link of a project above, whatever yes stands anywhere', function (string $how) {
    $make = fn (string $name, ?Client $in): Client => Client::factory()->create([...$this->mine, 'name' => $name, 'parent_id' => $in?->id]);
    $folder = $make('Website', $how === 'moved in' ? null : $this->project);
    $links = array_map($this->link, [$this->top, $this->project, $folder]);
    if ($how === 'made before the yes' || $how === 'moved in') {
        array_map(fn (Client $of) => ($this->yes)($of)->assertOk(), [$this->top, $this->project]);
    }
    $waits = linkReady($this, ($this->send)(['client_id' => $folder->id]));
    $picked = linkReady($this, ($this->send)(['client_id' => $folder->id, 'client_picked' => true]));
    if ($how === 'moved in') {
        ($this->yes)($folder)->assertOk();
        $this->asToken($this->token)->patchJson("/api/clients/{$folder->id}", ['parent_id' => $this->project->id])->assertOk()->assertJsonPath('data.link_yes', true);
    }

    // Each yes and each stop, in every combination: only the folder's own yes opens it, and only its own link.
    foreach (range(0, 7) as $n) {
        foreach ([$this->top, $this->project, $folder] as $bit => $of) {
            ($this->yes)($of, ($n & (1 << $bit)) !== 0)->assertOk();
        }
        expect(linksThatShow($this, $links, $waits))->toBe([false, false, $n >= 4])
            ->and(array_map(fn (Client $of): bool => $of->fresh()->link_yes_at !== null, [$this->top, $this->project, $folder]))->toBe([($n & 1) !== 0, ($n & 2) !== 0, $n >= 4]);
    }
    // What a person put there is shown by every link, as before.
    expect(linksThatShow($this, $links, $picked))->toBe([true, true, true]);
})->with(['made before the yes', 'chosen before the yes', 'moved in']);

it('takes no yes for a project that is only being made', function () {
    $this->asToken($this->token)->postJson('/api/clients', ['name' => 'New', 'link_yes' => true])->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
    expect(Client::acrossPeople()->where('name', 'New')->exists())->toBeFalse();
});

it('takes the yes of the project\'s maker alone, and it counts for no other person\'s project', function () {
    $other = User::factory()->create();
    $team = Workspace::query()->findOrFail($this->device->workspace_id);
    app(Workspaces::class)->addMember($team, $other, WorkspaceRole::Admin);
    app(Workspaces::class)->switchTo($other, $team);
    [$theirs, $token] = $this->enroll($other->fresh(), platform: 'windows');
    $theirs->forceFill(['workspace_id' => $team->id])->save();
    $acme = Client::factory()->create(['user_id' => $other->id, 'workspace_id' => $team->id, 'name' => 'Acme']);
    $mine = linkReady($this, ($this->send)(['client_id' => $this->project->id]));

    $this->asToken($token)->patchJson("/api/clients/{$this->project->id}", ['link_yes' => true])->assertNotFound()->assertJsonPath('code', 'client_not_found');
    $this->asToken($token)->patchJson("/api/clients/{$acme->id}", ['link_yes' => true])->assertOk();
    expect(linkShows($this, ($this->link)($this->project), $mine))->toBe(LINK_IS_SHUT)->and($this->project->fresh()->link_yes_at)->toBeNull();

    // And mine opens nothing of theirs.
    ($this->yes)($this->project)->assertOk();
    $this->asToken($token)->patchJson("/api/clients/{$acme->id}", ['link_yes' => false])->assertOk();
    $their = linkReady($this, (string) $this->asToken($token)->createSession(random_bytes(600), ['client_id' => $acme->id])->assertCreated()->json('session.id'));
    expect(linkShows($this, ($this->link)($acme), $their))->toBe(LINK_IS_SHUT)->and(linkShows($this, ($this->link)($this->project), $mine))->toBe(LINK_OPENS);
});

it('leaves what was in a project before this under its link', function () {
    $id = linkReady($this, ($this->send)(['client_id' => $this->project->id]));
    // A row from before says nothing of how it came: stored again without the mark, it gets what the new column gives.
    $row = (array) DB::table('capture_sessions')->where('id', $id)->first();
    $row['client_ref'] = 'from-before';
    $row['id'] = strtolower((string) Str::ulid());
    unset($row['link_waits']);
    DB::table('capture_sessions')->insert($row);

    expect(linkShows($this, ($this->link)($this->project), linkReady($this, $row['id'])))->toBe(LINK_OPENS);
});

it('says how many wait in the project itself, and whether there is a yes', function () {
    $folder = Client::factory()->create([...$this->mine, 'name' => 'Website', 'parent_id' => $this->project->id]);
    ($this->send)(['client_id' => $this->project->id]);
    ($this->send)(['client_id' => $folder->id]);
    ($this->send)(['client_id' => $this->project->id, 'client_picked' => true]);
    $binned = ($this->send)(['client_id' => $this->project->id]);
    CaptureSession::acrossPeople()->findOrFail($binned)->delete();
    $members = fn (Client $of) => $this->asToken($this->token)->getJson("/api/clients/{$of->id}/members")->assertOk();

    // Its own only: what its yes opens.
    $members($this->project)->assertJsonPath('link_yes', false)->assertJsonPath('link_waits', 1);
    $members($folder)->assertJsonPath('link_waits', 1);
    $members($this->top)->assertJsonPath('link_waits', 0)->assertJsonPath('link_asks', false);
    ($this->yes)($this->project)->assertOk();
    $members($this->project)->assertJsonPath('link_yes', true)->assertJsonPath('link_waits', 0);
    $members($folder)->assertJsonPath('link_yes', false)->assertJsonPath('link_waits', 1);
});

it('tells an app whether there is something to ask about when a link is made', function () {
    $asks = fn (Client $of) => $this->asToken($this->token)->getJson("/api/clients/{$of->id}/members")->assertOk()->json('link_asks');
    ($this->send)(['client_id' => $this->project->id, 'client_picked' => true]);
    expect($asks($this->project))->toBeFalse();
    // A caller or a rule may bring one. To a folder is that folder's question.
    FilingRule::query()->create([...$this->mine, 'client_id' => $this->project->id, 'kind' => 'title', 'value' => 'Acme', 'match_value' => 'acme']);
    expect($asks($this->project))->toBeTrue()->and($asks($this->top))->toBeFalse();
    FilingRule::query()->delete();
    expect($asks($this->project))->toBeFalse();
    ($this->send)(['client_id' => $this->project->id]);
    expect($asks($this->project))->toBeTrue();
    ($this->yes)($this->project);
    expect($asks($this->project))->toBeFalse();
});

/*
| Red here? You added a way a recording gets into a project. Through the model it waits for the yes unless you say that a
| person picked the project for this one recording. So this list holds only who says so, and the queries that change a
| project without the model. Add yours with a word on who picked it, or leave the mark alone.
*/
it('knows everybody who says that a person picked the project, and every query that sets one', function () {
    $says = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
        $times = preg_match_all('/->pickProject\(|[\'"]link_waits[\'"]\s*=>|->link_waits\s*=[^=]/', (string) file_get_contents((string) $file));
        if ($times > 0) {
            $says[str_replace(app_path().'/', '', (string) $file)] = $times;
        }
    }

    expect($says)->toEqual(array_map(count(...), [
        'Console/Commands/ReviewSample.php' => ['the sample that a reviewer opens'],
        'Http/Controllers/Api/ProjectMembersController.php' => ['how many wait, for the apps'],
        'Models/CaptureSession.php' => ['no project, or picked', 'everything else waits', 'its type'],
        'Services/ConsoleUploads.php' => ['picked in the upload window', 'the same for a file sent again'],
        'Services/LibraryOrganiser.php' => ['moved or confirmed by hand', 'the same for many at once'],
        'Services/Projects/ProjectTree.php' => ['its project is deleted: back to the Inbox'],
        'Services/SessionLifecycle.php' => ['the app says it (`client_picked`)', 'the same when it is finished'],
        'Services/Sharing/RequestLinks.php' => ['a request link: it waits'],
        'Services/Sharing/RequestSubmissionChanges.php' => ['a message moved by hand'],
        'Services/Sharing/RequestSubmissionFiling.php' => ['a request link: it waits, unless the message was moved by hand'],
        'Services/Sharing/Teammates.php' => ['saved from a teammate into the person\'s own project'],
    ]))->and(BulkQueries::changing(['client_id']))->toEqual(array_map(count(...), [
        'Filament/Resources/CaptureSessions/Pages/ViewCaptureSession.php: client_id' => ['LibraryOrganiser picks it', 'the same'],
        'Models/CaptureSession.php: client_id' => ['the call\'s file follows its recording'],
        'Services/Projects/ProjectTree.php: client_id' => ['to the Inbox, without the mark'],
    ]));
});

/** The ways a recording is over, with "No project" picked on its card: what goes out beside the rest. */
dataset('over', [
    'the end of one whose captions put it into the project' => [fn (object $t, array $with): string => noProjectFinish($t, $t->asToken($t->token)->openSession(['client_id' => $t->project->id, 'source_app' => 'zoom']), $with)],
    'the end of one that was in no project' => [fn (object $t, array $with): string => noProjectFinish($t, $t->asToken($t->token)->openSession(['source_app' => 'zoom']), $with)],
    'one that is made when it is over' => [fn (object $t, array $with): string => ($t->send)(['source_app' => 'zoom', ...$with])],
    'one that is made again, for its answer got lost' => [function (object $t, array $with): string {
        $id = $t->asToken($t->token)->openSession(['client_ref' => 'lost-answer', 'client_id' => $t->project->id, 'source_app' => 'zoom']);
        $t->asToken($t->token)->createSession(random_bytes(600), ['client_ref' => 'lost-answer', 'source_app' => 'zoom', ...$with])->assertOk()->assertJsonPath('session.id', $id);

        return $id;
    }],
]);

/** What would file it into the project by itself. */
dataset('filers', [
    'its caller is a contact' => [function (object $t): array {
        $t->project->contacts()->create(['name' => 'Sara', 'phone' => '+923001234567', 'language' => 'ur']);

        return ['caller' => ['name' => 'Sara', 'number' => '0300 1234567', 'source' => 'phone']];
    }],
    'its caller has the project\'s name' => [fn (object $t): array => ['caller' => ['name' => 'Acme', 'source' => 'whatsapp_notification']]],
    'a rule for its title' => [fn (object $t): array => noProjectRule($t, 'title', 'weekly') + ['title' => 'Weekly call']],
    'a rule for its app' => [fn (object $t): array => noProjectRule($t, 'app', 'zoom')],
]);

/** @param  array<string, mixed>  $with */
function noProjectFinish(object $test, string $id, array $with): string
{
    $test->asToken($test->token)->postJson("/api/sessions/{$id}/finish", ['ended_at' => now()->toIso8601String(), 'duration_ms' => 60000, 'artifacts' => [Fixtures::artifact(random_bytes(600))], ...$with])->assertOk();

    return $id;
}

/** @return array<string, mixed> */
function noProjectRule(object $test, string $kind, string $value): array
{
    FilingRule::query()->create([...$test->mine, 'client_id' => $test->project->id, 'kind' => $kind, 'value' => $value, 'match_value' => $value]);

    return [];
}

it('leaves it in no project when a person picked none, whoever called and whatever rule fits', function (Closure $over, Closure $filer) {
    $with = $filer($this);
    ($this->yes)($this->project)->assertOk();
    $link = ($this->link)($this->project);

    $id = $over($this, ['client_id' => null, 'client_picked' => true, ...$with]);

    $session = CaptureSession::acrossPeople()->find($id);
    expect([$session->client_id, $session->filed_by, $session->link_waits])->toBe([null, null, false])
        // Who called is kept all the same.
        ->and($session->caller_name)->toBe($with['caller']['name'] ?? null)
        ->and($session->caller_number)->toBe($with['caller']['number'] ?? null)
        ->and($session->speaker_names['Client'] ?? null)->toBe($with['caller']['name'] ?? null)
        ->and($session->language)->toBe(isset($with['caller']['number']) ? 'ur' : null)
        ->and(linkShows($this, $link, linkReady($this, $id)))->toBe(LINK_IS_SHUT);
})->with('over')->with('filers');

it('files it as before when nobody says that a person picked no project', function (array $says, Closure $filer) {
    $with = $filer($this);
    $id = ($this->send)([...$with, 'source_app' => 'zoom', ...$says]);
    expect(CaptureSession::acrossPeople()->find($id)->client_id)->toBe($this->project->id);

    $id = noProjectFinish($this, $this->asToken($this->token)->openSession(['source_app' => 'zoom']), [...$with, ...$says]);
    expect(CaptureSession::acrossPeople()->find($id)->client_id)->toBe($this->project->id);
})->with([
    'only null, as the computer app always sends it' => [['client_id' => null]],
    'null, and not picked' => [['client_id' => null, 'client_picked' => false]],
    'an import that says nothing more' => [['client_id' => null, 'skip_duplicate' => true]],
])->with('filers');

it('says nothing with the mark alone: the recording stays where its captions put it, or is filed as before', function () {
    noProjectRule($this, 'app', 'zoom');
    foreach ([$this->top->id => $this->top->id, $this->project->id => null] as $is => $was) {
        $id = noProjectFinish($this, $this->asToken($this->token)->openSession(['client_id' => $was, 'source_app' => 'zoom']), ['client_picked' => true]);
        expect(CaptureSession::acrossPeople()->find($id)->client_id)->toBe($is);
    }
});

/* Nothing files a recording later, so the choice needs no column of its own. Red here? Something files one later now. */
it('stays in no project when its end is sent again and its transcript is made', function (Closure $filer) {
    $says = ['client_id' => null, 'client_picked' => true, ...$filer($this)];
    $id = noProjectFinish($this, $this->asToken($this->token)->openSession(['client_id' => $this->project->id, 'source_app' => 'zoom']), $says);
    noProjectFinish($this, $id, ['client_id' => null, ...array_diff_key($says, ['client_picked' => true])]);

    $session = CaptureSession::acrossPeople()->find($id);
    $session->recordings()->delete();
    $this->makeReadyRecording($session, Fixtures::audio(1000));
    $session->update(['status' => SessionStatus::Processing]);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Pending, 'language' => 'en']);
    app(TranscriptStore::class)->complete($transcript, new NormalizedTranscript('The weekly call with Acme.', [new Segment(1, 'Client', 0, 3000, 'The weekly call with Acme.')], 'en'));
    app()->call([new MakeAutoTitleJob($id), 'handle']);

    expect($session->refresh()->status)->toBe(SessionStatus::Completed)
        ->and([$session->client_id, $session->filed_by])->toBe([null, null]);
})->with('filers');
