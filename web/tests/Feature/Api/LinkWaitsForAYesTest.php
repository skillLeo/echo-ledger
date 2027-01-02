<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Enums\WorkspaceRole;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\FilingRule;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ConsoleUploads;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\ShareLinks;
use App\Services\Workspaces\Workspaces;
use App\Stt\Audio\AudioPrep;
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

it('shows it only when both say yes: the project whose link is opened, and the one it is in', function () {
    $folder = Client::factory()->create([...$this->mine, 'name' => 'Website', 'parent_id' => $this->project->id]);
    $deep = linkReady($this, ($this->send)(['client_id' => $folder->id]));
    $links = array_map($this->link, [$this->top, $this->project, $folder]);
    $say = fn (?string $top, ?string $project, ?string $in) => array_map(fn (Client $of, ?string $at) => $of->forceFill(['link_yes_at' => $at])->save(), [$this->top, $this->project, $folder], [$top, $project, $in]);
    $yes = now()->toDateTimeString();

    // A yes above and none in the folder; one in the folder and none above; both, and the one in between says nothing.
    foreach ([[[$yes, $yes, null], [false, false, false]], [[null, null, $yes], [false, false, true]], [[$yes, null, $yes], [true, false, true]], [[$yes, $yes, $yes], [true, true, true]]] as [$said, $shown]) {
        $say(...$said);
        expect(linksThatShow($this, $links, $deep))->toBe($shown);
    }
});

it('gives a yes to the folders a project has at that moment, and a stop takes only its own', function () {
    $folder = Client::factory()->create([...$this->mine, 'name' => 'Website', 'parent_id' => $this->project->id]);
    $deep = linkReady($this, ($this->send)(['client_id' => $folder->id]));
    $links = array_map($this->link, [$this->top, $this->project, $folder]);
    ($this->yes)($this->project)->assertOk();
    expect(linksThatShow($this, $links, $deep))->toBe([false, true, true])->and($this->top->fresh()->link_yes_at)->toBeNull();

    ($this->yes)($this->project, false)->assertOk();
    expect(linksThatShow($this, $links, $deep))->toBe([false, false, true])->and($folder->fresh()->link_yes_at)->not->toBeNull();
});

it('opens nothing of a folder that comes later under a yes, chosen for everything or moved in, until it is asked', function (string $how) {
    $links = array_map($this->link, [$this->top, $this->project]);
    ($this->yes)($this->top)->assertOk();
    $later = Client::factory()->create([...$this->mine, 'name' => 'Shop', 'parent_id' => $how === 'new' ? $this->project->id : null]);
    $before = linkReady($this, ($this->send)(['client_id' => $later->id]));
    if ($how !== 'new') {
        $how !== 'moved in, with a yes of its own' ?: ($this->yes)($later)->assertOk();
        $this->asToken($this->token)->patchJson("/api/clients/{$later->id}", ['parent_id' => $this->project->id])->assertOk();
    }
    $call = linkReady($this, ($this->send)(['client_id' => $later->id]));

    foreach ([$before, $call] as $id) {
        expect(linksThatShow($this, $links, $id))->toBe([false, false]);
    }
    // The app that chooses it for everything hears that there is a link and no yes; above, that two are not shown.
    $members = fn (Client $of) => $this->asToken($this->token)->getJson("/api/clients/{$of->id}/members")->assertOk();
    expect($members($later)->assertJsonPath('link_yes', false)->assertJsonPath('link_waits', 2)->json('links'))->toHaveCount(2);
    $members($this->top)->assertJsonPath('link_yes', true)->assertJsonPath('link_waits', 2);

    ($this->yes)($later)->assertOk();
    expect(linksThatShow($this, $links, $call))->toBe([true, true]);
})->with(['new', 'moved in', 'moved in, with a yes of its own']);

it('ends the yes of a project that gets another parent, and of its folders, and no other', function (string $way) {
    $moving = Client::factory()->create([...$this->mine, 'name' => 'Private', 'parent_id' => $way === 'its folder is deleted' ? $this->project->id : null]);
    $below = Client::factory()->create([...$this->mine, 'name' => 'Below', 'parent_id' => $moving->id]);
    $deep = Client::factory()->create([...$this->mine, 'name' => 'Deep', 'parent_id' => $way === 'moved' ? $below->id : $moving->id]); // four levels at most
    $all = [$this->top, $moving, $below, $deep];
    foreach ([$this->top, $this->project, $moving] as $each) {
        ($this->yes)($each)->assertOk();
    }
    $has = fn (): array => array_map(fn (Client $of): bool => $of->fresh()->link_yes_at !== null, $all);
    $patch = fn (array $with) => $this->asToken($this->token)->patchJson("/api/clients/{$moving->id}", $with);

    // Another name is no other place, and a move that is refused moves nothing.
    $patch(['name' => 'Private 2', 'parent_id' => $moving->parent_id])->assertOk();
    $patch(['parent_id' => $below->id])->assertUnprocessable();
    expect($has())->toBe([true, true, true, true]);

    $way === 'moved' ? $patch(['parent_id' => $this->top->id])->assertOk() : $this->asToken($this->token)->deleteJson("/api/clients/{$this->project->id}")->assertOk();
    expect($moving->fresh()->parent_id)->toBe($this->top->id)->and($has())->toBe([true, false, false, false]);
    // Moved and said yes in one request: said for the new place.
    $patch(['parent_id' => null, 'link_yes' => true])->assertOk()->assertJsonPath('data.link_yes', true);
})->with(['moved', 'its folder is deleted']);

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

it('says how many wait in the project and its folders, and whether there is a yes', function () {
    $folder = Client::factory()->create([...$this->mine, 'name' => 'Website', 'parent_id' => $this->project->id]);
    ($this->send)(['client_id' => $this->project->id]);
    ($this->send)(['client_id' => $folder->id]);
    ($this->send)(['client_id' => $this->project->id, 'client_picked' => true]);
    $binned = ($this->send)(['client_id' => $this->project->id]);
    CaptureSession::acrossPeople()->findOrFail($binned)->delete();
    $members = fn (Client $of) => $this->asToken($this->token)->getJson("/api/clients/{$of->id}/members")->assertOk();

    $members($this->project)->assertJsonPath('link_yes', false)->assertJsonPath('link_waits', 2);
    $members($folder)->assertJsonPath('link_waits', 1);
    $members($this->top)->assertJsonPath('link_waits', 2);
    ($this->yes)($this->project)->assertOk();
    $members($this->project)->assertJsonPath('link_yes', true)->assertJsonPath('link_waits', 0);
    // What its own link doesn't show now: above there is no yes, so none of them; the folder got one with the project.
    $members($this->top)->assertJsonPath('link_yes', false)->assertJsonPath('link_waits', 2);
    $members($folder)->assertJsonPath('link_yes', true)->assertJsonPath('link_waits', 0);
});

it('tells an app whether there is something to ask about when a link is made', function () {
    $asks = fn (Client $of) => $this->asToken($this->token)->getJson("/api/clients/{$of->id}/members")->assertOk()->json('link_asks');
    ($this->send)(['client_id' => $this->project->id, 'client_picked' => true]);
    expect($asks($this->project))->toBeFalse();
    // A caller or a rule may bring one, to it or to a folder below.
    FilingRule::query()->create([...$this->mine, 'client_id' => $this->project->id, 'kind' => 'title', 'value' => 'Acme', 'match_value' => 'acme']);
    expect($asks($this->project))->toBeTrue()->and($asks($this->top))->toBeTrue();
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
