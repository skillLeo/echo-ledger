<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\UploadStatus;
use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\ClientFile;
use App\Models\LabelList;
use App\Models\Recording;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Models\Screen;
use App\Models\SentItem;
use App\Models\SessionLabel;
use App\Models\User;
use App\Services\ActivityFeed;
use App\Services\ChunkedUploadService;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\ConsoleUploads;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\LibraryOrganiser;
use App\Services\Lists\LabelLists;
use App\Services\Projects\ProjectTree;
use App\Services\RetentionPolicy;
use App\Services\Screens\ScreenStore;
use App\Services\SessionLifecycle;
use App\Services\SettingsRepository;
use App\Services\Sharing\RequestSubmissionChanges;
use App\Services\Sharing\Teammates;
use App\Services\Storage\RecordingFiles;
use App\Stt\Audio\AudioPrep;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\Feature\Storage\Support\StorageFixtures as St;

require_once __DIR__.'/Support/meeting_saves.php';
require_once __DIR__.'/../Api/Support/request_submission_helpers.php';
require_once __DIR__.'/../Api/Support/screen_helpers.php';

uses(InteractsWithDeviceApi::class);

/** The last question of the look before a start (WholeRecordings::withSound()) when nothing matches; nothing is locked yet. */
const LOOK_INTO_THE_LIBRARY = '/^select \* from recordings where role = \? and sha256 = \? and upload_status = /';

/*
 * Two saves of one person that meet: uploads, the storage count, screens, sharing, submissions, labels, the Library and
 * projects. What is decided under a lock is read under it, and speech companies and files wait until the rows are saved.
 * Where only the wait at a row can show it, the test runs on a real server (see LocksReadTheNewestRowTest); everywhere
 * the last test says which row each change locks first.
 */

beforeEach(function () {
    saveForEverybody($this);
    if (locksRows()) {
        // No transaction around the test any more: "after the commit" is after the commit of the code's own.
        app()->instance('db.transactions', $manager = new DatabaseTransactionsManager);
        foreach ([DB::connection(), DB::connection('somebody_else')] as $connection) {
            $connection->setTransactionManager($manager);
            $connection->statement('SET @echoledger = 1 /*M!110602 , SESSION innodb_snapshot_isolation = OFF */');
        }
    }
    Fx::fakeRecordingsDisk();
    Mail::fake();
    Queue::fake();
    $this->owner = Fx::user(['name' => 'Omar Owner', 'email' => 'omar@example.test']);
    $this->device = Fx::device($this->owner);
    $this->team = (int) $this->owner->current_workspace_id;
    $this->used = fn (): int => (int) DB::table('users')->where('id', $this->owner->id)->value('used_bytes');
    $this->uploading = fn (): CaptureSession => Fx::session($this->owner, $this->device, ['status' => SessionStatus::Uploading]);
    $this->project = fn (string $name, ?Client $in = null): Client => Client::factory()->create(['user_id' => $this->owner->id, 'workspace_id' => $this->team, 'name' => $name, 'parent_id' => $in?->id]);
    $this->label = function (CaptureSession $session, string $label): void {
        $session->labels()->create(['label' => $label]);
        app(LabelLists::class)->ensure($this->team, $this->owner->id, [$label]);
    };
});

afterEach(function () {
    Fx::cleanupDisks();
    putBackWhatWasThere($this);
});

describe('storage', function () {
    it('is counted with what another device saved meanwhile', function () {
        St::recording($this->owner, 500);
        DB::transaction(function (): void {
            Recording::query()->count(); // A plain read: from here on they show what is saved now.
            asSomebodyElse(fn () => St::recording($this->owner, 700));
            St::audio(Fx::session($this->owner), 300);
        });

        expect(($this->used)())->toBe(1500);
    });

    it('is counted once the change is saved, and not when it is taken back', function () {
        $session = St::recording($this->owner, 500);
        $during = DB::transaction(function () use ($session): int {
            St::screen($session, 40);

            return ($this->used)();
        });
        expect($during)->toBe(500)->and(($this->used)())->toBe(540)->and($session->fresh()->size_bytes)->toBe(540);

        expect(fn () => DB::transaction(function () use ($session): void {
            St::screen($session, 60);
            throw new RuntimeException('taken back');
        }))->toThrow(RuntimeException::class, 'taken back');
        expect(($this->used)())->toBe(540)->and($session->fresh()->size_bytes)->toBe(540);
    });
});

