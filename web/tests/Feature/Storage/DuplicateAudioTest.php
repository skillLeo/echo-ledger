<?php

declare(strict_types=1);

use App\Enums\RecordingRole;
use App\Enums\UploadStatus;
use App\Http\Controllers\Api\RecordingController;
use App\Models\CaptureSession;
use App\Models\Recording;
use App\Models\User;
use App\Services\Accounts\AccountEraser;
use App\Services\ChunkedUploadService;
use App\Services\FastPath;
use App\Services\RecordingIngestor;
use App\Services\Storage\AudioBin;
use App\Services\Storage\FreeUp;
use App\Services\Storage\StorageAccount;
use App\Services\Storage\StorageMeter;
use App\Services\Workspaces\WorkspaceEraser;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| STO-E (docs/PLAN_STORAGE.md §2 "make storage go further"): the same file uploaded twice by the same person (a retry,
| a second device, the same voice note imported again) is stored once and counted once. Never across people. Deleting
| one recording never deletes audio another of the person's recordings still uses, and nothing stored before is
| rewritten.
*/

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    Filament::setCurrentPanel('app');
    Mail::fake();
});
afterEach(fn () => Fx::cleanupDisks());

/** Uploads [$plain] into [$session] in chunks and assembles it, as `complete` does. */
function stoeUpload(CaptureSession $session, string $plain, string $role = 'primary'): Recording
{
    $uploads = app(ChunkedUploadService::class);
    $recording = Fx::pendingRecording($session, $plain, 1024 * 1024, $role);
    $body = fopen('php://memory', 'r+');
    fwrite($body, $plain);
    rewind($body);
    $uploads->storeChunk($recording, 0, hash('sha256', $plain), $body);
    $recording->refresh()->update(['upload_status' => UploadStatus::Assembling]);
    $uploads->assemble($recording);

    return $recording->refresh();
}

/** @return list<string> the encrypted audio files on the recordings disk */
function stoeStoredFiles(): array
{
    return array_values(array_filter(Storage::disk('recordings')->allFiles('files'), fn (string $f): bool => str_ends_with($f, '.elr')));
}

function stoeCounter(User $user): int
{
    return (int) DB::table('users')->where('id', $user->id)->value('used_bytes');
}

function stoePlays(Recording $recording): string
{
    $path = app(ChunkedUploadService::class)->decryptToTemp($recording);
    try {
        return (string) file_get_contents($path);
    } finally {
        @unlink($path);
    }
}

it('stores the same person\'s second upload of the same file once and counts it once, and both play', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(6000, 'SAME-CALL-');
    $first = stoeUpload(Fx::session($user, Fx::device($user)), $plain);
    // A second device (or the same file imported again) uploads the very same bytes.
    $second = stoeUpload(Fx::session($user, Fx::device($user)), $plain);

    expect($first->upload_status)->toBe(UploadStatus::Ready)->and($second->upload_status)->toBe(UploadStatus::Ready)
        ->and(stoeStoredFiles())->toHaveCount(1)
        ->and($second->stored_path)->toBe($first->stored_path)
        ->and((int) $second->stored_size_bytes)->toBe(0)
        ->and(stoeCounter($user))->toBe((int) $first->stored_size_bytes)
        ->and(stoeCounter($user))->toBe(app(StorageMeter::class)->count($user->id)['total'])
        ->and(stoePlays($first))->toBe($plain)
        ->and(stoePlays($second))->toBe($plain);

    // Played through the endpoint the apps use, too.
    $response = RecordingController::streamDecrypted($second);
    expect(file_get_contents($response->getFile()->getPathname()))->toBe($plain);
    @unlink($response->getFile()->getPathname());
});

it('never shares a file between two people', function () {
    $plain = Fixtures::audio(5000, 'SHARED-BYTES-');
    $alice = Fx::user();
    $bob = Fx::user();
    $a = stoeUpload(Fx::session($alice, Fx::device($alice)), $plain);
    $b = stoeUpload(Fx::session($bob, Fx::device($bob)), $plain);

    expect(stoeStoredFiles())->toHaveCount(2)
        ->and($b->stored_path)->not->toBe($a->stored_path)
        ->and((int) $b->stored_size_bytes)->toBeGreaterThan(0)
        ->and(stoeCounter($alice))->toBe((int) $a->stored_size_bytes)
        ->and(stoeCounter($bob))->toBe((int) $b->stored_size_bytes)
        ->and(stoePlays($b))->toBe($plain);
});

