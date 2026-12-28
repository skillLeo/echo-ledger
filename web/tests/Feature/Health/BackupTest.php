<?php

declare(strict_types=1);

use App\Models\RequestLink;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Models\User;
use App\Services\Backup\BackupCipher;
use App\Services\Backup\Backups;
use App\Services\Backup\DatabaseDumper;
use App\Services\Deletions\RestoredCopy;
use App\Services\Health\ErrorAlerts;
use App\Services\Workspaces\Workspaces;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/*
| QA-H01: recordings were in no backup, and the database was copied only on deploy days, on the same server. Now a
| nightly `echoledger:backup` dumps the database (encrypted with BACKUP_ENCRYPTION_KEY), keeps the newest copies here,
| and with an off-site target set copies the database and every stored recording there, mirroring deletions.
*/

const BACKUP_SQL = "CREATE TABLE users (id integer);\nINSERT INTO users VALUES (1);\n";

beforeEach(function () {
    $this->backupRoot = sys_get_temp_dir().'/el-backup-'.bin2hex(random_bytes(6));
    config([
        'echoledger.backup.local_path' => $this->backupRoot.'/local',
        'echoledger.backup.status_file' => $this->backupRoot.'/status.json',
        'echoledger.backup.key' => 'base64:'.base64_encode(random_bytes(32)),
        'echoledger.backup.local_keep' => 7,
        'echoledger.alerts.cache_store' => 'array',
        'echoledger.alerts.email' => 'owner@example.test',
        'echoledger.tmp_dir' => $this->backupRoot.'/tmp',
        // Folders of this test alone: Storage::fake() shares one folder per disk between parallel test processes.
        'filesystems.disks.recordings' => ['driver' => 'local', 'root' => $this->backupRoot.'/recordings', 'throw' => true],
    ]);
    Storage::forgetDisk('recordings');
    // The database as a small gzipped dump: the dump itself is tested on its own below.
    app()->instance(DatabaseDumper::class, new class extends DatabaseDumper
    {
        public function dump(string $target): int
        {
            file_put_contents($target, gzencode(BACKUP_SQL));

            return (int) filesize($target);
        }
    });
});

afterEach(function () {
    if (is_dir($this->backupRoot)) {
        (new Filesystem)->deleteDirectory($this->backupRoot);
    }
});

/** @return list<string> the database files kept on this server */
function backupLocalDumps(): array
{
    $files = glob(config('echoledger.backup.local_path').'/db/db-*') ?: [];
    sort($files);

    return $files;
}

/** An off-site target: a disk of config/filesystems.php (BACKUP_DISK), here a folder of this test. */
function backupOffsite(): void
{
    config(['filesystems.disks.backup-target' => ['driver' => 'local', 'root' => dirname((string) config('echoledger.backup.local_path')).'/target', 'throw' => true],
        'echoledger.backup.disk' => 'backup-target']);
    Storage::forgetDisk('backup-target');
}