describe('uploads', function () {
    it('makes one recording of a file picked in two tabs at once', function () {
        $file = ['name' => 'call.mp3', 'size' => 5000, 'sha256' => hash('sha256', 'call'), 'type' => 'audio/mpeg'];
        $start = fn (): array => app(ConsoleUploads::class)->start($this->owner, $this->team, $file, 1024 * 1024);
        $waits = null;
        // At the question asked under the lock; the look into the Library comes before it and asks for upload_status.
        $happened = meanwhile('/^select \* from recordings where role = \? and sha256 = \? and capture_session_id in /', function () use ($start, &$waits): void {
            $waits = hasToWait($start);
        });
        $mine = $start();

        expect($happened())->toBe(1)->and($waits)->toBeTrue()->and($mine['resumed'])->toBeFalse()
            ->and($start())->resumed->toBeTrue()->recording->id->toBe($mine['recording']->id)
            ->and(CaptureSession::acrossPeople()->count())->toBe(1);
    })->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

    it('goes on with the upload another tab started after this one had looked into the Library', function () {
        $file = ['name' => 'call.mp3', 'size' => 5000, 'sha256' => hash('sha256', 'call'), 'type' => 'audio/mpeg'];
        $start = fn (): array => app(ConsoleUploads::class)->start($this->owner, $this->team, $file, 1024 * 1024);
        $other = null;
        $happened = meanwhile(LOOK_INTO_THE_LIBRARY, function () use ($start, &$other): void {
            $other = $start();
        });
        $mine = $start();

        expect($happened())->toBe(1)->and($other['resumed'])->toBeFalse()
            ->and($mine['resumed'])->toBeTrue()->and($mine['recording']->id)->toBe($other['recording']->id)
            ->and(CaptureSession::acrossPeople()->count())->toBe(1)->and(Recording::query()->count())->toBe(1);
    });

    it('looks into the Library again when the sound was sent to the end after the first look', function (bool $whole) {
        $sound = Fixtures::audio(3000);
        $file = ['name' => 'call.mp3', 'size' => 3000, 'sha256' => hash('sha256', $sound), 'type' => 'audio/mpeg'];
        $sent = null;
        $happened = meanwhile(LOOK_INTO_THE_LIBRARY, function () use ($sound, $whole, &$sent): void {
            $sent = Fx::readyRecording(Fx::session($this->owner), $sound);
            $whole || Storage::disk('recordings')->put($sent->stored_path, '');
        });
        $start = fn (): array => app(ConsoleUploads::class)->start($this->owner, $this->team, $file, 1024 * 1024);

        if ($whole) {
            expect($start)->toThrow(ApiError::class, ConsoleUploads::DUPLICATE_MESSAGE);
        } else {
            expect($start())->resumed->toBeFalse()->recording->id->not->toBe($sent->id);
        }
        expect($happened())->toBe(1)->and(CaptureSession::acrossPeople()->count())->toBe($whole ? 1 : 2);
    })->with(['whole' => true, 'its file damaged' => false]);

    it('gives the last recording of the day to one of two devices', function () {
        St::plan($this->owner, null, ['uploads_per_day' => 1]);
        $phone = Fx::device($this->owner);
        $make = fn ($device, string $ref): CaptureSession => app(SessionLifecycle::class)->createWithArtifacts($device, Fixtures::sessionBody(Fixtures::audio(3000, $ref), ['client_ref' => $ref]));
        $first = $make($this->device, 'one');

        // Both had asked before the first one was made.
        expect(fn () => $make($phone, 'two'))->toThrow(ApiError::class, 'recordings')
            ->and(CaptureSession::acrossPeople()->count())->toBe(1)
            // The same create sent twice is the same recording, and counts once.
            ->and($make($this->device, 'one'))->id->toBe($first->id)->wasRecentlyCreated->toBeFalse();
    });

    it('lets a second device wait while the first one starts', function () {
        $phone = Fx::device($this->owner);
        $make = fn ($device, string $ref): CaptureSession => app(SessionLifecycle::class)->createWithArtifacts($device, Fixtures::sessionBody(Fixtures::audio(3000, $ref), ['client_ref' => $ref]));
        $waits = null;
        $happened = meanwhile('/^insert into capture_sessions/', function () use ($make, $phone, &$waits): void {
            $waits = hasToWait(fn () => $make($phone, 'two'));
        });
        $make($this->device, 'one');

        expect($happened())->toBe(1)->and($waits)->toBeTrue();
    })->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

    it('leaves a finished recording finished when one of its parts comes late', function (UploadStatus $status) {
        $bytes = random_bytes(3000);
        $session = ($this->uploading)();
        $late = Fx::pendingRecording($session, $bytes, 1024 * 1024);
        // The other request stored the same part and finished the upload since this one read the row.
        Recording::query()->whereKey($late->id)->update(['upload_status' => $status->value, 'received_chunks' => '[0]']);
        CaptureSession::acrossPeople()->whereKey($session->id)->update(['status' => SessionStatus::Processing->value]);
        $body = fopen('php://temp', 'r+');
        fwrite($body, $bytes);
        rewind($body);

        expect(fn () => app(ChunkedUploadService::class)->storeChunk($late, 0, hash('sha256', $bytes), $body))->toThrow(ConflictHttpException::class, 'already complete')
            ->and($late->fresh()->upload_status)->toBe($status)
            ->and($session->fresh()->status)->toBe(SessionStatus::Processing)
            // Nobody reads the part of a finished file; one being put together still needs it.
            ->and(Storage::disk('recordings')->allFiles())->toHaveCount($status === UploadStatus::Ready ? 0 : 1);
    })->with([UploadStatus::Assembling, UploadStatus::Ready]);
});