it('keeps the audio while another of the person\'s recordings uses it, and hands the count over', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(7000, 'KEEP-ME-');
    $firstSession = Fx::session($user, Fx::device($user));
    $first = stoeUpload($firstSession, $plain);
    $secondSession = Fx::session($user, Fx::device($user));
    $second = stoeUpload($secondSession, $plain);
    $bytes = (int) $first->stored_size_bytes;

    // The first recording is deleted for good: its audio stays for the second, which now carries the bytes.
    $firstSession->delete();
    emptyUndoBin();

    expect(Recording::query()->find($first->id))->toBeNull()
        ->and(stoeStoredFiles())->toBe([$first->stored_path])
        ->and((int) $second->fresh()->stored_size_bytes)->toBe($bytes)
        ->and(stoeCounter($user))->toBe($bytes)
        ->and(stoeCounter($user))->toBe(app(StorageMeter::class)->count($user->id)['total'])
        ->and(stoePlays($second->fresh()))->toBe($plain);

    // The last one goes: so does the file.
    $secondSession->delete();
    emptyUndoBin();
    expect(stoeStoredFiles())->toBe([])->and(stoeCounter($user))->toBe(0);
});

it('keeps the first recording\'s audio when the duplicate is deleted first', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(3000, 'FIRST-STAYS-');
    $first = stoeUpload(Fx::session($user, Fx::device($user)), $plain);
    $secondSession = Fx::session($user, Fx::device($user));
    stoeUpload($secondSession, $plain);

    $secondSession->delete();
    emptyUndoBin();

    expect(stoeStoredFiles())->toBe([$first->stored_path])
        ->and((int) $first->fresh()->stored_size_bytes)->toBe((int) $first->stored_size_bytes)
        ->and(stoeCounter($user))->toBe((int) $first->stored_size_bytes)
        ->and(stoePlays($first->fresh()))->toBe($plain);
});

it('erases shared audio from Trash only when nothing else uses it', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(3000, 'AUDIO-BIN-');
    $firstSession = Fx::session($user, Fx::device($user), ['status' => 'completed']);
    $first = stoeUpload($firstSession, $plain);
    $second = stoeUpload(Fx::session($user, Fx::device($user)), $plain);

    $bin = app(AudioBin::class);
    $bin->trash($firstSession->refresh());
    $bin->purge($firstSession->refresh());

    expect(stoeStoredFiles())->toBe([$first->stored_path])
        ->and(stoePlays($second->fresh()))->toBe($plain)
        ->and(stoeCounter($user))->toBe((int) $first->stored_size_bytes);
});

it('does not reuse audio that is in Trash: the new upload keeps its own copy', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(3000, 'TRASHED-');
    $firstSession = Fx::session($user, Fx::device($user));
    $first = stoeUpload($firstSession, $plain);
    $firstSession->delete();

    $second = stoeUpload(Fx::session($user, Fx::device($user)), $plain);

    expect($second->stored_path)->not->toBe($first->stored_path)->and(stoeStoredFiles())->toHaveCount(2)
        ->and((int) $second->stored_size_bytes)->toBeGreaterThan(0);
});

it('dedupes a file imported on the website the same way', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(4000, 'IMPORTED-');
    $first = stoeUpload(Fx::session($user, Fx::device($user)), $plain);
    $file = app(ChunkedUploadService::class)->tempPath('import');
    file_put_contents($file, $plain);
    try {
        $imported = app(RecordingIngestor::class)->ingestLocalFile(Fx::session($user), $file, RecordingRole::Primary, 'audio/ogg');
    } finally {
        @unlink($file);
    }

    expect($imported->stored_path)->toBe($first->stored_path)->and(stoeStoredFiles())->toHaveCount(1)
        ->and(stoePlays($imported))->toBe($plain)->and(stoeCounter($user))->toBe((int) $first->stored_size_bytes);
});