describe('the database', function () {
    it('is dumped, encrypted and kept on this server when no off-site target is set', function () {
        Storage::disk('recordings')->put('files/2026/12/a.elr', 'sealed-audio');

        $this->artisan('echoledger:backup')->expectsOutputToContain('No off-site target is set')->assertSuccessful();

        $dumps = backupLocalDumps();
        expect($dumps)->toHaveCount(1)->and($dumps[0])->toEndWith('.sql.gz.enc')
            ->and(file_get_contents($dumps[0]))->toStartWith(BackupCipher::MAGIC)->not->toContain('INSERT INTO')
            ->and(decoct(fileperms($dumps[0]) & 0777))->toBe('600')
            ->and(json_decode((string) file_get_contents(config('echoledger.backup.status_file')), true))->toMatchArray(['ok' => true, 'encrypted' => true]);

        // The restore: the same key opens it.
        $this->artisan('echoledger:backup-decrypt', ['file' => $dumps[0], 'output' => $this->backupRoot.'/restored.sql.gz'])->assertSuccessful();
        expect(gzdecode((string) file_get_contents($this->backupRoot.'/restored.sql.gz')))->toBe(BACKUP_SQL);
    });

    it('keeps only the newest copies here', function () {
        config(['echoledger.backup.local_keep' => 2]);
        foreach (range(1, 3) as $_) {
            $this->artisan('echoledger:backup', ['--database-only' => true])->assertSuccessful();
            $this->travel(1)->days();
        }

        expect(backupLocalDumps())->toHaveCount(2)->and(basename(backupLocalDumps()[1]))->toStartWith('db-'.now()->subDay()->utc()->format('Ymd'));
    });

    it('never goes off the server unencrypted', function () {
        backupOffsite();
        config(['echoledger.backup.key' => null, 'echoledger.alerts.webhook_url' => 'https://alerts.example/hook']);
        Http::fake();
        Log::spy();
        Storage::disk('recordings')->put('files/2026/12/a.elr', 'sealed-audio');

        $this->artisan('echoledger:backup')->expectsOutputToContain('Set BACKUP_ENCRYPTION_KEY')->assertFailed();

        expect(Storage::disk('backup-target')->files('db'))->toBe([])
            // The recordings are encrypted already: they still go.
            ->and(Storage::disk('backup-target')->get('recordings/files/2026/12/a.elr'))->toBe('sealed-audio');
        Log::shouldHaveReceived('critical')->withArgs(fn (string $m): bool => str_contains($m, 'The backup did not finish'));
        Http::assertSent(fn (Request $r): bool => $r['title'] === 'The backup did not finish on echoledger.test');
    });

    it('dumps MySQL with --single-transaction, the password only in the environment', function () {
        app()->instance(DatabaseDumper::class, new class extends DatabaseDumper
        {
            /** There is no server behind this connection to ask for its time zone. */
            protected function clock(string $connection): ?string
            {
                return '1767207600 1782846000';
            }
        });
        config(['database.connections.backup_mysql' => ['driver' => 'mysql', 'host' => 'db.internal', 'port' => 3306, 'database' => 'echoledger',
            'username' => 'el', 'password' => 'a-db-password'], 'echoledger.backup.connection' => 'backup_mysql']);
        $this->freezeSecond();
        Process::fake(function (PendingProcess $process) {
            $file = collect($process->command)->first(fn (string $a): bool => str_starts_with($a, '--result-file='));
            file_put_contents(substr((string) $file, strlen('--result-file=')), BACKUP_SQL);

            return Process::result();
        });
        $target = $this->backupRoot.'/dump.sql.gz';
        @mkdir($this->backupRoot, 0700, true);

        // Around it stands the mark that keeps a restored site closed (Deletions\RestoredCopy).
        [$head, $tail] = RestoredCopy::sql(now()->getTimestamp(), '1767207600 1782846000');
        expect(app(DatabaseDumper::class)->dump($target))->toBeGreaterThan(0)
            ->and(gzdecode((string) file_get_contents($target)))->toBe($head.BACKUP_SQL.$tail)
            ->and(file_exists($target.'.raw'))->toBeFalse();
        Process::assertRan(fn (PendingProcess $p): bool => in_array('--single-transaction', $p->command, true)
            && in_array('--host=db.internal', $p->command, true) && in_array('--user=el', $p->command, true)
            && end($p->command) === 'echoledger'
            && ! str_contains(implode(' ', $p->command), 'a-db-password')
            && $p->environment['MYSQL_PWD'] === 'a-db-password');
    });

    it('fails with mysqldump\'s words when the dump fails', function () {
        app()->forgetInstance(DatabaseDumper::class);
        config(['database.connections.backup_mysql' => ['driver' => 'mysql', 'host' => 'db.internal', 'database' => 'echoledger', 'username' => 'el', 'password' => 'x'],
            'echoledger.backup.connection' => 'backup_mysql']);
        Process::fake(['*' => Process::result(errorOutput: 'mysqldump: Got error: 1045: Access denied', exitCode: 2)]);

        $this->artisan('echoledger:backup')->expectsOutputToContain('Access denied')->assertFailed();
        expect(backupLocalDumps())->toBe([]);
    });
});