describe('Trash', function () {
    it('keeps a recording whose upload ended just before the delete', function (Closure $delete) {
        $session = ($this->uploading)();
        $old = CaptureSession::acrossPeople()->findOrFail($session->id);
        // Meanwhile the upload ends: its file is there, and the recording goes on to its transcript.
        Fx::readyRecording($session);
        CaptureSession::acrossPeople()->whereKey($session->id)->update(['status' => SessionStatus::Processing->value]);
        $delete($old);

        $now = CaptureSession::acrossPeople()->withTrashed()->findOrFail($session->id);
        expect($now->trashed())->toBeTrue()->and($now->media_erased_at)->toBeNull()->and($now->recordings()->count())->toBe(1);
        app(RetentionPolicy::class)->restore($now);
        expect($now->fresh()->trashed())->toBeFalse();
    })->with([
        'one' => fn (CaptureSession $old) => $old->delete(),
        'whose recording does not say so yet' => function (CaptureSession $old): void {
            CaptureSession::acrossPeople()->whereKey($old->id)->update(['status' => SessionStatus::Uploading->value]);
            $old->delete();
        },
    ]);

    it('keeps it when it ends while many are being deleted', function () {
        $session = ($this->uploading)();
        $happened = meanwhile('/^select \* from capture_sessions where /', function () use ($session): void {
            Fx::readyRecording($session);
            CaptureSession::acrossPeople()->whereKey($session->id)->update(['status' => SessionStatus::Processing->value]);
        });

        expect(app(LibraryOrganiser::class)->bulk($this->team, [$session->id], 'delete', actor: $this->owner))->toBe(1)->and($happened())->toBe(1)
            ->and(CaptureSession::acrossPeople()->withTrashed()->findOrFail($session->id))->trashed()->toBeTrue()->media_erased_at->toBeNull()
            ->and(Recording::query()->count())->toBe(1);
    });

    it('asks the speech company to delete its copy once the delete is saved, and not when it is taken back', function () {
        app(CredentialVault::class)->put('assemblyai', 'api_key', 'aai_test_key_1234567890');
        $around = DB::transactionLevel();
        $levels = [];
        Http::fake(function () use (&$levels) {
            $levels[] = DB::transactionLevel();

            return Http::response(['id' => 'job_1']);
        });
        $session = Fx::session($this->owner, $this->device, ['status' => SessionStatus::Completed]);
        Fx::transcript($session)->forceFill(['provider_job_id' => 'job_1'])->save();

        expect(fn () => DB::transaction(function () use ($session): void {
            $session->delete();
            throw new RuntimeException('taken back');
        }))->toThrow(RuntimeException::class, 'taken back');
        expect($levels)->toBe([]);

        app(LibraryOrganiser::class)->bulk($this->team, [$session->id], 'delete', actor: $this->owner);
        expect($levels)->not->toBe([])->and(array_values(array_unique($levels)))->toBe([$around]);
    });
});

