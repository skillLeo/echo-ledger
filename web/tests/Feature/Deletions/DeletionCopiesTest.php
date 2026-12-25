<?php

declare(strict_types=1);

use App\Services\Backup\BackupCipher;
use App\Services\Backup\DatabaseDumper;
use App\Services\Deletions\DeletionCopies;
use App\Services\Deletions\DeletionLine;
use App\Services\Deletions\DeletionList;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/*
| The list off the server (DeletionCopies): sealed, within a minute of a delete, sent again until it arrived. What is in
| the bucket never gets shorter, whatever happens to the server's disk.
*/

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/el-copies-'.bin2hex(random_bytes(6));
    config([
        'filesystems.disks.backup-target' => ['driver' => 'local', 'root' => $this->root.'/target', 'throw' => true],
        'echoledger.backup.disk' => 'backup-target',
        'echoledger.backup.key' => 'base64:'.base64_encode(random_bytes(32)),
        'echoledger.backup.local_path' => $this->root.'/local',
        'echoledger.backup.status_file' => $this->root.'/status.json',
        'echoledger.tmp_dir' => $this->root.'/tmp',
        'echoledger.alerts.cache_store' => 'array',
    ]);
    Storage::forgetDisk('backup-target');
});

afterEach(fn () => (new Filesystem)->deleteDirectory($this->root));

/** @return list<string> the list's objects in the bucket */
function sentObjects(): array
{
    return array_map(basename(...), Storage::disk('backup-target')->files('deletions'));
}

/** The off-site target as one that cannot be reached: a file stands where its folder should be. */
function targetDown(string $root, bool $down): void
{
    config(['filesystems.disks.backup-target.root' => $down ? $root.'/blocked/target' : $root.'/target']);
    @mkdir($root, 0700, true);
    file_put_contents($root.'/blocked', 'in the way');
    Storage::forgetDisk('backup-target');
}

it('goes off the server sealed, and only when there is something new', function () {
    $copies = app(DeletionCopies::class);
    expect($copies->due())->toBeTrue(); // the day's file, also while nothing was deleted
    $this->artisan('echoledger:send-deletions')->assertSuccessful();
    expect($copies->due())->toBeFalse()->and(sentObjects())->toHaveCount(1);

    DeletionList::noteId('project', '01JZZZZZZZZZZZZZZZZZZZZZZZ', 1_700_000_000);
    expect($copies->due())->toBeTrue();
    $this->artisan('echoledger:send-deletions')->assertSuccessful();

    expect($copies->due())->toBeFalse()
        // The one from before is in it, so it went.
        ->and(sentObjects())->toHaveCount(1)->and(sentObjects()[0])->toMatch('/^'.now()->utc()->format('Ymd').'\.\d+\.[0-9a-f]{16}\.jsonl\.enc$/')
        ->and(Storage::disk('backup-target')->get('deletions/'.sentObjects()[0]))->toStartWith(BackupCipher::MAGIC)->not->toContain('01JZZZ')
        ->and(implode('', $copies->read()['files']))->toContain('"kind":"project","id":"01JZZZZZZZZZZZZZZZZZZZZZZZ"')
        ->and($copies->read()['problems'])->toBe([]);
    $this->artisan('echoledger:send-deletions')->expectsOutputToContain('Nothing new to send')->assertSuccessful();
});

it('is looked at every minute, by the server\'s own disk alone', function () {
    $event = collect(app(Schedule::class)->events())->first(fn (Event $e): bool => str_contains((string) $e->command, 'echoledger:send-deletions'));
    expect($event)->not->toBeNull()->and($event->expression)->toBe('* * * * *')->and($event->runInBackground)->toBeTrue();

    $this->artisan('echoledger:send-deletions')->assertSuccessful();
    targetDown($this->root, true); // a look at the bucket would fail
    expect($event->filtersPass(app()))->toBeFalse();
    DeletionList::noteId('file', '01JZZZZZZZZZZZZZZZZZZZZZZZ');
    expect($event->filtersPass(app()))->toBeTrue();
});

it('is tried again every minute, and tells after ten', function () {
    config(['echoledger.alerts.webhook_url' => 'https://alerts.example/hook']);
    Http::fake();
    Log::spy();
    targetDown($this->root, true);
    DeletionList::noteId('file', '01JZZZZZZZZZZZZZZZZZZZZZZZ');

    $this->artisan('echoledger:send-deletions')->assertFailed();
    $this->travel(9)->minutes();
    $this->artisan('echoledger:send-deletions')->assertFailed();
    Http::assertNothingSent();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => str_contains($m, 'could not be sent off the server'))->twice();

    $this->travel(2)->minutes();
    $this->artisan('echoledger:send-deletions')->assertFailed();
    Http::assertSent(fn (Request $r): bool => str_starts_with((string) $r['title'], 'The list of deletions does not reach the off-site backup'));

    targetDown($this->root, false);
    expect(app(DeletionCopies::class)->due())->toBeTrue();
    $this->artisan('echoledger:send-deletions')->assertSuccessful();
    expect(implode('', app(DeletionCopies::class)->read()['files']))->toContain('01JZZZZZZZZZZZZZZZZZZZZZZZ')
        // A failure later starts its ten minutes again.
        ->and(app(DeletionCopies::class)->failingMinutes())->toBe(0);
});

