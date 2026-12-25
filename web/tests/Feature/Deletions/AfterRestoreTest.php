<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Models\AuditEvent;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\Device;
use App\Models\LabelList;
use App\Models\ProviderDeletion;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Models\SentItem;
use App\Models\SessionLabel;
use App\Models\ShareLink;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceInviteLink;
use App\Models\WorkspaceMember;
use App\Services\Accounts\AccountDeletion;
use App\Services\Accounts\AccountEraser;
use App\Services\Accounts\EmailCodes;
use App\Services\Accounts\Invitations;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Deletions\DeletionCopies;
use App\Services\Deletions\DeletionLine;
use App\Services\Deletions\DeletionList;
use App\Services\Deletions\RestoredAccounts;
use App\Services\Deletions\RestoredCopy;
use App\Services\InterfaceFlags;
use App\Services\Lists\LabelLists;
use App\Services\Projects\ProjectTree;
use App\Services\RecordingCipher;
use App\Services\ShareLinks;
use App\Services\Sharing\RequestSubmissionChanges;
use App\Services\Sharing\RequestSubmissionView;
use App\Services\Staff\Customers;
use App\Services\Storage\RecordingFiles;
use App\Services\Workspaces\WorkspaceEraser;
use App\Services\Workspaces\Workspaces;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Deletions\Support\DeletionWorld;
use Tests\Feature\Deletions\Support\SiteBackup;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| `echoledger:after-restore`: it shows in counts what came back with a backup, does it again when told to, and opens the
| site. What each kind does is in AfterRestoreKindsTest.php; here is the command around it: when it stops, what it never
| touches, and that nobody hears of it.
*/

beforeEach(fn () => Fx::fakeRecordingsDisk());
afterEach(fn () => Fx::cleanupDisks());

/** Runs the command and returns what it printed, with its exit code in front. */
function afterRestore(array $options = []): string
{
    return Artisan::call('echoledger:after-restore', $options).' '.Artisan::output();
}

function applyAfterRestore(array $options = []): string
{
    return afterRestore(['--apply' => true, '--force' => true, ...$options]);
}

/** Someone with a recording, deleted an hour after the backup that is then put back. */
function deletedAccountIsBack(): User
{
    $person = Fx::user(['name' => 'Ada Secret', 'email' => 'ada@secret.test']);
    Fx::readyRecording(Fx::session($person, null, ['title' => 'Secret call', 'client_id' => Fx::client($person, 'Secret project')->id]), 'secret audio');
    $backup = SiteBackup::make();
    test()->travel(1)->hours();
    app(AccountEraser::class)->erase($person->fresh());
    test()->travel(1)->hours();
    $backup->restore();

    return $person;
}

describe('counts first', function () {
    it('shows what came back, in numbers and without a name, and changes nothing', function () {
        $person = deletedAccountIsBack();
        $before = SiteBackup::rows();

        $said = afterRestore();

        expect($said)->toStartWith('0 ')->toContain('accounts: 1, with 1 recordings and 1 projects (number '.$person->id.')')->toContain('Nothing was changed')
            ->not->toContain('Secret')->not->toContain('secret')->not->toContain('Ada')
            ->and(SiteBackup::rows())->toEqual($before)->and(SiteBackup::closed())->toBeTrue();
    });

    it('deletes only after a yes', function () {
        $person = deletedAccountIsBack();

        $this->artisan('echoledger:after-restore', ['--apply' => true])->expectsConfirmation('Delete this again, sign everyone out and open the site now?', 'no')->assertFailed();
        expect(User::query()->whereKey($person->id)->exists())->toBeTrue()->and(SiteBackup::closed())->toBeTrue();

        $this->artisan('echoledger:after-restore', ['--apply' => true])->expectsConfirmation('Delete this again, sign everyone out and open the site now?', 'yes')->assertSuccessful();
        expect(User::query()->whereKey($person->id)->exists())->toBeFalse()->and(SiteBackup::closed())->toBeFalse()
            ->and(CaptureSession::acrossPeople()->withTrashed()->where('user_id', $person->id)->exists())->toBeFalse()
            ->and(Storage::disk('recordings')->allFiles('files'))->toBe([])
            ->and(AuditEvent::query()->where('event', 'restored_backup_opened')->value('summary'))->toStartWith('Restored backup: ')->toContain('accounts: 1');
    });

    it('does nothing on a site that is no restored copy', function () {
        $person = Fx::user();
        DeletionList::noteId('account', (string) $person->id, $person->created_at->getTimestamp());

        expect(afterRestore())->toStartWith('0 ')->toContain('not a restored copy')
            ->and(applyAfterRestore())->toStartWith('1 ')
            ->and(applyAfterRestore(['--no-mark' => true]))->toStartWith('1 ')->toContain('php artisan down')
            ->and(User::query()->whereKey($person->id)->exists())->toBeTrue();
    });
});

describe('never the wrong one', function () {
    it('leaves a row alone that has a deleted one\'s number', function () {
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        $gone = Fx::user();
        app(AccountEraser::class)->erase($gone);
        $this->travel(1)->hours();
        $backup->restore();
        expect(applyAfterRestore())->toStartWith('0 ');
        // The number is given out again, as MariaDB does after a restore.
        $this->travel(1)->minutes();
        $new = Fx::user();
        SiteBackup::inAnyOrder(function () use ($new, $gone): void {
            DB::table('users')->where('id', $new->id)->update(['id' => $gone->id + 1000]);
            DB::table('users')->where('id', $gone->id + 1000)->update(['id' => $gone->id]);
        });
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        $backup->restore();

        // The whole list is asked, from before this backup too: no line of it is about the new person.
        SiteBackup::down();
        RestoredCopy::clear();
        expect(applyAfterRestore(['--no-mark' => true]))->toStartWith('0 ')->toContain('nothing had to be deleted again')
            ->and(User::query()->whereKey($gone->id)->value('email'))->toBe($new->email);
    });

    it('does not go back to before the backup', function () {
        $session = Fx::session(Fx::user());
        $session->delete();
        $this->travel(1)->hours();
        $session->restore();
        $link = app(ShareLinks::class)->create($session, 3600 * 24, null, false, null)['link'];
        $this->travel(1)->hours();
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        $backup->restore();

        expect(applyAfterRestore())->toStartWith('0 ')->toContain('nothing had to be deleted again')
            ->and(CaptureSession::acrossPeople()->whereKey($session->id)->exists())->toBeTrue()
            ->and(ShareLink::query()->whereKey($link->id)->value('revoked_at'))->toBeNull();
    });

    it('counts what was deleted while the backup was being made', function (int $seconds) {
        $project = Fx::client(Fx::user());
        $backup = SiteBackup::make(); // the copy has it still
        $this->travel($seconds)->seconds();
        $project->delete();
        $this->travel(1)->hours();
        $backup->restore();

        expect(applyAfterRestore())->toContain('projects: 1')->and(Client::acrossPeople()->whereKey($project->id)->exists())->toBeFalse();
    })->with(['in the same second' => 0, 'minutes later' => 240, 'by a clock that was put back meanwhile' => -120]);
});