it('keeps no screen of a recording deleted while its picture was made smaller', function (Closure $gone) {
    $session = Fx::session($this->owner, $this->device, ['status' => SessionStatus::Completed]);
    $old = CaptureSession::acrossPeople()->findOrFail($session->id);
    $gone($session);
    $bytes = screenPicture('png');
    $path = RecordingFiles::tempPath('test');
    file_put_contents($path, $bytes);

    expect(fn () => app(ScreenStore::class)->add($old, $path, ScreenStore::sniff($path), ['at_ms' => 5, 'width' => 1280, 'height' => 720, 'trigger' => 'manual', 'sha256' => hash('sha256', $bytes)]))
        ->toThrow(fn (ApiError $e) => expect($e->getStatusCode())->toBe(404))
        ->and(Screen::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(Storage::disk('recordings')->allFiles())->toBe([]);
    @unlink($path);
})->with([
    'in Trash' => fn (CaptureSession $s) => $s->delete(),
    'for good' => fn (CaptureSession $s) => $s->forceDelete(),
]);

describe('sharing', function () {
    beforeEach(function () {
        $this->ana = Fx::user(['name' => 'Ana', 'email' => 'ana@example.test']);
        $this->call = Fx::session($this->owner, $this->device, ['status' => SessionStatus::Completed, 'title' => 'Budget call']);
        Fx::readyRecording($this->call, random_bytes(3000));
        // Read again each time: a model keeps the connection it was made on.
        $this->send = fn (): int => app(Teammates::class)->send($this->owner, CaptureSession::acrossPeople()->findOrFail($this->call->id), ['ana@example.test'], null);
        $this->save = fn (SentItem $item): array => app(Teammates::class)->save($this->ana, (int) $this->ana->current_workspace_id, $item);
        $this->copies = fn (): int => CaptureSession::acrossPeople()->where('user_id', $this->ana->id)->count();
    });

    it('makes one item of the same recording sent twice at once', function () {
        $waits = null;
        $happened = meanwhile('/^select .* from sent_items where /', function () use (&$waits): void {
            $waits = hasToWait($this->send);
        });
        ($this->send)();

        expect($happened())->toBe(1)->and($waits)->toBeTrue()->and(($this->send)())->toBe(1)->and(SentItem::query()->count())->toBe(1);
    })->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

    it('tells the bell again when another request has just told it', function () {
        $tell = fn () => app(ActivityFeed::class)->sharedWithYou(User::query()->findOrFail($this->ana->id), ActivityFeed::line('A recording couldn\'t be saved'), ActivityFeed::line('Urgent'), $this->call->id, $this->owner);
        DB::transaction(function () use ($tell): void {
            $this->ana->notifications()->count(); // A plain read: from here on they show what is saved now.
            asSomebodyElse($tell);
            $tell();
        });

        expect($this->ana->notifications()->sole()->getAttribute('repeat_count'))->toBe(2);
    });

    it('saves one copy when Save is sent twice, and another when it is asked again', function () {
        ($this->send)();
        $item = SentItem::query()->sole();
        $again = $item->fresh();
        $saved = ($this->save)($item);

        expect(($this->save)($again))->toBe($saved)->and(($this->copies)())->toBe(1)
            ->and(($this->save)(SentItem::query()->sole()))->not->toBe($saved)->and(($this->copies)())->toBe(2);
    });

    it('copies nothing that is no longer shared', function (Closure $end) {
        ($this->send)();
        $item = SentItem::query()->sole();
        $end($this->call);
        $before = count(Storage::disk('recordings')->allFiles());

        expect(fn () => ($this->save)($item))->toThrow(fn (ApiError $e) => expect($e->getStatusCode())->toBe(404))
            ->and(($this->copies)())->toBe(0)
            ->and(Storage::disk('recordings')->allFiles())->toHaveCount($before);
    })->with([
        'stopped by the sender' => fn () => SentItem::query()->delete(),
        'deleted by the sender' => fn (CaptureSession $call) => $call->delete(),
    ]);

    it('counts the copies saved a moment ago before the next one', function () {
        St::plan($this->ana, 5000);
        ($this->send)();
        ($this->save)(SentItem::query()->sole());
        // Saved, and not in the counter yet.
        DB::table('users')->where('id', $this->ana->id)->update(['used_bytes' => 0]);

        expect(fn () => ($this->save)(SentItem::query()->sole()))->toThrow(fn (ApiError $e) => expect($e->getStatusCode())->toBe(507))
            ->and(($this->copies)())->toBe(1);
    });
});

describe('submissions', function () {
    beforeEach(function () {
        config(['echoledger.max_chunk_bytes' => 256 * 1024]);
        [$this->device, $this->token] = $this->enroll($this->owner);
        app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$this->owner->id]);
        app()->instance(AudioPrep::class, new AudioPrep(app(SettingsRepository::class), fn (array $args): array => [0, 'time=00:00:12.00']));
        $this->other = ($this->project)('Beta');
        $this->project = ($this->project)('Acme');
        ownerLink($this, withProject: true);
        $this->submission = ownerSend($this);
        $this->changes = app(RequestSubmissionChanges::class);
        $this->files = fn (): array => array_values(array_filter(Storage::disk('recordings')->allFiles(), fn (string $f): bool => str_starts_with($f, 'client-files/')));
    });

    it('deletes one together with its parts where it was moved to meanwhile', function () {
        $old = $this->submission->fresh();
        $this->changes->move($this->submission->fresh(), $this->other->id, null, $this->owner);
        $this->changes->delete($old, $this->owner);

        expect(RequestSubmission::acrossPeople()->count())->toBe(0)
            ->and(ClientFile::query()->withoutGlobalScopes()->count())->toBe(0)->and(($this->files)())->toBe([])
            ->and(CaptureSession::acrossPeople()->withTrashed()->sole()->trashed())->toBeTrue();
    });

    it('takes a voice note out to Trash that was filed a moment ago', function () {
        // Its file is stored, and the recording does not say so yet.
        CaptureSession::acrossPeople()->update(['status' => SessionStatus::Uploading->value]);
        $note = RequestUpload::query()->whereNotNull('recording_id')->sole();
        $this->changes->removePart($this->submission, $note->id, $this->owner);
        expect(CaptureSession::acrossPeople()->withTrashed()->sole())->trashed()->toBeTrue()->media_erased_at->toBeNull();

        $this->changes->restorePart($this->submission, $note->id);
        expect(CaptureSession::acrossPeople()->sole()->recordings()->count())->toBe(1);
    });

    // Its upload is locked and points at it, so the database lets a delete wait; this keeps it so.
    it('leaves no file behind of a document deleted while it is moved', function (bool $toProject) {
        $document = ClientFile::query()->withoutGlobalScopes()->where('name', 'scope.txt')->sole();
        $delete = fn () => DB::transaction(fn () => ClientFile::query()->withoutGlobalScopes()->whereKey($document->id)->delete());
        $waits = null;
        $happened = meanwhile('/^select \* from client_files where client_files\.id = /', function () use ($delete, &$waits): void {
            $waits = hasToWait($delete);
        });
        $this->changes->move($this->submission, $toProject ? $this->other->id : null, [RequestUpload::query()->where('name', 'scope.txt')->sole()->id], $this->owner);

        expect($happened())->toBe(1)->and($waits)->toBeTrue()
            ->and(($this->files)())->toEqualCanonicalizing(ClientFile::query()->withoutGlobalScopes()->pluck('path')->all());
    })->with(['to a project' => true, 'back to its message' => false])->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');
});