it('leaves recordings stored before untouched', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(3000, 'OLD-');
    // Two copies stored the old way (before this change, each upload kept its own file).
    $old1 = Fx::readyRecording(Fx::session($user), $plain);
    $old2 = Fx::readyRecording(Fx::session($user), $plain);
    $before = collect(stoeStoredFiles())->mapWithKeys(fn (string $f): array => [$f => hash('sha256', (string) Storage::disk('recordings')->get($f))])->all();

    $new = stoeUpload(Fx::session($user, Fx::device($user)), $plain);

    $after = collect(array_keys($before))->mapWithKeys(fn (string $f): array => [$f => hash('sha256', (string) Storage::disk('recordings')->get($f))])->all();
    expect($after)->toBe($before)->and(stoeStoredFiles())->toHaveCount(2)
        ->and($old1->fresh()->only(['stored_path', 'stored_size_bytes']))->toBe($old1->only(['stored_path', 'stored_size_bytes']))
        ->and($old2->fresh()->only(['stored_path', 'stored_size_bytes']))->toBe($old2->only(['stored_path', 'stored_size_bytes']))
        ->and($new->stored_path)->toBeIn([$old1->stored_path, $old2->stored_path])
        ->and(stoePlays($new))->toBe($plain)
        ->and(stoePlays($old1->fresh()))->toBe($plain)->and(stoePlays($old2->fresh()))->toBe($plain);
});

it('stores its own copy when the earlier file is missing', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(2000, 'MISSING-');
    $first = stoeUpload(Fx::session($user, Fx::device($user)), $plain);
    Storage::disk('recordings')->delete((string) $first->stored_path);

    $second = stoeUpload(Fx::session($user, Fx::device($user)), $plain);

    expect($second->stored_path)->not->toBe($first->stored_path)->and(stoePlays($second))->toBe($plain);
});

it('keeps the person\'s size per hour of call from the files they really store', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(9000, 'HOUR-');
    $first = stoeUpload(Fx::session($user, Fx::device($user), ['duration_ms' => 30 * 60_000]), $plain);
    $perHour = (int) round((int) $first->stored_size_bytes / 0.5);
    expect(app(StorageAccount::class)->bytesPerHour($user->id))->toBe($perHour);

    // The same call again adds no bytes: it must not halve the size per hour (and so double the hours left).
    stoeUpload(Fx::session($user, Fx::device($user), ['duration_ms' => 30 * 60_000]), $plain);
    expect(app(StorageAccount::class)->bytesPerHour($user->id))->toBe($perHour);
});

it('has the night\'s recount count a shared file again when the row that carried it went without its events', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(4000, 'ORPHAN-');
    $first = stoeUpload(Fx::session($user, Fx::device($user)), $plain);
    $second = stoeUpload(Fx::session($user, Fx::device($user)), $plain);
    // Removed by the database alone (a cascade): no event handed its bytes over.
    DB::table('recordings')->where('id', $first->id)->delete();

    $this->artisan('storage:recount')->assertSuccessful();

    expect((int) $second->fresh()->stored_size_bytes)->toBe((int) $first->stored_size_bytes)
        ->and(stoeCounter($user))->toBe((int) $first->stored_size_bytes)
        ->and(stoePlays($second->fresh()))->toBe($plain);
});

/** @return array<string, string> every stored audio file and the SHA-256 of its bytes */
function stoeFileHashes(): array
{
    return collect(stoeStoredFiles())->mapWithKeys(fn (string $f): array => [$f => hash('sha256', (string) Storage::disk('recordings')->get($f))])->all();
}

it('stores its own copy of every upload while the switch is off', function () {
    config(['echoledger.dedupe_recordings' => false]);
    $user = Fx::user();
    $plain = Fixtures::audio(3000, 'SWITCHED-OFF-');
    $first = stoeUpload(Fx::session($user, Fx::device($user)), $plain);
    $second = stoeUpload(Fx::session($user, Fx::device($user)), $plain);

    expect(stoeStoredFiles())->toHaveCount(2)->and($second->stored_path)->not->toBe($first->stored_path)
        ->and($second->shared_file_of)->toBeNull()->and((int) $second->stored_size_bytes)->toBeGreaterThan(0)
        ->and(stoePlays($second))->toBe($plain);
});