describe('it stops', function () {
    it('on an import that broke off, whatever else it is told', function () {
        SiteBackup::make()->restore(complete: false);

        foreach ([[], ['--apply' => true, '--force' => true], ['--apply' => true, '--force' => true, '--incomplete' => true, '--no-mark' => true]] as $options) {
            expect(afterRestore($options))->toStartWith('1 ')->toContain('stopped before its end');
        }
        expect(SiteBackup::closed())->toBeTrue();
    });

    it('on a database older than the app', function () {
        SiteBackup::make()->restore();
        DB::table('migrations')->orderByDesc('id')->limit(1)->delete();

        expect(applyAfterRestore(['--incomplete' => true]))->toStartWith('1 ')->toContain('php artisan migrate --force')->and(SiteBackup::closed())->toBeTrue();
    });

    it('on a gap in the list, until it is told to go on', function (Closure $damage, string $said) {
        $person = deletedAccountIsBack();
        $damage((string) config('echoledger.deletions.path'));

        expect(applyAfterRestore())->toStartWith('1 ')->toContain($said)->and(SiteBackup::closed())->toBeTrue()
            ->and(User::query()->whereKey($person->id)->exists())->toBeTrue()
            ->and(applyAfterRestore(['--incomplete' => true]))->toStartWith('0 ')->and(SiteBackup::closed())->toBeFalse();
    })->with([
        'there is no list' => [fn (string $folder) => (new Filesystem)->deleteDirectory($folder), 'No list of deletions was found'],
        'a line is damaged' => [fn (string $folder) => file_put_contents(glob($folder.'/*.jsonl')[0], '{"kind":"proj', FILE_APPEND), 'cannot be read: 1'],
        'a line is of a kind only a newer version knows' => [fn (string $folder) => file_put_contents(glob($folder.'/*.jsonl')[0], (new DeletionLine('hologram', '1', 1, now()->getTimestamp()))->json()."\n", FILE_APPEND), 'does not know (hologram): 1'],
        'a file has a name of its own' => [fn (string $folder) => file_put_contents($folder.'/copy of 20261225.jsonl', ''), 'copy of 20261225.jsonl'],
        'the bucket cannot be read' => [fn () => config(['echoledger.backup.disk' => 'no-such-disk']), 'The off-site copy of the list could not be read'],
    ]);

    it('on a day without a file, and says which', function () {
        $person = Fx::user();
        $this->travelTo('2026-12-20 12:00');
        app(DeletionList::class)->openDay();
        $backup = SiteBackup::make();
        $this->travelTo('2026-12-22 12:00');
        app(DeletionList::class)->openDay();
        $this->travelTo('2026-12-23 12:00');
        $backup->restore();

        expect(applyAfterRestore())->toStartWith('1 ')->toContain('no file for 2026-12-21:')->toContain('The newest day of the list: 2026-12-22.')
            ->and(applyAfterRestore(['--incomplete' => true]))->toStartWith('0 ')->and(User::query()->whereKey($person->id)->exists())->toBeTrue();
    });

    it('before the stored files are back', function (int $there, int $missing, bool $stops) {
        deletedAccountIsBack();
        $theirs = Storage::disk('recordings')->allFiles('files');
        $person = Fx::user();
        foreach (range(1, $there) as $i) {
            Fx::readyRecording(Fx::session($person), 'audio '.$i);
        }
        $files = array_values(array_diff(Storage::disk('recordings')->allFiles('files'), $theirs));
        // Those of the deleted account are not asked for: on a server that kept its disk they are gone by right.
        Storage::disk('recordings')->delete([...$theirs, ...array_slice($files, 0, $missing)]);

        expect(applyAfterRestore())->toStartWith($stops ? '1 ' : '0 ')->toContain("{$missing} of {$there} stored recordings")->and(SiteBackup::closed())->toBe($stops);
    })->with(['none is there' => [3, 3, true], 'some are not there' => [4, 1, true], 'one of many was lost before: it only says so' => [12, 1, false]]);

    it('on a copy without a mark from a database server with another time zone', function () {
        $person = deletedAccountIsBack();
        $later = DB::raw(SiteBackup::onSqlite() ? "datetime(created_at, '+5 hours')" : 'date_add(created_at, interval 5 hour)');
        foreach (['users', 'workspaces', 'workspace_user', 'client_contacts', 'client_keyterms'] as $table) {
            DB::table($table)->update(['created_at' => $later]);
        }
        SiteBackup::down();
        RestoredCopy::clear();

        expect(applyAfterRestore(['--no-mark' => true]))->toStartWith('1 ')->toContain('has another time zone')->and(User::query()->whereKey($person->id)->exists())->toBeTrue();
    });

    it('when one could not be deleted: the site stays closed, and it is done at the next run', function () {
        $person = deletedAccountIsBack();
        $project = Fx::client(Fx::user());
        DeletionList::noteId('project', $project->id);
        app()->instance(ProjectTree::class, null);
        app()->bind(ProjectTree::class, fn () => throw new RuntimeException('Secret words of an error'));

        expect(applyAfterRestore())->toStartWith('1 ')->toContain('project '.$project->id)->not->toContain('Secret')->toContain('The site stays closed')
            ->and(SiteBackup::closed())->toBeTrue()->and(Client::acrossPeople()->whereKey($project->id)->exists())->toBeTrue();

        app()->offsetUnset(ProjectTree::class);
        expect(applyAfterRestore())->toStartWith('0 ')->and(SiteBackup::closed())->toBeFalse()
            ->and(Client::acrossPeople()->whereKey($project->id)->exists())->toBeFalse()->and(User::query()->whereKey($person->id)->exists())->toBeFalse();
    });
});