describe('the Library', function () {
    beforeEach(function () {
        $this->library = app(LibraryOrganiser::class);
        $this->called = fn (): CaptureSession => Fx::session($this->owner, $this->device, ['status' => SessionStatus::Completed, 'caller_name' => 'Sana Malik', 'caller_number' => '+923001234567', 'caller_source' => 'contacts']);
    });

    it('makes one contact of a new caller whose two recordings are moved to a project at once', function () {
        $project = ($this->project)('Acme');
        [$one, $two] = [($this->called)(), ($this->called)()];
        $move = fn (CaptureSession $s): CaptureSession => $this->library->update(CaptureSession::acrossPeople()->findOrFail($s->id), ['client_id' => $project->id]);
        $waits = null;
        $happened = meanwhile('/^select .* from client_contacts/', function () use ($move, $two, &$waits): void {
            $waits = hasToWait(fn () => $move($two));
        });
        $move($one);

        expect($happened())->toBe(1)->and($waits)->toBeTrue()->and($move($two)->client_id)->toBe($project->id)
            ->and(ClientContact::query()->count())->toBe(1);
    })->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

    it('changes a recording as it is now, and none that was deleted meanwhile', function () {
        $project = ($this->project)('Acme');
        $session = ($this->called)();
        $old = CaptureSession::acrossPeople()->findOrFail($session->id);
        CaptureSession::acrossPeople()->whereKey($session->id)->update(['client_id' => $project->id, 'title' => 'Renamed on the phone']);
        expect($this->library->update($old, ['client_id' => null]))->client_id->toBeNull()->title->toBe('Renamed on the phone');

        $session->fresh()->delete();
        expect(fn () => $this->library->update($old, ['pinned' => true]))->toThrow(ModelNotFoundException::class)
            ->and(CaptureSession::acrossPeople()->withTrashed()->findOrFail($session->id)->pinned)->toBeFalse();
    });

    it('puts the same label from two devices on a recording once', function () {
        $session = ($this->called)();
        $label = fn (): int => $this->library->bulk($this->team, [$session->id], 'label', label: 'Budget', actor: $this->owner);
        $waits = null;
        $happened = meanwhile('/^select label from session_labels/', function () use ($label, &$waits): void {
            $waits = hasToWait($label);
        });

        expect($label())->toBe(1)->and($happened())->toBe(1)->and($waits)->toBeTrue()->and($label())->toBe(1)
            ->and(SessionLabel::query()->count())->toBe(1);
    })->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

    it('brings a label back while a transcript of one of its recordings is stored', function () {
        app(InterfaceFlags::class)->set(InterfaceFlags::LABELS_V2, false, 0, [], [$this->owner->id]);
        $session = ($this->called)();
        ($this->label)($session, 'Budget');
        app(LabelLists::class)->delete($this->team, $this->owner->id, 'budget');
        $store = fn () => DB::transaction(fn () => DB::table('capture_sessions')->where('id', $session->id)->update(['title' => 'Stored']));
        if (locksRows()) {
            // As a server before the setting: there the Undo was refused.
            DB::statement('SET @echoledger = 1 /*M!110602 , SESSION innodb_snapshot_isolation = ON */');
        }
        $happened = meanwhile('/^select id from capture_sessions where id in /', fn () => locksRows() ? hasToWait($store) : $store());

        expect(app(LabelLists::class)->restore($this->team, $this->owner->id, 'budget')['changed'])->toBe(1)->and($happened())->toBe(1)
            ->and(SessionLabel::query()->sole()->label)->toBe('Budget');
    });
});