it('gives every shared recording its own file again before a rollback, and running it again changes nothing', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(6000, 'UNSHARE-');
    $firstSession = Fx::session($user, Fx::device($user));
    $first = stoeUpload($firstSession, $plain);
    $second = stoeUpload(Fx::session($user, Fx::device($user)), $plain);
    $third = stoeUpload(Fx::session($user, Fx::device($user)), $plain);
    // A second file whose first recording is gone: its heir reads a file encrypted for a row that no longer exists.
    $other = Fixtures::audio(4000, 'UNSHARE-OTHER-');
    $gone = Fx::session($user, Fx::device($user));
    $goneRecording = stoeUpload($gone, $other);
    $heir = stoeUpload(Fx::session($user, Fx::device($user)), $other);
    $gone->delete();
    emptyUndoBin();
    expect(stoeStoredFiles())->toHaveCount(2);
    // The rollback's steps: sharing off first.
    config(['echoledger.dedupe_recordings' => false]);

    $this->artisan('recordings:unshare')->assertSuccessful();

    $rows = Recording::query()->whereIn('id', [$first->id, $second->id, $third->id, $heir->id])->get()->keyBy('id');
    expect(Recording::query()->whereNotNull('shared_file_of')->count())->toBe(0)
        ->and($rows[$first->id]->stored_path)->toBe($first->stored_path)
        ->and($rows[$second->id]->stored_path)->toBe(ChunkedUploadService::storedPathFor($second))
        ->and($rows[$third->id]->stored_path)->toBe(ChunkedUploadService::storedPathFor($third))
        ->and($rows[$heir->id]->stored_path)->toBe(ChunkedUploadService::storedPathFor($heir))
        // The file of the recording that is gone was read by nobody else any more: it went.
        ->and(Storage::disk('recordings')->exists((string) $goneRecording->stored_path))->toBeFalse()
        ->and(stoeStoredFiles())->toHaveCount(4);
    foreach ($rows as $row) {
        expect((int) $row->stored_size_bytes)->toBeGreaterThan(0)
            ->and(stoePlays($row))->toBe($row->id === $heir->id ? $other : $plain);
    }
    expect(stoeCounter($user))->toBe((int) $rows->sum('stored_size_bytes'))
        ->and(stoeCounter($user))->toBe(app(StorageMeter::class)->count($user->id)['total']);

    // Again: nothing to do, nothing rewritten.
    $before = stoeFileHashes();
    $this->artisan('recordings:unshare')->assertSuccessful();
    expect(stoeFileHashes())->toBe($before);

    // And the rollback the command prepares for now goes through.
    $firstSession->delete();
    emptyUndoBin();
    expect(stoePlays($second->fresh()))->toBe($plain);
});

it('counts a long duplicate as long on the fast path, from its declared size', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(3000, 'LONG-');
    stoeUpload(Fx::session($user, Fx::device($user), ['duration_ms' => 0]), $plain);
    $session = Fx::session($user, Fx::device($user), ['duration_ms' => 0]);
    $second = stoeUpload($session, $plain);
    expect((int) $second->stored_size_bytes)->toBe(0);
    // A long import with no length known yet: only its size says it is long.
    Recording::query()->whereKey($second->id)->update(['declared_size_bytes' => 5_000_000, 'duration_ms' => null]);

    expect(FastPath::isShort($session->fresh()))->toBeFalse();
});

it('keeps the size per hour when the bytes were handed to a duplicate', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(9000, 'HEIR-HOUR-');
    $firstSession = Fx::session($user, Fx::device($user), ['duration_ms' => 30 * 60_000]);
    $first = stoeUpload($firstSession, $plain);
    stoeUpload(Fx::session($user, Fx::device($user), ['duration_ms' => 30 * 60_000]), $plain);
    $firstSession->delete();
    emptyUndoBin();

    expect(app(StorageAccount::class)->bytesPerHour($user->id))->toBe((int) round((int) $first->stored_size_bytes / 0.5));
});

it('keeps two files when the same file is uploaded twice at the same moment, and both play and count', function () {
    // Neither upload had finished when the other looked for a stored copy: each stores its own (documented: a race
    // keeps two files, counted twice, never one file erased under the other).
    $user = Fx::user();
    $plain = Fixtures::audio(5000, 'RACE-');
    $uploads = app(ChunkedUploadService::class);
    $a = Fx::pendingRecording(Fx::session($user, Fx::device($user)), $plain, 1024 * 1024);
    $bSession = Fx::session($user, Fx::device($user));
    $b = Fx::pendingRecording($bSession, $plain, 1024 * 1024);
    $file = $uploads->tempPath('race');
    file_put_contents($file, $plain);
    try {
        $uploads->storeOnce($a->refresh(), $file); // B is still assembling: nothing to share
        $uploads->storeEncrypted($b->refresh(), $file); // B looked before A was ready
    } finally {
        @unlink($file);
    }
    $a->refresh();
    $b->refresh();

    expect(stoeStoredFiles())->toHaveCount(2)->and($a->shared_file_of)->toBeNull()->and($b->shared_file_of)->toBeNull()
        ->and(stoeCounter($user))->toBe((int) $a->stored_size_bytes + (int) $b->stored_size_bytes)
        ->and(stoePlays($a))->toBe($plain)->and(stoePlays($b))->toBe($plain);

    // The next copy shares the earliest; deleting either of the two keeps the other's audio.
    $c = stoeUpload(Fx::session($user, Fx::device($user)), $plain);
    expect($c->stored_path)->toBe($a->stored_path);
    $bSession->delete();
    emptyUndoBin();
    expect(stoePlays($a->fresh()))->toBe($plain)->and(stoePlays($c->fresh()))->toBe($plain);
});