describe('the recordings, off the server', function () {
    it('copies every stored file but upload parts and exports, then only what changed, and keeps what was erased aside for 30 days', function () {
        backupOffsite();
        $source = Storage::disk('recordings');
        $source->put('files/2026/12/a.elr', 'sealed-audio-a');
        $source->put('files/2026/12/b.elr', 'sealed-audio-b');
        $source->put('screens/s1.elr', 'sealed-screen');
        $source->put('parts/01J/0.part', 'plaintext-part');
        $source->put('exports/x.zip.elr', 'an-export');

        $this->artisan('echoledger:backup')->expectsOutputToContain('Recordings: 3 copied')->assertSuccessful();
        $target = Storage::disk('backup-target');
        expect($target->allFiles('recordings'))->toEqualCanonicalizing(['recordings/files/2026/12/a.elr', 'recordings/files/2026/12/b.elr', 'recordings/screens/s1.elr'])
            ->and($target->files('db'))->toHaveCount(1)->and($target->files('db')[0])->toEndWith('.sql.gz.enc');

        $this->artisan('echoledger:backup')->expectsOutputToContain('Recordings: 0 copied')->assertSuccessful();

        $source->put('files/2026/12/b.elr', 'sealed-audio-b-longer');
        $source->delete('screens/s1.elr');
        $this->artisan('echoledger:backup')->expectsOutputToContain('Recordings: 1 copied')->expectsOutputToContain('1 removed')->assertSuccessful();
        expect($target->get('recordings/files/2026/12/b.elr'))->toBe('sealed-audio-b-longer')
            ->and($target->exists('recordings/screens/s1.elr'))->toBeFalse()
            // Kept aside for the backup days, then gone.
            ->and($target->get('removed/'.now()->utc()->format('Ymd').'/recordings/screens/s1.elr'))->toBe('sealed-screen');

        $this->travel(31)->days();
        $this->artisan('echoledger:backup')->assertSuccessful();
        expect($target->allFiles('removed'))->toBe([])->and($target->allFiles('recordings'))->toHaveCount(2);
    });

    it('copies only the encrypted folders, never a plaintext work folder or a temp file', function () {
        backupOffsite();
        $source = Storage::disk('recordings');
        $source->put('files/2026/12/a.elr', 'sealed-audio');
        $source->put('client-files/7/f.elr', 'sealed-file');
        $source->put('payment-proofs/2026/12/p.elr', 'sealed-receipt');
        $source->put('avatars/9/3-128.elr', 'sealed-picture');
        // The Call Assistant's saved documents (a CV) and a meeting prep's files are lasting user data too.
        $source->put('assist-library/9/01KDOC.elr', 'sealed-cv');
        $source->put('assist-prep/01KPREP/01KITEM.elr', 'sealed-prep-file');
        // Plaintext on its way in, or anything the app may write there one day: never off the server.
        $source->put('request-parts/01J/0.part', 'plaintext-audio-from-a-request-link');
        $source->put('parts/01K/0.part', 'plaintext-part');
        $source->put('files/2026/12/a.elr.tmp', 'half-written');
        $source->put('files/2026/12/notes.txt', 'plaintext');
        $source->put('new-feature/x.elr', 'unknown folder');

        $this->artisan('echoledger:backup')->assertSuccessful();

        expect(Storage::disk('backup-target')->allFiles('recordings'))->toEqualCanonicalizing([
            'recordings/files/2026/12/a.elr', 'recordings/client-files/7/f.elr', 'recordings/payment-proofs/2026/12/p.elr',
            'recordings/avatars/9/3-128.elr', 'recordings/assist-library/9/01KDOC.elr', 'recordings/assist-prep/01KPREP/01KITEM.elr',
        ]);
    });

    it('copies the files a request message keeps once it is sent, never one that was not', function () {
        backupOffsite();
        $user = User::factory()->create();
        $workspace = app(Workspaces::class)->createFor($user, 'Studio')->id;
        $link = RequestLink::acrossPeople()->create(['workspace_id' => $workspace, 'user_id' => $user->id, 'token_hash' => str_repeat('a', 64), 'title' => 'Files']);
        $message = RequestSubmission::acrossPeople()->create(['request_link_id' => $link->id, 'workspace_id' => $workspace, 'user_id' => $user->id,
            'message_html' => '<p>Hi</p>', 'message_text' => 'Hi', 'message_chars' => 2]);
        $source = Storage::disk('recordings');
        $held = function (string $name, ?string $submission) use ($link, $source): string {
            $path = 'request-held/'.$link->id.'/'.$name.'.elr';
            $source->put($path, 'sealed-'.$name);
            $link->uploads()->create(['kind' => 'file', 'name' => $name.'.txt', 'size_bytes' => 5, 'sha256' => str_repeat('b', 64), 'status' => 'ready',
                'path' => $path, 'request_submission_id' => $submission, 'chunk_size_bytes' => 1024, 'total_chunks' => 1]);

            return $path;
        };
        $sent = $held('sent', $message->id);
        $picked = $held('picked', null);
        // A file no upload points to is on its way out (TempFileSweeper).
        $source->put('request-held/'.$link->id.'/nobodys.elr', 'sealed-nobodys');

        $this->artisan('echoledger:backup')->expectsOutputToContain('Recordings: 1 copied')->assertSuccessful();
        $target = Storage::disk('backup-target');
        expect($target->allFiles('recordings'))->toBe(['recordings/'.$sent])->and($target->get('recordings/'.$sent))->toBe('sealed-sent');

        // Its sender presses Send: the next night has it. The message deleted: its file leaves the copy as any other.
        RequestUpload::query()->where('path', $picked)->update(['request_submission_id' => $message->id]);
        $source->delete($sent);
        RequestUpload::query()->where('path', $sent)->update(['path' => null]);
        $this->artisan('echoledger:backup')->expectsOutputToContain('Recordings: 1 copied')->expectsOutputToContain('1 removed')->assertSuccessful();
        expect($target->allFiles('recordings'))->toBe(['recordings/'.$picked])
            ->and($target->allFiles('removed'))->toBe(['removed/'.now()->utc()->format('Ymd').'/recordings/'.$sent]);
    });

    it('knows every folder the app keeps sealed files in', function () {
        $folders = [];
        foreach ((new Filesystem)->allFiles(app_path()) as $file) {
            foreach (preg_grep('/\.elr[\'"]|freshKey\(/', explode("\n", $file->getContents())) ?: [] as $line) {
                preg_match_all('~[\'"]([a-z]+(?:-[a-z]+)*/)~', $line, $found);
                array_push($folders, ...$found[1]);
            }
        }
        $folders = array_values(array_unique($folders));
        // A new one is copied, or named here with the reason: an export is made again from what is kept.
        $copied = (new ReflectionClassConstant(Backups::class, 'ENCRYPTED_FOLDERS'))->getValue();
        expect($folders)->toContain('files/', 'client-files/', 'request-held/')->and(array_values(array_diff($folders, $copied)))->toBe(['exports/']);
    });

    it('keeps erased files aside under the target\'s own folder, with BACKUP_PREFIX and a local copy of the recordings', function () {
        backupOffsite();
        config(['echoledger.backup.prefix' => 'server-a', 'echoledger.backup.local_recordings' => true]);
        $source = Storage::disk('recordings');
        $source->put('files/2026/12/a.elr', 'sealed-a');
        $source->put('files/2026/12/b.elr', 'sealed-b');
        $this->artisan('echoledger:backup')->assertSuccessful();

        $source->delete('files/2026/12/b.elr');
        $this->artisan('echoledger:backup')->assertSuccessful();

        $day = now()->utc()->format('Ymd');
        expect(Storage::disk('backup-target')->exists("server-a/removed/{$day}/recordings/files/2026/12/b.elr"))->toBeTrue()
            ->and(Storage::disk('backup-target')->exists('server-a/recordings/files/2026/12/a.elr'))->toBeTrue();
        $local = config('echoledger.backup.local_path');
        expect(is_file("{$local}/removed/{$day}/recordings/files/2026/12/b.elr"))->toBeTrue()
            ->and(is_file("{$local}/recordings/files/2026/12/a.elr"))->toBeTrue()
            ->and(glob("{$local}/*dings*") ?: [])->toBe(["{$local}/recordings"]);
    });

    it('never empties the copy when the recordings look gone all at once', function () {
        backupOffsite();
        foreach (range(1, 60) as $i) {
            Storage::disk('backup-target')->put("recordings/files/2026/12/{$i}.elr", 'sealed');
        }

        $this->artisan('echoledger:backup')->expectsOutputToContain('more than a run removes at once')->assertFailed();
        expect(Storage::disk('backup-target')->allFiles('recordings'))->toHaveCount(60);

        $this->artisan('echoledger:backup', ['--allow-removals' => true])->assertSuccessful();
        expect(Storage::disk('backup-target')->allFiles('recordings'))->toBe([])
            ->and(Storage::disk('backup-target')->allFiles('removed'))->toHaveCount(60);
    });

    it('keeps off-site database copies for the backup days', function () {
        backupOffsite();
        config(['echoledger.backup.keep_days' => 30]);
        $this->artisan('echoledger:backup', ['--database-only' => true])->assertSuccessful();
        $this->travel(31)->days();
        $this->artisan('echoledger:backup', ['--database-only' => true])->assertSuccessful();

        expect(Storage::disk('backup-target')->files('db'))->toHaveCount(1)
            ->and(basename(Storage::disk('backup-target')->files('db')[0]))->toStartWith('db-'.now()->utc()->format('Ymd'));
    });

    it('tells that it is over only when the recordings were copied too, not after a run of the database alone', function () {
        backupOffsite();
        foreach (range(1, 60) as $i) {
            Storage::disk('backup-target')->put("recordings/files/2026/12/{$i}.elr", 'sealed');
        }
        $this->artisan('echoledger:backup')->assertFailed();
        expect(ErrorAlerts::isOpen('backup'))->toBeTrue();

        $this->travel(6)->hours();
        $this->artisan('echoledger:backup', ['--database-only' => true])->assertSuccessful();
        expect(ErrorAlerts::isOpen('backup'))->toBeTrue('the recordings are still in no copy');

        $this->artisan('echoledger:backup', ['--allow-removals' => true])->assertSuccessful();
        expect(ErrorAlerts::isOpen('backup'))->toBeFalse();
    });

    it('checks the target with a small file it removes again', function () {
        $this->artisan('echoledger:backup', ['--check' => true])->expectsOutputToContain('No off-site target is set')->assertFailed();

        backupOffsite();
        $this->artisan('echoledger:backup', ['--check' => true])->expectsOutputToContain('The off-site target works.')->assertSuccessful();
        expect(Storage::disk('backup-target')->allFiles())->toBe([]);
    });

    it('runs every night at 02:00 Pakistan time', function () {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'echoledger:backup'));
        expect($event)->not->toBeNull()->and($event->expression)->toBe('0 2 * * *')->and($event->timezone)->toBe('Asia/Karachi');
    });
});