describe('projects', function () {
    it('keeps no file of a project deleted while the file was stored', function () {
        $project = ($this->project)('Acme');
        $plain = RecordingFiles::tempPath('test');
        file_put_contents($plain, 'Scope of work');
        $happened = meanwhile('/^insert into client_files /', fn () => app(ProjectTree::class)->delete(Client::acrossPeople()->findOrFail($project->id)));

        expect(fn () => app(ClientWorkspace::class)->storeFile($project, $plain, 'scope.txt', 'text/plain', 13, $this->owner->id))
            ->toThrow(fn (ApiError $e) => expect($e->said())->toBe('Project not found.'))
            ->and($happened())->toBe(1)->and(ClientFile::query()->withoutGlobalScopes()->count())->toBe(0)
            ->and(Storage::disk('recordings')->allFiles())->toBe([]);
        Queue::assertNothingPushed();
        @unlink($plain);
    });

    it('puts the subprojects of a deleted one where it is now', function () {
        [$from, $to] = [($this->project)('From'), ($this->project)('To')];
        $middle = ($this->project)('Middle', $from);
        $inner = ($this->project)('Inner', $middle);
        $old = $middle->fresh();
        Client::acrossPeople()->whereKey($middle->id)->update(['parent_id' => $to->id]);
        app(ProjectTree::class)->delete($old);

        expect($inner->fresh()->parent_id)->toBe($to->id);
    });
});