it('hands the bytes to a duplicate still in use when the recording carrying them goes to Trash', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(5000, 'TO-TRASH-');
    $firstSession = Fx::session($user, Fx::device($user), ['status' => 'completed']);
    $first = stoeUpload($firstSession, $plain);
    $secondSession = Fx::session($user, Fx::device($user), ['status' => 'completed']);
    $second = stoeUpload($secondSession, $plain);
    $bytes = (int) $first->stored_size_bytes;

    // Audio to Trash on its own: the second still plays it, so it is counted there, not as Trash.
    app(AudioBin::class)->trash($firstSession->refresh());
    expect((int) $second->fresh()->stored_size_bytes)->toBe($bytes)->and((int) $first->fresh()->stored_size_bytes)->toBe(0)
        ->and(app(StorageMeter::class)->count($user->id))->toMatchArray(['audio' => $bytes, 'trash' => 0])
        ->and(stoeCounter($user))->toBe($bytes);
    expect(app(AudioBin::class)->restore($firstSession->refresh()))->toBeTrue();
    expect(stoePlays($first->fresh()))->toBe($plain)->and(stoeCounter($user))->toBe($bytes);

    // The whole recording to Trash (finished, so its audio waits there): the same.
    $secondSession->refresh()->forceFill(['status' => 'completed'])->save();
    $secondSession->delete();
    expect(Recording::query()->find($second->id))->not->toBeNull()
        ->and((int) $first->fresh()->stored_size_bytes)->toBe($bytes)
        ->and(app(StorageMeter::class)->count($user->id))->toMatchArray(['audio' => $bytes, 'trash' => 0]);
});

it('does not count audio as freed when a duplicate still in use keeps it', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(5000, 'FREE-UP-');
    $old = Fx::session($user, Fx::device($user), ['status' => 'completed', 'started_at' => now()->subDays(90)]);
    stoeUpload($old, $plain);
    Fx::transcript($old);
    // Finished and transcribed long ago (the upload set its status as it went).
    $old->refresh()->forceFill(['status' => 'completed', 'started_at' => now()->subDays(90)])->save();
    stoeUpload(Fx::session($user, Fx::device($user), ['status' => 'completed']), $plain);

    $preview = app(FreeUp::class)->preview($user, ['old_audio_days' => 30]);
    expect($preview['items']['old_audio'])->toMatchArray(['count' => 1, 'bytes' => 0]);
});

it('erases a person\'s shared audio with their account, and nobody else\'s', function () {
    $alice = Fx::user();
    $bob = Fx::user();
    $plain = Fixtures::audio(4000, 'ERASE-ACCOUNT-');
    stoeUpload(Fx::session($alice, Fx::device($alice)), $plain);
    stoeUpload(Fx::session($alice, Fx::device($alice)), $plain);
    $bobs = stoeUpload(Fx::session($bob, Fx::device($bob)), $plain);

    app(AccountEraser::class)->erase($alice->fresh());

    expect(stoeStoredFiles())->toBe([$bobs->stored_path])->and(stoePlays($bobs->fresh()))->toBe($plain);
});

it('never shares a file between two workspaces of the same person, so each workspace counts its own', function () {
    $owner = Fx::user();
    $team = app(Workspaces::class)->createFor($owner, 'Second team');
    $plain = Fixtures::audio(4000, 'TWO-WORKSPACES-');
    $home = stoeUpload(Fx::session($owner, Fx::device($owner)), $plain);
    $inTeam = stoeUpload(Fx::session($owner, Fx::device($owner), ['workspace_id' => $team->id]), $plain);

    expect($inTeam->stored_path)->not->toBe($home->stored_path)
        ->and($inTeam->shared_file_of)->toBeNull()
        ->and((int) $inTeam->stored_size_bytes)->toBeGreaterThan(0)
        ->and(stoeStoredFiles())->toHaveCount(2)
        ->and(stoePlays($inTeam))->toBe($plain);
});