describe('the off-site copy', function () {
    beforeEach(function () {
        $this->root = sys_get_temp_dir().'/el-after-'.bin2hex(random_bytes(6));
        config(['filesystems.disks.backup-target' => ['driver' => 'local', 'root' => $this->root.'/target', 'throw' => true], 'echoledger.backup.disk' => 'backup-target',
            'echoledger.backup.key' => 'base64:'.base64_encode(random_bytes(32)), 'echoledger.tmp_dir' => $this->root.'/tmp']);
        Storage::forgetDisk('backup-target');
    });
    afterEach(fn () => (new Filesystem)->deleteDirectory($this->root));

    it('is enough when the server is lost, and this server has the list again afterwards', function () {
        $person = Fx::user();
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        app(AccountEraser::class)->erase($person);
        $this->artisan('echoledger:send-deletions')->assertSuccessful();
        (new Filesystem)->deleteDirectory((string) config('echoledger.deletions.path'));
        $backup->restore();

        expect(applyAfterRestore())->toStartWith('0 ')->and(User::query()->whereKey($person->id)->exists())->toBeFalse()
            ->and(implode('', array_map(file_get_contents(...), app(DeletionList::class)->files())))->toContain('"kind":"account","id":"'.$person->id.'"');
    });

    it('is missed on a new server, whose own list only began today', function (bool $bucket, string $said) {
        $bucket || config(['echoledger.backup.disk' => null]);
        $recording = Fx::session(Fx::user());
        $backup = SiteBackup::make();
        $this->travel(1)->minutes();
        $recording->delete();
        (new Filesystem)->deleteDirectory((string) config('echoledger.deletions.path'));
        app(DeletionList::class)->openDay(); // its cron ran before the import
        $backup->restore();

        expect(applyAfterRestore())->toStartWith('1 ')->toContain($said)->and(SiteBackup::closed())->toBeTrue();
        SiteBackup::down();
        RestoredCopy::clear();
        expect(applyAfterRestore(['--no-mark' => true]))->toStartWith('1 ')->toContain($said)
            ->and(CaptureSession::acrossPeople()->whereKey($recording->id)->exists())->toBeTrue();
    })->with(['no bucket is set up there' => [false, 'The list has no file for '], 'the bucket is another one' => [true, 'There is no list in the bucket']]);

    it('may be a folder downloaded by hand', function () {
        $person = Fx::user();
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        app(AccountEraser::class)->erase($person);
        $this->artisan('echoledger:send-deletions')->assertSuccessful();
        (new Filesystem)->deleteDirectory((string) config('echoledger.deletions.path'));
        config(['echoledger.backup.disk' => null]);
        $backup->restore();

        expect(applyAfterRestore())->toStartWith('1 ')
            ->and(applyAfterRestore(['--list' => $this->root.'/no-such-folder']))->toStartWith('1 ')->toContain('There is no folder')
            ->and(applyAfterRestore(['--list' => $this->root.'/target/deletions']))->toStartWith('0 ')->and(User::query()->whereKey($person->id)->exists())->toBeFalse();
    });

    it('is told to be unreadable when it was sealed with another key', function () {
        $person = Fx::user();
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        app(AccountEraser::class)->erase($person);
        $this->artisan('echoledger:send-deletions')->assertSuccessful();
        (new Filesystem)->deleteDirectory((string) config('echoledger.deletions.path'));
        $key = config('echoledger.backup.key');
        $backup->restore();

        config(['echoledger.backup.key' => 'base64:'.base64_encode(random_bytes(32))]);
        expect(applyAfterRestore())->toStartWith('1 ')->toContain('the key is wrong')->and(SiteBackup::closed())->toBeTrue();
        config(['echoledger.backup.key' => $key]);
        expect(applyAfterRestore())->toStartWith('0 ')->and(User::query()->whereKey($person->id)->exists())->toBeFalse();
    });

    it('deletes nothing that a file without a seal names', function () {
        $person = Fx::user();
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        $this->artisan('echoledger:send-deletions')->assertSuccessful();
        // From someone who can write into the bucket and does not have the key.
        Storage::disk('backup-target')->put('deletions/'.now()->utc()->format('Ymd').'.jsonl', (new DeletionLine('account', (string) $person->id, null, now()->getTimestamp()))->json()."\n");
        $backup->restore();

        expect(applyAfterRestore())->toStartWith('1 ')->toContain('it is not sealed')->and(SiteBackup::closed())->toBeTrue()
            ->and(applyAfterRestore(['--incomplete' => true]))->toStartWith('0 ')->and(User::query()->whereKey($person->id)->exists())->toBeTrue();
    });

    it('may be another server\'s own list, when whoever runs it says that it is one', function () {
        $person = Fx::user();
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        app(AccountEraser::class)->erase($person);
        (new Filesystem)->copyDirectory((string) config('echoledger.deletions.path'), $this->root.'/old-server');
        (new Filesystem)->deleteDirectory((string) config('echoledger.deletions.path'));
        config(['echoledger.backup.disk' => null]);
        $backup->restore();

        expect(applyAfterRestore(['--list' => $this->root.'/old-server']))->toStartWith('1 ')->toContain('it is not sealed')->and(SiteBackup::closed())->toBeTrue()
            ->and(applyAfterRestore(['--unsealed' => true]))->toStartWith('1 ')->toContain('goes with --list')
            ->and(applyAfterRestore(['--list' => $this->root.'/old-server', '--unsealed' => true]))->toStartWith('0 ')->and(User::query()->whereKey($person->id)->exists())->toBeFalse();
    });

    it('is read with the new key after the key was changed on the running site', function () {
        $person = Fx::user();
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        app(AccountEraser::class)->erase($person);
        $this->artisan('echoledger:send-deletions')->assertSuccessful();
        config(['echoledger.backup.key' => 'base64:'.base64_encode(random_bytes(32))]);
        expect(app(DeletionCopies::class)->due())->toBeTrue();
        $this->artisan('echoledger:send-deletions')->assertSuccessful();
        (new Filesystem)->deleteDirectory((string) config('echoledger.deletions.path'));
        $backup->restore();

        expect(applyAfterRestore())->toStartWith('0 ')->and(User::query()->whereKey($person->id)->exists())->toBeFalse();
    });
});

describe('what remembers the time before', function () {
    it('starts again: codes in the cache are void, and a queue worker that saw the closed site ends', function () {
        SiteBackup::make()->restore();
        Cache::put('a code someone was sent', '123456', 600);
        $then = now()->getTimestamp();

        expect(applyAfterRestore())->toStartWith('0 ')->and(Cache::has('a code someone was sent'))->toBeFalse()
            ->and(Cache::get('illuminate:queue:restart'))->toBeGreaterThanOrEqual($then);
    });
});

