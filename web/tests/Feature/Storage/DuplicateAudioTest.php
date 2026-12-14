<?php

declare(strict_types=1);

use App\Enums\RecordingRole;
use App\Enums\UploadStatus;
use App\Http\Controllers\Api\RecordingController;
use App\Models\CaptureSession;
use App\Models\Recording;
use App\Models\User;
use App\Services\ChunkedUploadService;
use App\Services\RecordingIngestor;
use App\Services\Storage\AudioBin;
use App\Services\Storage\StorageAccount;
use App\Services\Storage\StorageMeter;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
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
    $plain = 'SAME-CALL-'.random_bytes(6000);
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
    $plain = 'SHARED-BYTES-'.random_bytes(5000);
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
    $plain = 'KEEP-ME-'.random_bytes(7000);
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
    $plain = 'FIRST-STAYS-'.random_bytes(3000);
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
    $plain = 'AUDIO-BIN-'.random_bytes(3000);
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
    $plain = 'TRASHED-'.random_bytes(3000);
    $firstSession = Fx::session($user, Fx::device($user));
    $first = stoeUpload($firstSession, $plain);
    $firstSession->delete();

    $second = stoeUpload(Fx::session($user, Fx::device($user)), $plain);

    expect($second->stored_path)->not->toBe($first->stored_path)->and(stoeStoredFiles())->toHaveCount(2)
        ->and((int) $second->stored_size_bytes)->toBeGreaterThan(0);
});

it('dedupes a file imported on the website the same way', function () {
    $user = Fx::user();
    $plain = 'IMPORTED-'.random_bytes(4000);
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
    $plain = 'OLD-'.random_bytes(3000);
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
    $plain = 'MISSING-'.random_bytes(2000);
    $first = stoeUpload(Fx::session($user, Fx::device($user)), $plain);
    Storage::disk('recordings')->delete((string) $first->stored_path);

    $second = stoeUpload(Fx::session($user, Fx::device($user)), $plain);

    expect($second->stored_path)->not->toBe($first->stored_path)->and(stoePlays($second))->toBe($plain);
});

it('keeps the person\'s size per hour of call from the files they really store', function () {
    $user = Fx::user();
    $plain = 'HOUR-'.random_bytes(9000);
    $first = stoeUpload(Fx::session($user, Fx::device($user), ['duration_ms' => 30 * 60_000]), $plain);
    $perHour = (int) round((int) $first->stored_size_bytes / 0.5);
    expect(app(StorageAccount::class)->bytesPerHour($user->id))->toBe($perHour);

    // The same call again adds no bytes: it must not halve the size per hour (and so double the hours left).
    stoeUpload(Fx::session($user, Fx::device($user), ['duration_ms' => 30 * 60_000]), $plain);
    expect(app(StorageAccount::class)->bytesPerHour($user->id))->toBe($perHour);
});

it('has the night\'s recount count a shared file again when the row that carried it went without its events', function () {
    $user = Fx::user();
    $plain = 'ORPHAN-'.random_bytes(4000);
    $first = stoeUpload(Fx::session($user, Fx::device($user)), $plain);
    $second = stoeUpload(Fx::session($user, Fx::device($user)), $plain);
    // Removed by the database alone (a cascade): no event handed its bytes over.
    DB::table('recordings')->where('id', $first->id)->delete();

    $this->artisan('storage:recount')->assertSuccessful();

    expect((int) $second->fresh()->stored_size_bytes)->toBe((int) $first->stored_size_bytes)
        ->and(stoeCounter($user))->toBe((int) $first->stored_size_bytes)
        ->and(stoePlays($second->fresh()))->toBe($plain);
});