it('erases a deleted workspace\'s shared audio and keeps the person\'s own copy in another workspace', function () {
    $owner = Fx::user();
    $team = app(Workspaces::class)->createFor($owner, 'Short-lived team');
    $plain = Fixtures::audio(4000, 'ERASE-WORKSPACE-');
    $inTeam = stoeUpload(Fx::session($owner, Fx::device($owner), ['workspace_id' => $team->id]), $plain);
    $againInTeam = stoeUpload(Fx::session($owner, Fx::device($owner), ['workspace_id' => $team->id]), $plain);
    $home = stoeUpload(Fx::session($owner, Fx::device($owner)), $plain);
    expect($againInTeam->stored_path)->toBe($inTeam->stored_path)->and($home->stored_path)->not->toBe($inTeam->stored_path);

    app(WorkspaceEraser::class)->erase($team->fresh(), $owner->fresh());

    expect(stoeStoredFiles())->toBe([$home->stored_path])
        ->and(stoePlays($home->fresh()))->toBe($plain)
        ->and(stoeCounter($owner))->toBe((int) $home->stored_size_bytes);
});

it('restores audio from Trash after the recording its file was encrypted for is gone', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(4000, 'RESTORE-');
    $firstSession = Fx::session($user, Fx::device($user));
    $first = stoeUpload($firstSession, $plain);
    $secondSession = Fx::session($user, Fx::device($user), ['status' => 'completed']);
    $second = stoeUpload($secondSession, $plain);
    app(AudioBin::class)->trash($secondSession->refresh());
    $firstSession->delete();
    emptyUndoBin();

    // In Trash, the second carries the file now (counted as Trash), and it comes back whole.
    expect(stoeStoredFiles())->toBe([$first->stored_path])
        ->and(app(StorageMeter::class)->count($user->id))->toMatchArray(['audio' => 0, 'trash' => (int) $first->stored_size_bytes]);
    expect(app(AudioBin::class)->restore($secondSession->refresh()))->toBeTrue();
    expect(stoePlays($second->fresh()))->toBe($plain)
        ->and(app(StorageMeter::class)->count($user->id))->toMatchArray(['audio' => (int) $first->stored_size_bytes, 'trash' => 0]);
});

it('hands the bytes to a live duplicate before one in Trash, and keeps the file for the one in Trash', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(4000, 'HEIR-IN-TRASH-');
    $firstSession = Fx::session($user, Fx::device($user));
    $first = stoeUpload($firstSession, $plain);
    $binnedSession = Fx::session($user, Fx::device($user));
    $binned = stoeUpload($binnedSession, $plain);
    $liveSession = Fx::session($user, Fx::device($user));
    $live = stoeUpload($liveSession, $plain);
    $bytes = (int) $first->stored_size_bytes;
    $binnedSession->delete();

    // The first is erased (without going to Trash first): the earlier duplicate is in Trash, the later one in use.
    $firstSession->purgeMedia();
    expect((int) $live->fresh()->stored_size_bytes)->toBe($bytes)->and((int) $binned->fresh()->stored_size_bytes)->toBe(0)
        ->and(stoePlays($live->fresh()))->toBe($plain)
        ->and(app(StorageMeter::class)->count($user->id))->toMatchArray(['audio' => $bytes, 'trash' => 0]);
    emptyUndoBin();
    expect(stoePlays($live->fresh()))->toBe($plain);

    // Only an heir in Trash left: it carries the file, counted as Trash, and emptying Trash erases it.
    $again = Fixtures::audio(4000, 'HEIR-IN-TRASH-2-');
    $carrierSession = Fx::session($user, Fx::device($user));
    $carrier = stoeUpload($carrierSession, $again);
    $trashedSession = Fx::session($user, Fx::device($user));
    $trashed = stoeUpload($trashedSession, $again);
    $trashedSession->delete();
    $carrierSession->purgeMedia();
    expect((int) $trashed->fresh()->stored_size_bytes)->toBe((int) $carrier->stored_size_bytes)
        ->and(Storage::disk('recordings')->exists((string) $carrier->stored_path))->toBeTrue()
        ->and(app(StorageMeter::class)->count($user->id)['trash'])->toBe((int) $carrier->stored_size_bytes);
    emptyUndoBin();
    expect(Storage::disk('recordings')->exists((string) $carrier->stored_path))->toBeFalse()
        ->and(stoeCounter($user))->toBe($bytes);
});