describe('nobody hears of it', function () {
    it('sends no mail, no notice and no call to another company, and empties the copy\'s queue', function () {
        config(['queue.default' => 'database', 'echoledger.alerts.webhook_url' => null]);
        Http::fake();
        $sent = [];
        Event::listen(MessageSent::class, function (MessageSent $event) use (&$sent): void {
            $sent[] = $event->message->getSubject();
        });
        $w = DeletionWorld::of('Ada');
        $transcript = $w->recording->finalTranscript()->firstOrFail();
        $transcript->forceFill(['provider_job_id' => 'job-1'])->save();
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{"an old mail": true}', 'attempts' => 0, 'available_at' => 0, 'created_at' => 0]);
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        $w->recording->delete();
        $w->recording->purgeMedia();
        app(Workspaces::class)->removeMember($w->team, $w->mate);
        app(AccountDeletion::class)->schedule($w->person->fresh());
        $w->requestLink->forceFill(['revoked_at' => now()])->save();
        $backup->restore();
        DB::table('notifications')->delete();
        ProviderDeletion::query()->delete();
        Http::fake();
        [$sent, $asked] = [[], count(Http::recorded())];

        expect(applyAfterRestore())->toStartWith('0 ')
            ->and(DB::table('jobs')->count())->toBe(0)
            ->and($sent)->toBe([])->and(count(Http::recorded()))->toBe($asked)
            ->and(DB::table('notifications')->count())->toBe(0)
            // The copy at the speech company is asked for once the site is open.
            ->and(ProviderDeletion::query()->pluck('provider_job_id')->all())->toBe(['job-1'])
            // And from now on mails and jobs go as before.
            ->and(config('queue.default'))->toBe('database');
        app(AccountDeletion::class)->schedule(Fx::user());
        expect(DB::table('jobs')->count())->toBe(1);
    });

    it('signs everyone out: the copy knows sign-ins that were ended since', function () {
        $person = Fx::user();
        $token = Fx::token(Fx::device($person));
        Password::broker()->sendResetLink(['email' => $person->email]);
        app(EmailCodes::class)->send($person->email, null, null);
        $backup = SiteBackup::make();
        $backup->restore();
        expect(DB::table('password_reset_tokens')->count())->toBe(1)->and(DB::table('email_codes')->count())->toBe(1);

        expect(applyAfterRestore())->toContain('Everyone signed out')
            ->and(DB::table('personal_access_tokens')->count())->toBe(0)
            ->and(Device::query()->withoutGlobalScopes()->whereNull('signed_out_at')->exists())->toBeFalse()
            ->and(User::query()->whereNotNull('remember_token')->exists())->toBeFalse()
            // Nor does a link or a code work that was sent before the restore.
            ->and(DB::table('password_reset_tokens')->count())->toBe(0)->and(DB::table('email_codes')->count())->toBe(0);
        $this->getJson('/api/config', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
    });

    it('says when nobody is left for the admin panel', function () {
        SiteBackup::make()->restore();
        expect(applyAfterRestore())->toContain('echoledger:make-admin');

        Fx::superAdmin();
        SiteBackup::make()->restore();
        expect(applyAfterRestore())->not->toContain('echoledger:make-admin');
    });
});

describe('as it happened', function () {
    it('keeps a team with the person it was handed to before its owner\'s account went', function () {
        $owner = Fx::user();
        [$first, $second] = [Fx::user(), Fx::user()];
        $team = app(Workspaces::class)->createFor($owner, 'Team');
        app(Workspaces::class)->addMember($team, $first);
        $this->travel(1)->minutes();
        app(Workspaces::class)->addMember($team, $second);
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        // To the one who joined last, not to the one a deleted owner's workspace goes to by itself.
        app(Workspaces::class)->transfer($team, $owner, $second);
        app(AccountEraser::class)->erase($owner->fresh());
        $backup->restore();

        expect(applyAfterRestore())->toStartWith('0 ')
            ->and(User::query()->whereKey($owner->id)->exists())->toBeFalse()
            ->and(WorkspaceMember::of($team->id, $second->id)?->role)->toBe(WorkspaceRole::Owner->value)
            ->and(WorkspaceMember::of($team->id, $first->id)?->role)->toBe(WorkspaceRole::Member->value);
    });

    it('lets nobody back in who joined and was removed since', function () {
        $owner = Fx::user();
        $team = app(Workspaces::class)->createFor($owner, 'Team');
        $guest = Fx::user(['email' => 'guest@example.test']);
        $invitation = WorkspaceInvitation::query()->create(['workspace_id' => $team->id, 'email' => 'guest@example.test', 'role' => 'member', 'token_hash' => hash('sha256', 'x'),
            'invited_by' => $owner->id, 'expires_at' => now()->addMonth()]);
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        app(Workspaces::class)->addMember($team, $guest);
        WorkspaceInvitation::query()->whereKey($invitation->id)->update(['accepted_at' => now()]);
        app(Workspaces::class)->removeMember($team, $guest);
        $backup->restore();

        expect(applyAfterRestore())->toContain('invitations: 1')->and(WorkspaceInvitation::query()->whereKey($invitation->id)->exists())->toBeFalse()
            ->and(WorkspaceMember::of($team->id, $guest->id))->toBeNull();
    });

    it('gives nothing back to somebody who handed their workspace to one who came later, and left', function () {
        $w = DeletionWorld::of('Ada');
        $team = Workspace::query()->findOrFail($w->project->workspace_id);
        $received = SentItem::query()->create(['workspace_id' => $team->id, 'from_user_id' => Fx::user()->id, 'to_user_id' => $w->person->id, 'kind' => 'project',
            'client_id' => $w->project->id, 'title' => 'For Ada', 'sent_at' => now()]);
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        $later = Fx::user();
        // Whoever was there at the backup has left too, so in the copy nobody can take it over.
        $team->members()->pluck('users.id')->reject(fn (int $id): bool => $id === $w->person->id)
            ->each(fn (int $id) => app(Workspaces::class)->removeMember($team, User::query()->findOrFail($id)));
        app(Workspaces::class)->addMember($team, $later);
        app(Workspaces::class)->transfer($team, $w->person->fresh(), $later);
        app(Workspaces::class)->removeMember($team->fresh(), $w->person->fresh());
        $closed = fn (): array => [$w->shareLink->fresh()->revoked_at !== null, $w->requestLink->fresh()->revoked_at !== null, $received->fresh() === null];
        expect($closed())->toBe([true, true, true]);
        $backup->restore();
        expect($closed())->toBe([false, false, false]);

        expect(applyAfterRestore())->toStartWith('0 ')
            ->and($team->fresh()->roleOf($w->person->fresh()))->toBe(WorkspaceRole::Owner)
            ->and($closed())->toBe([true, true, true]);
    });

    it('lets nobody in by an invitation that was taken back or replaced', function () {
        $owner = Fx::user();
        $team = Workspace::query()->findOrFail($owner->current_workspace_id);
        $helper = Fx::user();
        app(Workspaces::class)->addMember($team, $helper, WorkspaceRole::Admin);
        $link = WorkspaceInviteLink::query()->create(['workspace_id' => $team->id, 'role' => 'member', 'token_hash' => hash('sha256', 'join'), 'created_by' => $helper->id, 'expires_at' => now()->addMonth()]);
        app(Invitations::class)->invite($team, $helper, 'one@example.test', WorkspaceRole::Member);
        app(Invitations::class)->invite($team, $owner, 'two@example.test', WorkspaceRole::Admin);
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        // The helper could not invite for a while and can again; the second person was invited again, to do less.
        app(Workspaces::class)->setRole($team, $helper, WorkspaceRole::Viewer);
        app(Workspaces::class)->setRole($team, $helper, WorkspaceRole::Admin);
        app(Invitations::class)->invite($team, $owner, 'two@example.test', WorkspaceRole::Viewer);
        $backup->restore();

        expect(applyAfterRestore())->toContain('invitations: 2')->toContain('invite links switched off: 1')
            ->and(WorkspaceInvitation::query()->where('workspace_id', $team->id)->exists())->toBeFalse()
            ->and($link->fresh()?->revoked_at)->not->toBeNull()
            ->and(WorkspaceMember::of($team->id, $helper->id)?->role)->toBe(WorkspaceRole::Admin->value);
    });

    it('gives a person whose only workspace went a new one', function () {
        $person = Fx::user();
        $first = Workspace::query()->findOrFail($person->current_workspace_id);
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        $second = app(Workspaces::class)->createFor($person, 'Second');
        app(WorkspaceEraser::class)->erase($first, $person);
        expect($person->fresh()->current_workspace_id)->toBe($second->id);
        $backup->restore();

        expect(applyAfterRestore())->toStartWith('0 ')->and(Workspace::query()->whereKey($first->id)->exists())->toBeFalse()
            ->and($person->fresh()->workspaces()->count())->toBe(1)->and($person->fresh()->current_workspace_id)->not->toBeNull();
    });

    it('takes the last word on what went and came back', function () {
        $person = Fx::user();
        [$kept, $binned] = [Fx::session($person), Fx::session($person)];
        $binned->delete();
        $asked = Fx::user();
        $lifted = Fx::user();
        $lifted->forceFill(['suspended_at' => now()])->save();
        app(AccountDeletion::class)->schedule($asked);
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        // Both ways and back: out of Trash, not deleted after all, no longer suspended; and one in Trash and out again.
        $binned->restore();
        app(AccountDeletion::class)->cancel($asked->fresh());
        $lifted->fresh()->forceFill(['suspended_at' => null])->save();
        $kept->delete();
        $this->travel(1)->minutes();
        $kept->restore();
        $backup->restore();

        expect(applyAfterRestore())->toStartWith('0 ')
            ->and(CaptureSession::acrossPeople()->whereIn('id', [$kept->id, $binned->id])->count())->toBe(2)
            ->and($asked->fresh()->deletes_at)->toBeNull()->and($lifted->fresh()->suspended_at)->toBeNull();
    });

    it('leaves nothing of a deleted message in the project its parts had been in', function (bool $files) {
        [$w, $changes, $text] = [DeletionWorld::of('Ada'), app(RequestSubmissionChanges::class), RequestSubmissionView::MESSAGE_PART];
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        // Its text and its file out of the project, back with the message; then the message is deleted, and both with it.
        $changes->move($w->message, null, [$text, $w->part->id], $w->person);
        $changes->delete($w->message->fresh(), $w->person);
        $backup->restore(files: $files);

        expect(applyAfterRestore())->toStartWith('0 ')
            ->and(ClientFile::query()->withoutGlobalScopes()->where('user_id', $w->person->id)->pluck('id')->all())->toBe([$w->file->id])
            ->and(RequestSubmission::acrossPeople()->whereKey($w->message->id)->exists())->toBeFalse()
            ->and(Storage::disk('recordings')->allFiles('request-held'))->toBe([]);
    })->with(['the stored files came back too' => true, 'only the database did' => false]);

    it('has a received file where its maker had put it, and what it holds', function (string $last, bool $files) {
        [$w, $changes] = [DeletionWorld::of('Ada'), app(RequestSubmissionChanges::class)];
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        match ($last) {
            'message' => $changes->move($w->message, null, [$w->part->id], $w->person),
            // Deleted from the project, or with it, a received file goes back to its message too.
            'file deleted' => app(ClientWorkspace::class)->deleteFile($w->partFile),
            'project deleted' => app(ProjectTree::class)->delete($w->project, $w->person),
            // The copy does not know where it is now, only that it did not go with its old project.
            'moved on' => [$changes->move($w->message, Fx::client($w->person, 'Another project')->id, [$w->part->id], $w->person), app(ProjectTree::class)->delete($w->project, $w->person)],
            'trash' => $changes->removePart($w->message, $w->part->id, $w->person),
            // Back in the project it is a new file there, which no backup from before knows.
            'project' => [$changes->removePart($w->message, $w->part->id, $w->person), $this->travel(1)->minutes(), $changes->restorePart($w->message, $w->part->id)],
        };
        $backup->restore(files: $files || $last === 'project');

        expect(applyAfterRestore())->toStartWith('0 ');
        $part = $w->part->fresh();
        expect(ClientFile::query()->withoutGlobalScopes()->whereKey($w->partFile->id)->exists())->toBe($last === 'project')
            ->and($part?->client_file_id)->toBe($last === 'project' ? $w->partFile->id : null)->and($part?->removed_at !== null)->toBe($last === 'trash');
        if ($last !== 'project') {
            $held = app(RecordingFiles::class)->decryptToMemory((string) $part?->path, (string) $part?->id);
            $held->rewind();
            expect($held->fread(100))->toBe('Words of order.pdf');
        }
    })->with([
        'back with its message' => ['message', true], 'back with its message, and only the database was put back' => ['message', false],
        'deleted from its project' => ['file deleted', true], 'its project deleted' => ['project deleted', true], 'its project deleted, and only the database was put back' => ['project deleted', false],
        'moved to another project before its old one was deleted' => ['moved on', true],
        'in Trash' => ['trash', true], 'in Trash, and only the database was put back' => ['trash', false],
        'taken out and put back' => ['project', true],
    ]);

    it('erases no received file it cannot read, as the server may have the wrong key: it goes back as it is stored', function (string $since) {
        [$w, $changes] = [DeletionWorld::of('Ada'), app(RequestSubmissionChanges::class)];
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        $since === 'message' ? $changes->move($w->message, null, [$w->part->id], $w->person) : $changes->removePart($w->message, $w->part->id, $w->person);
        $backup->restore();
        $stored = Storage::disk('recordings')->get((string) $w->partFile->path);
        $key = config('echoledger.recordings_key');
        config(['echoledger.recordings_key' => RecordingCipher::generateKey()]);

        expect(applyAfterRestore())->toStartWith('0 ')->and(SiteBackup::closed())->toBeFalse();
        $part = $w->part->fresh();
        expect($part?->client_file_id)->toBeNull()->and($part?->path)->toBe($w->partFile->path)
            ->and(Storage::disk('recordings')->get((string) $part?->path))->toBe($stored);

        config(['echoledger.recordings_key' => $key]);
        $held = app(RecordingFiles::class)->decryptToMemory((string) $part?->path, (string) $part?->sealedFor());
        $held->rewind();
        expect($held->fread(100))->toBe('Words of order.pdf');
    })->with(['back with its message' => 'message', 'in Trash' => 'trash']);

    it('leaves a message its words when their file was deleted from the project', function () {
        $w = DeletionWorld::of('Ada');
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        app(ClientWorkspace::class)->deleteFile(ClientFile::query()->withoutGlobalScopes()->findOrFail($w->message->message_file_id));
        $backup->restore();

        expect(applyAfterRestore())->toStartWith('0 ');
        $message = RequestSubmission::acrossPeople()->findOrFail($w->message->id);
        expect($message->message_text)->toBe('The order')->and($message->message_removed_at)->toBeNull()->and($message->message_file_id)->toBeNull()
            ->and(ClientFile::query()->withoutGlobalScopes()->where('request_submission_id', $message->id)->pluck('id')->all())->toBe([$w->partFile->id]);
    });

    it('deletes a received file that had stayed behind its message in another project', function () {
        [$w, $changes] = [DeletionWorld::of('Ada'), app(RequestSubmissionChanges::class)];
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        $other = Fx::client($w->person, 'Another project');
        $changes->move($w->message, null, [$w->part->id], $w->person);
        $changes->move($w->message, $other->id, [$w->part->id], $w->person);
        $changes->delete($w->message->fresh(), $w->person);
        app(ProjectTree::class)->delete($other);
        $backup->restore();

        expect(applyAfterRestore())->toStartWith('0 ')
            ->and(ClientFile::query()->withoutGlobalScopes()->where('user_id', $w->person->id)->pluck('id')->all())->toBe([$w->file->id]);
    });

    it('has nothing of a received file that was with its message then and went with a project since, and leaves the message', function (bool $files) {
        [$w, $changes] = [DeletionWorld::of('Ada'), app(RequestSubmissionChanges::class)];
        $changes->move($w->message, null, [$w->part->id], $w->person);
        $backup = SiteBackup::make();
        expect(Storage::disk('recordings')->allFiles('request-held'))->toHaveCount(1);
        $this->travel(1)->hours();
        $changes->move($w->message->fresh(), $w->project->id, [$w->part->id], $w->person);
        app(ProjectTree::class)->delete($w->project);
        $backup->restore(files: $files);

        expect(applyAfterRestore())->toStartWith('0 ')->toContain('files of received messages: 1');
        [$part, $message] = [$w->part->fresh(), RequestSubmission::acrossPeople()->findOrFail($w->message->id)];
        expect($part?->path)->toBeNull()->and($part?->client_file_id)->toBeNull()->and($part?->removed_at)->toBeNull()
            ->and(Storage::disk('recordings')->allFiles('request-held'))->toBe([])
            ->and($message->message_text)->toBe('The order')->and($message->message_removed_at)->toBeNull()->and($message->message_file_id)->toBeNull();
    })->with(['the stored files came back too' => true, 'only the database did' => false]);

    it('has nothing of a voice note that was not a recording yet, and whose recording went since', function () {
        $w = DeletionWorld::of('Ada');
        $held = 'request-held/'.$w->requestLink->id.'/note.elr';
        Storage::disk('recordings')->put($held, 'voice');
        $note = RequestUpload::query()->create(['request_link_id' => $w->requestLink->id, 'request_submission_id' => $w->message->id, 'kind' => 'recording', 'part' => 'voice_note',
            'name' => 'note.m4a', 'size_bytes' => 5, 'sha256' => str_repeat('d', 64), 'status' => 'ready', 'mime' => 'audio/mp4', 'path' => $held]);
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        // The queue makes a recording of it, which is deleted, and Trash emptied.
        $call = Fx::session($w->person, null, ['origin' => CaptureSession::ORIGIN_REQUESTED, 'request_submission_id' => $w->message->id]);
        Fx::readyRecording($call, 'voice');
        $note->update(['recording_id' => $call->recordings()->value('id'), 'path' => null]);
        $call->delete();
        $call->purgeMedia();
        $backup->restore();

        expect(applyAfterRestore())->toStartWith('0 ')->and($note->fresh()?->path)->toBeNull()->and(Storage::disk('recordings')->exists($held))->toBeFalse();
    });

    it('keeps a list whose delete was undone, and not one that was deleted again later', function () {
        app(InterfaceFlags::class)->set(InterfaceFlags::LABELS_V2, true, 0, [], []);
        $person = Fx::user();
        [$ws, $lists] = [(int) $person->current_workspace_id, app(LabelLists::class)];
        $lists->create($ws, $person->id, 'Clients', null);
        $lists->create($ws, $person->id, 'Home', null);
        $call = Fx::session($person);
        SessionLabel::query()->create(['capture_session_id' => $call->id, 'label' => 'Clients']);
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        foreach (['clients', 'home'] as $key) {
            $lists->delete($ws, $person->id, $key);
            $this->travel(20)->seconds();
            $lists->restore($ws, $person->id, $key);
        }
        $this->travel(1)->hours();
        $lists->delete($ws, $person->id, 'home');
        $backup->restore();

        expect(applyAfterRestore())->toStartWith('0 ')->toContain('lists: 1')
            ->and(LabelList::query()->where('user_id', $person->id)->pluck('label_key')->all())->toBe(['clients'])
            ->and(SessionLabel::query()->where('capture_session_id', $call->id)->pluck('label')->all())->toBe(['Clients']);
    });
});

describe('an account the list cannot put right', function () {
    /** [$what] is changed an hour after the backup, which is then put back and opened. Returns what the command said. */
    $changedSince = function (User $person, array $what): string {
        $backup = SiteBackup::make();
        test()->travel(1)->hours();
        $person->forceFill($what)->save();
        test()->travel(1)->hours();
        $backup->restore();

        return applyAfterRestore();
    };
    $signIn = fn (string $email, string $password = 'password') => test()->postJson('/api/auth/password', ['email' => $email, 'password' => $password, 'name' => 'Phone', 'platform' => 'android']);

    beforeEach(function () {
        $this->sent = [];
        Event::listen(MessageSent::class, function (MessageSent $event): void {
            $this->sent[] = $event->message->getTo()[0]->getAddress();
        });
    });

    it('stays closed with an old email address until someone who knows whose it is opens it', function () use ($changedSince, $signIn) {
        $person = Fx::user(['email' => 'old@example.test']);
        $taken = Fx::user(['email' => 'taken@example.test']);
        $signIn('old@example.test')->assertCreated();

        expect($changedSince($person, ['email' => 'new@example.test']))->toStartWith('0 ')
            ->toContain('accounts with an old email address (closed until you confirm them): 1')->toContain("number {$person->id}: email address changed ")
            ->toContain('echoledger:confirm-account')->not->toContain('@example.test')
            ->and(SiteBackup::closed())->toBeFalse();

        // Whoever has the old address by now gets no way in, and no email.
        $signIn('old@example.test')->assertForbidden()->assertJsonPath('code', 'account_suspended');
        $this->sent = [];
        Password::broker()->sendResetLink(['email' => 'old@example.test']);
        $this->postJson('/api/auth/code', ['email' => 'old@example.test'])->assertAccepted();
        $person->refresh()->sendEmailVerificationNotification();
        expect($this->sent)->toBe([]);
        Password::broker()->sendResetLink(['email' => 'taken@example.test']);
        expect($this->sent)->toBe(['taken@example.test']);

        // Not by staff, and not without the right address.
        expect(app(Customers::class)->suspend($person, false, null, Fx::superAdmin()))->toContain('echoledger:confirm-account '.$person->id);
        foreach ([[], ['--email' => 'no address'], ['--email' => 'taken@example.test']] as $wrong) {
            expect(Artisan::call('echoledger:confirm-account', ['number' => $person->id, '--force' => true, ...$wrong]))->toBe(1);
        }
        expect(Artisan::call('echoledger:confirm-account', ['number' => $taken->id, '--force' => true]))->toBe(1)
            ->and($person->fresh()->isSuspended())->toBeTrue()->and($person->fresh()->email)->toBe('old@example.test');

        $this->sent = [];
        $this->artisan('echoledger:confirm-account', ['number' => $person->id, '--email' => 'New@example.test'])
            ->expectsConfirmation('Do you know that it belongs to whoever reads that address?', 'yes')->assertSuccessful();
        $person->refresh();
        expect($person->isSuspended())->toBeFalse()->and($person->suspended_reason)->toBeNull()->and($person->email)->toBe('new@example.test')
            ->and($person->has_password)->toBeFalse()->and($this->sent)->toBe(['new@example.test']);
        // The password the copy knew is no way in either.
        $signIn('new@example.test')->assertUnprocessable();
        $this->artisan('echoledger:confirm-account')->expectsOutputToContain('No account waits')->assertSuccessful();
    });

    it('stays closed when its two-step sign-in is not the one it had', function (?string $before, string $after) use ($changedSince, $signIn) {
        $person = Fx::user(['email' => 'person@example.test']);
        $person->forceFill(['app_authentication_secret' => $before])->save();
        $this->travel(1)->days();

        expect($changedSince($person, ['app_authentication_secret' => $after]))->toStartWith('0 ')->toContain("number {$person->id}: two-step sign-in changed ");
        $signIn('person@example.test')->assertForbidden()->assertJsonPath('code', 'account_suspended');

        // Its address is its own: the link goes there, and the old secret is no way in.
        expect(Artisan::call('echoledger:confirm-account', ['number' => $person->id, '--email' => 'other@example.test', '--force' => true]))->toBe(1)
            ->and(Artisan::call('echoledger:confirm-account', ['number' => $person->id, '--force' => true]))->toBe(0)
            ->and($person->fresh()->isSuspended())->toBeFalse()->and($person->fresh()->hasTwoFactor())->toBeFalse()->and($person->fresh()->has_password)->toBeFalse()
            ->and($this->sent)->toBe(['person@example.test']);
    })->with([
        'turned on since' => [null, 'NEWSECRETNEWSECR'],
        'set up anew since' => ['OLDSECRETOLDSECR', 'NEWSECRETNEWSECR'],
    ]);

    it('is open without two-step sign-in when that was turned off last', function () use ($changedSince, $signIn) {
        $person = Fx::user(['email' => 'person@example.test']);
        $person->forceFill(['app_authentication_secret' => 'OLDSECRETOLDSECR', 'app_authentication_recovery_codes' => ['a hash']])->save();
        $this->travel(1)->days();

        expect($changedSince($person, ['app_authentication_secret' => null, 'app_authentication_recovery_codes' => null]))->toStartWith('0 ')->toContain('two-step sign-ins that were turned off: 1')
            ->and($person->fresh()->hasTwoFactor())->toBeFalse();
        $signIn('person@example.test')->assertCreated();
    });

    it('has no recovery code that was used up or made anew since; one made just before the backup stays', function () use ($changedSince) {
        [$used, $before] = [Fx::user(), Fx::user()];
        foreach ([$used, $before] as $person) {
            $person->forceFill(['app_authentication_secret' => 'OLDSECRETOLDSECR', 'app_authentication_recovery_codes' => ['first', 'second']])->save();
        }
        $this->travel(1)->days();
        $before->forceFill(['app_authentication_recovery_codes' => ['third']])->save();
        $this->travel(2)->minutes();

        expect($changedSince($used, ['app_authentication_recovery_codes' => ['second']]))->toStartWith('0 ')->toContain('accounts with old recovery codes: 1')
            ->and($used->fresh()->app_authentication_recovery_codes)->toBeNull()->and($used->fresh()->hasTwoFactor())->toBeTrue()->and($used->fresh()->isSuspended())->toBeFalse()
            ->and($before->fresh()->app_authentication_recovery_codes)->toBe(['third']);
    });

    it('is not opened by staff\'s last word on it before the restore, and keeps that for afterwards', function (bool $suspended) use ($changedSince) {
        $person = Fx::user();
        app(Customers::class)->suspend($person, ! $suspended, 'chargeback', Fx::superAdmin());
        $this->travel(1)->days();
        $changedSince($person, ['email' => 'new@example.test', 'suspended_at' => $suspended ? now() : null]);

        expect($person->fresh()->isSuspended())->toBeTrue()
            ->and(Artisan::call('echoledger:confirm-account', ['number' => $person->id, '--email' => 'new@example.test', '--force' => true]))->toBe(0)
            ->and($person->fresh()->isSuspended())->toBe($suspended)->and($this->sent)->toBe($suspended ? [] : ['new@example.test']);
    })->with(['suspended since' => true, 'suspended before, and restored since' => false]);

    it('is closed again by a later restore from before it was confirmed', function () {
        $person = Fx::user(['email' => 'old@example.test']);
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        $person->forceFill(['email' => 'new@example.test'])->save();
        $backup->restore();
        applyAfterRestore();
        $this->travel(1)->hours();
        $second = SiteBackup::make();
        $this->travel(1)->hours();
        $this->artisan('echoledger:confirm-account', ['number' => $person->id, '--email' => 'new@example.test', '--force' => true])->assertSuccessful();
        expect($person->fresh()->isSuspended())->toBeFalse();

        foreach ([$second, $backup] as $earlier) {
            $earlier->restore();
            expect(applyAfterRestore())->toStartWith('0 ')->toContain("number {$person->id}: email address changed ")
                ->and($person->fresh()->isSuspended())->toBeTrue()->and($person->fresh()->email)->toBe('old@example.test');
        }
        // Nothing of it stays behind when the account goes.
        app(AccountEraser::class)->erase($person->fresh());
        expect(app(RestoredAccounts::class)->all())->toBe([]);
    });

    it('may be the owner\'s own: then the command says that nobody has the admin panel', function () use ($changedSince) {
        $owner = Fx::superAdmin();

        expect($changedSince($owner, ['app_authentication_secret' => 'NEWSECRETNEWSECR']))->toContain('Nobody can use the admin panel now')->and($owner->fresh()->isSuspended())->toBeTrue();
    });

    it('is not one whose address is the same in other letters', function () use ($changedSince) {
        $person = Fx::user(['email' => 'person@example.test']);

        expect($changedSince($person, ['email' => 'Person@EXAMPLE.test']))->toContain('nothing had to be deleted again')->and($person->fresh()->isSuspended())->toBeFalse();
    });
});

describe('a copy without a mark', function () {
    it('is brought up to date while `artisan down` is on, which stays on', function () {
        $person = Fx::user();
        $before = Fx::client($person, 'Deleted before');
        $backup = SiteBackup::make();
        $this->travel(5)->hours();
        $before->delete();
        $taken = now()->addHour();
        $this->travel(2)->hours();
        $after = Fx::client($person, 'Deleted after');
        $after->delete();
        $backup->restore(mark: false);
        Client::query()->forceCreate(['id' => $after->id, 'user_id' => $person->id, 'workspace_id' => $person->current_workspace_id, 'name' => 'Deleted after', 'color' => '#8B5CF6']);
        SiteBackup::down();

        expect(applyAfterRestore(['--no-mark' => true, '--backup-time' => $taken->utc()->format('Y-m-d H:i')]))->toStartWith('0 ')->toContain('projects: 1')->toContain('php artisan up')
            ->and(app(MaintenanceMode::class)->active())->toBeTrue()
            ->and(Client::acrossPeople()->whereKey($after->id)->exists())->toBeFalse()->and(Client::acrossPeople()->whereKey($before->id)->exists())->toBeTrue()
            // When nobody knows when it was made, the whole list counts.
            ->and(applyAfterRestore(['--no-mark' => true]))->toStartWith('0 ')->and(Client::acrossPeople()->whereKey($before->id)->exists())->toBeFalse();
    });

    it('takes no time that cannot be right', function (array $options, string $said) {
        SiteBackup::down();
        expect(afterRestore($options))->toStartWith('1 ')->toContain($said);
    })->with([
        'without --no-mark' => [['--backup-time' => '2026-12-01 02:00'], '--no-mark'],
        'no time' => [['--no-mark' => true, '--backup-time' => 'the day before yesterday or so'], 'in UTC'],
        'the future' => [['--no-mark' => true, '--backup-time' => '2099-01-01'], 'in the future'],
    ]);
});

describe('brought back on purpose', function () {
    it('stays after a later restore', function () {
        $person = Fx::user();
        [$back, $gone] = [Fx::session($person), Fx::session($person)];
        foreach ([$back, $gone] as $session) {
            Fx::readyRecording($session, 'audio '.$session->id);
        }
        $backup = SiteBackup::make();
        $this->travel(1)->hours();
        foreach ([$back, $gone] as $session) {
            $session->delete();
            $session->purgeMedia();
        }
        expect(afterRestore(['--brought-back' => true]))->toStartWith('0 ')->toContain('Nothing on the list is in the database');
        // An admin copies the rows and the file of one of them back from the backup.
        CaptureSession::acrossPeople()->withTrashed()->whereKey($back->id)->update(['deleted_at' => null, 'media_erased_at' => null]);

        $this->artisan('echoledger:after-restore', ['--brought-back' => true])->expectsOutputToContain('recording '.$back->id)
            ->expectsConfirmation('Were these brought back on purpose, so that a later restore keeps them?', 'yes')->assertSuccessful();
        $this->travel(1)->hours();
        $backup->restore();

        expect(applyAfterRestore())->toStartWith('0 ')->toContain('recordings: 1')
            ->and(CaptureSession::acrossPeople()->withTrashed()->findOrFail($back->id)->media_erased_at)->toBeNull()
            ->and(CaptureSession::acrossPeople()->withTrashed()->findOrFail($gone->id)->media_erased_at)->not->toBeNull();
    });

    it('is only for the running site', function () {
        SiteBackup::make()->restore();
        expect(afterRestore(['--brought-back' => true]))->toStartWith('1 ')->toContain('for the running site only');
    });
});