/** The first query of each of the code's own transactions, the outermost ones only. */
function firstQueries(Closure $do): array
{
    $around = DB::transactionLevel();
    $first = [];
    $waiting = false;
    Event::listen(function (TransactionBeginning $event) use (&$waiting, $around): void {
        $waiting = $waiting || $event->connection->transactionLevel() === $around + 1;
    });
    DB::listen(function (QueryExecuted $event) use (&$waiting, &$first): void {
        if ($waiting) {
            $first[] = plainSql($event->sql);
            $waiting = false;
        }
    });
    $do();

    return $first;
}

it('locks first what everything else about it waits for', function (string $table, Closure $do) {
    $do = $do->bindTo($this);
    $first = firstQueries($do());

    expect($first)->not->toBe([])->and($first[0])->toMatch("/^select .* from {$table} where /");
})->with([
    'a file picked in the browser' => ['workspaces', fn () => fn () => app(ConsoleUploads::class)->start($this->owner, $this->team, ['name' => 'a.mp3', 'size' => 9, 'sha256' => hash('sha256', 'a'), 'type' => 'audio/mpeg'], 1024)],
    'a recording of a device' => ['workspaces', fn () => fn () => app(SessionLifecycle::class)->createWithArtifacts($this->device, Fixtures::sessionBody(Fixtures::audio(3000)))],
    'a change of a recording' => ['capture_sessions', function () {
        $session = Fx::session($this->owner);

        return fn () => app(LibraryOrganiser::class)->update($session, ['pinned' => true]);
    }],
    'a change of its labels' => ['workspaces', function () {
        $session = Fx::session($this->owner);

        return fn () => app(LibraryOrganiser::class)->update($session, ['labels' => ['Budget']]);
    }],
    'a change of many recordings' => ['capture_sessions', function () {
        $session = Fx::session($this->owner);

        return fn () => app(LibraryOrganiser::class)->bulk($this->team, [$session->id], 'pin');
    }],
    'a label on many recordings' => ['workspaces', function () {
        $session = Fx::session($this->owner);

        return fn () => app(LibraryOrganiser::class)->bulk($this->team, [$session->id], 'label', label: 'Budget');
    }],
    'the order of the labels' => ['workspaces', function () {
        ($this->label)(Fx::session($this->owner), 'Budget');

        return fn () => app(LabelLists::class)->order($this->team, $this->owner->id, ['budget']);
    }],
    'a recording sent to somebody' => ['workspaces', function () {
        Fx::user(['email' => 'ana@example.test']);
        $session = Fx::session($this->owner);

        return fn () => app(Teammates::class)->send($this->owner, $session, ['ana@example.test'], null);
    }],
    'a deleted project' => ['request_links', function () {
        $project = ($this->project)('Acme');

        return fn () => app(ProjectTree::class)->delete($project);
    }],
]);

it('locks all labels of the person before one is deleted', function () {
    ($this->label)(Fx::session($this->owner), 'Budget');
    ($this->label)(Fx::session($this->owner), 'Sales');
    $held = meanwhile('/^select \* from label_lists where workspace_id = \? and user_id = \? order by id asc/', fn () => null);
    $first = firstQueries(fn () => app(LabelLists::class)->delete($this->team, $this->owner->id, 'budget'));

    expect($first[0])->toMatch('/^select .* from workspaces where /')->and($held())->toBe(1)
        ->and(LabelList::query()->sole())->name->toBe('Sales')->position->toBe(0);
});