it('refuses to unshare while sharing is still on, unless forced', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(3000, 'UNSHARE-ON-');
    stoeUpload(Fx::session($user, Fx::device($user)), $plain);
    $second = stoeUpload(Fx::session($user, Fx::device($user)), $plain);

    $this->artisan('recordings:unshare')->expectsOutputToContain('ECHOLEDGER_DEDUPE_RECORDINGS=false')->assertFailed();
    expect($second->fresh()->shared_file_of)->not->toBeNull()->and(stoeStoredFiles())->toHaveCount(1);

    $this->artisan('recordings:unshare', ['--force' => true])->assertSuccessful();
    expect($second->fresh()->shared_file_of)->toBeNull()->and(stoePlays($second->fresh()))->toBe($plain);
});

it('gives a way out when the file a recording shares is no longer stored, so the rollback is never stuck', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(3000, 'UNSHARE-MISSING-');
    $first = stoeUpload(Fx::session($user, Fx::device($user)), $plain);
    $second = stoeUpload(Fx::session($user, Fx::device($user)), $plain);
    $kept = Fixtures::audio(3000, 'UNSHARE-KEPT-');
    stoeUpload(Fx::session($user, Fx::device($user)), $kept);
    $keptCopy = stoeUpload(Fx::session($user, Fx::device($user)), $kept);
    config(['echoledger.dedupe_recordings' => false]);
    Storage::disk('recordings')->delete((string) $first->stored_path);

    // Stops and says how to go on; the recording whose file is there gets its own file anyway.
    $this->artisan('recordings:unshare')->expectsOutputToContain('--forget-missing')->assertFailed();
    expect($second->fresh()->shared_file_of)->not->toBeNull()
        ->and($keptCopy->fresh()->shared_file_of)->toBeNull()
        ->and(stoePlays($keptCopy->fresh()))->toBe($kept);

    // The way out: the audio is gone already, so the recording is marked as having none, and nothing shares any more.
    $this->artisan('recordings:unshare', ['--forget-missing' => true])->assertSuccessful();
    $row = $second->fresh();
    expect(Recording::query()->whereNotNull('shared_file_of')->count())->toBe(0)
        ->and($row->stored_path)->toBeNull()
        ->and($row->stored_size_bytes)->toBeNull()
        ->and($row->upload_status)->toBe(UploadStatus::Failed)
        ->and(stoePlays($keptCopy->fresh()))->toBe($kept);
});

it('erases on the next run a file a stopped run left with nobody reading it', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(4000, 'UNSHARE-CRASH-');
    $gone = Fx::session($user, Fx::device($user));
    $original = stoeUpload($gone, $plain);
    $heir = stoeUpload(Fx::session($user, Fx::device($user)), $plain);
    $gone->delete();
    emptyUndoBin();
    config(['echoledger.dedupe_recordings' => false]);
    expect(stoeStoredFiles())->toBe([$original->stored_path]);

    // The process stops right after the heir's row points at its own file, before the old file is erased (at every commit of
    // that run: the storage count after the change has one of its own).
    $stopping = true;
    Event::listen(TransactionCommitted::class, function () use (&$stopping): void {
        if ($stopping) {
            throw new RuntimeException('stopped');
        }
    });
    $this->artisan('recordings:unshare')->assertFailed();
    $stopping = false;
    expect($heir->fresh()->stored_path)->toBe(ChunkedUploadService::storedPathFor($heir))
        ->and(Recording::query()->where('stored_path', $original->stored_path)->exists())->toBeFalse()
        ->and(stoeStoredFiles())->toHaveCount(2);

    // A run while the stopped one may still be going leaves its file alone; a later one erases it.
    $this->artisan('recordings:unshare')->assertSuccessful();
    expect(Storage::disk('recordings')->exists((string) $original->stored_path))->toBeTrue();
    $this->travel(2)->hours();
    $this->artisan('recordings:unshare')->assertSuccessful();
    expect(stoeStoredFiles())->toBe([ChunkedUploadService::storedPathFor($heir)])
        ->and(stoePlays($heir->fresh()))->toBe($plain);
});