it('seals and sends the whole list again when the key changes', function () {
    $old = (string) config('echoledger.backup.key');
    DeletionList::noteId('file', '01JZZZZZZZZZZZZZZZZZZZZZZ1');
    $this->artisan('echoledger:send-deletions')->assertSuccessful();
    $this->travel(1)->days();
    DeletionList::noteId('file', '01JZZZZZZZZZZZZZZZZZZZZZZ2');
    $this->artisan('echoledger:send-deletions')->assertSuccessful();

    config(['echoledger.backup.key' => 'base64:'.base64_encode(random_bytes(32))]);
    expect(app(DeletionCopies::class)->read()['problems'])->toHaveCount(2)->and(app(DeletionCopies::class)->due())->toBeTrue();
    $this->artisan('echoledger:send-deletions')->expectsOutputToContain('Sent: 2 days')->assertSuccessful();

    // Both days open with the new key; those sealed with the old one went, as their lines are in the new ones.
    $read = app(DeletionCopies::class)->read();
    expect($read['problems'])->toBe([])->and(implode('', $read['files']))->toContain('ZZ1"')->toContain('ZZ2"')->and(sentObjects())->toHaveCount(2);
    config(['echoledger.backup.key' => $old]);
    expect(app(DeletionCopies::class)->read()['files'])->toBe([]);
});

it('keeps an object whose lines the server does not have any more', function () {
    DeletionList::noteId('file', '01JZZZZZZZZZZZZZZZZZZZZZZ1');
    $this->artisan('echoledger:send-deletions')->assertSuccessful();
    // The server's disk is put back to how it was before that delete.
    array_map(unlink(...), glob(app(DeletionList::class)->folder().'/*') ?: []);
    DeletionList::noteId('file', '01JZZZZZZZZZZZZZZZZZZZZZZ2');

    $this->artisan('echoledger:send-deletions')->assertSuccessful();

    expect(sentObjects())->toHaveCount(2)->and(implode('', app(DeletionCopies::class)->read()['files']))->toContain('ZZ1"')->toContain('ZZ2"');
});

it('never goes off the server open', function () {
    config(['echoledger.backup.key' => null]);
    DeletionList::noteId('file', '01JZZZZZZZZZZZZZZZZZZZZZZZ');

    $this->artisan('echoledger:send-deletions')->expectsOutputToContain('BACKUP_ENCRYPTION_KEY')->assertFailed();
    expect(sentObjects())->toBe([]);
});

it('says what it cannot read: a wrong key, a file that was changed, a name that is not the list\'s', function () {
    DeletionList::noteId('file', '01JZZZZZZZZZZZZZZZZZZZZZZZ');
    $this->artisan('echoledger:send-deletions')->assertSuccessful();
    $disk = Storage::disk('backup-target');
    $sealed = (string) $disk->get('deletions/'.sentObjects()[0]);
    $disk->put('deletions/20261201.12.0123456789abcdef.jsonl.enc', $sealed);
    $disk->put('deletions/20261202.jsonl.enc', $sealed);
    $disk->put('deletions/'.sentObjects()[2], substr($sealed, 0, -3).'xyz');

    $problems = app(DeletionCopies::class)->read()['problems'];
    expect($problems)->toHaveCount(3)->and(implode(' ', $problems))->toContain('20261201.12.')->toContain('20261202.jsonl.enc');
});

it('uses nothing from the bucket that the server did not seal for that day', function () {
    $this->artisan('echoledger:send-deletions')->assertSuccessful();
    [$ours] = sentObjects();
    $today = now()->utc()->format('Ymd');
    $disk = Storage::disk('backup-target');
    // A list from someone without the key, and today's empty file as if nothing was deleted on another day either.
    $disk->put("deletions/{$today}.jsonl", (new DeletionLine('account', '7', null, now()->getTimestamp()))->json()."\n");
    $disk->put('deletions/20261201'.substr($ours, 8), (string) $disk->get('deletions/'.$ours));

    $read = app(DeletionCopies::class)->read();
    expect(array_keys($read['files']))->toBe([$ours])->and($read['problems'])->toHaveCount(2)
        ->and(implode(' ', $read['problems']))->toContain("{$today}.jsonl was not used: it is not sealed")->toContain('20261201'.substr($ours, 8).' was not used: it does not hold what its name says');
    // The key as someone types it from a password manager, without its first word, is the same key.
    config(['echoledger.backup.key' => substr((string) config('echoledger.backup.key'), strlen('base64:'))]);
    expect(array_keys(app(DeletionCopies::class)->read()['files']))->toBe([$ours]);
});

it('lets go of old days with the nightly backup, never of one an older backup still needs', function () {
    app()->instance(DatabaseDumper::class, new class extends DatabaseDumper
    {
        public function dump(string $target): int
        {
            return (int) file_put_contents($target, (string) gzencode('-- a dump'));
        }
    });
    config(['echoledger.deletions.keep_days' => 3, 'echoledger.backup.local_keep' => 2]);
    $days = [];
    foreach (range(1, 8) as $_) {
        $days[] = now()->utc()->format('Ymd');
        DeletionList::noteId('file', '01JZZZZZZZZZZZZZZZZZZZZZZZ');
        $this->artisan('echoledger:send-deletions')->assertSuccessful();
        $this->artisan('echoledger:backup', ['--database-only' => true])->assertSuccessful();
        $this->travel(1)->days();
    }
    $kept = fn (): array => array_map(fn (string $name): string => substr($name, 0, 8), array_keys(app(DeletionList::class)->files()));

    // The off-site copies of the first night are still there (30 days), so every day is.
    expect($kept())->toBe($days)->and(sentObjects())->toHaveCount(8);

    // Once only newer backups are left, the days before the oldest of them go, here and there.
    $disk = Storage::disk('backup-target');
    $disk->delete(array_slice($disk->files('db'), 0, 6));
    $this->artisan('echoledger:backup', ['--database-only' => true])->assertSuccessful();
    expect($kept())->toBe(array_slice($days, -3))->and(sentObjects())->toHaveCount(3);
});