describe('the encryption', function () {
    it('refuses a file that was changed, cut short or opened with another key', function () {
        @mkdir($this->backupRoot, 0700, true);
        $plain = $this->backupRoot.'/plain';
        file_put_contents($plain, random_bytes(2 * 1024 * 1024 + 17));
        $cipher = BackupCipher::configured();
        $cipher->encryptFile($plain, $this->backupRoot.'/sealed');
        $cipher->decryptFile($this->backupRoot.'/sealed', $this->backupRoot.'/opened');
        expect(md5_file($this->backupRoot.'/opened'))->toBe(md5_file($plain));

        $sealed = (string) file_get_contents($this->backupRoot.'/sealed');
        file_put_contents($this->backupRoot.'/changed', substr_replace($sealed, chr(ord($sealed[100]) ^ 1), 100, 1));
        file_put_contents($this->backupRoot.'/short', substr($sealed, 0, -100));
        expect(fn () => $cipher->decryptFile($this->backupRoot.'/changed', $this->backupRoot.'/o1'))->toThrow(RuntimeException::class, 'damaged')
            ->and(fn () => $cipher->decryptFile($this->backupRoot.'/short', $this->backupRoot.'/o2'))->toThrow(RuntimeException::class)
            ->and(fn () => (new BackupCipher(random_bytes(32)))->decryptFile($this->backupRoot.'/sealed', $this->backupRoot.'/o3'))->toThrow(RuntimeException::class, 'key is wrong')
            ->and(file_exists($this->backupRoot.'/o1'))->toBeFalse();
    });
});