it('has the night\'s recount count a file where it is still played when the row carrying it went to Trash without its events', function () {
    $user = Fx::user();
    $plain = Fixtures::audio(4000, 'RECOUNT-TRASH-');
    $firstSession = Fx::session($user, Fx::device($user), ['status' => 'completed']);
    $first = stoeUpload($firstSession, $plain);
    $second = stoeUpload(Fx::session($user, Fx::device($user), ['status' => 'completed']), $plain);
    $bytes = (int) $first->stored_size_bytes;
    // To Trash by a query (no events): the carrier is in Trash, the duplicate still plays the file.
    DB::table('capture_sessions')->where('id', $firstSession->id)->update(['audio_deleted_at' => now()]);

    $this->artisan('storage:recount')->assertSuccessful();

    expect((int) $second->fresh()->stored_size_bytes)->toBe($bytes)
        ->and((int) $first->fresh()->stored_size_bytes)->toBe(0)
        ->and(app(StorageMeter::class)->count($user->id))->toMatchArray(['audio' => $bytes, 'trash' => 0])
        ->and(stoeCounter($user))->toBe($bytes);
});

/*
| The file a new upload is pointed at replaces that upload, so it must be whole: there, and of the size it was written
| with. Otherwise the upload keeps its own file, and the damaged one and every recording that reads it stay as they were.
*/
describe('an upload of a sound whose stored file is damaged', function () {
    beforeEach(function () {
        $this->user = Fx::user();
        $this->plain = Fixtures::audio(3000, 'SENT-AGAIN-');
        $this->send = fn (): Recording => stoeUpload(Fx::session($this->user, Fx::device($this->user)), $this->plain);
        $this->first = ($this->send)();
        $this->travel(1)->minutes();
    });

    it('keeps its own file, touches nothing of the damaged one, and the next upload shares the whole one', function (Closure $damage) {
        $sharer = ($this->send)();
        $this->travel(1)->minutes();
        expect($sharer->stored_path)->toBe($this->first->stored_path)->and($sharer->stored_size_bytes)->toBe(0);
        $disk = Storage::disk('recordings');
        $disk->put($this->first->stored_path, $left = $damage($disk->get($this->first->stored_path)));

        $again = ($this->send)();
        expect($again->isReady())->toBeTrue()
            ->and($again->stored_path)->not->toBe($this->first->stored_path)
            ->and($again->shared_file_of)->toBeNull()
            ->and(stoePlays($again))->toBe($this->plain)
            ->and($disk->get($this->first->stored_path))->toBe($left)
            ->and($this->first->fresh()->getAttributes())->toBe($this->first->getAttributes())
            ->and($sharer->fresh()->getAttributes())->toBe($sharer->getAttributes());

        $this->travel(1)->minutes();
        $third = ($this->send)();
        expect($third->stored_path)->toBe($again->stored_path)
            ->and($third->stored_size_bytes)->toBe(0)
            ->and(stoePlays($third))->toBe($this->plain)
            ->and(stoeStoredFiles())->toHaveCount(2)
            ->and(stoeCounter($this->user))->toBe($this->first->stored_size_bytes + $again->stored_size_bytes)
            ->and(stoeCounter($this->user))->toBe(app(StorageMeter::class)->count($this->user->id)['total']);
    })->with([
        'emptied' => [fn (string $stored): string => ''],
        'cut to 1000 bytes' => [fn (string $stored): string => substr($stored, 0, 1000)],
        'one byte short' => [fn (string $stored): string => substr($stored, 0, -1)],
        'with bytes added' => [fn (string $stored): string => $stored.'x'],
    ]);

    it('keeps its own file when no size was written down for the stored one', function (?int $size) {
        $this->first->update(['stored_size_bytes' => $size]);

        $again = ($this->send)();
        expect($again->stored_path)->not->toBe($this->first->stored_path)->and(stoePlays($again))->toBe($this->plain);
    })->with(['none' => [null], 'zero' => [0]]);

    it('keeps its own file when the damaged size was written down by the nightly count', function () {
        ($this->send)();
        $disk = Storage::disk('recordings');
        $disk->put($this->first->stored_path, substr($disk->get($this->first->stored_path), 0, -10));
        DB::table('recordings')->update(['stored_size_bytes' => 0]);
        app(StorageMeter::class)->recountAll(log: false);
        expect((int) Recording::query()->max('stored_size_bytes'))->toBe($disk->size($this->first->stored_path));

        $this->travel(1)->minutes();
        $again = ($this->send)();
        expect($again->stored_path)->not->toBe($this->first->stored_path)->and(stoePlays($again))->toBe($this->plain);
    });
});
