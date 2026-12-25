<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\User;
use App\Services\Deletions\AfterRestore;
use App\Services\Deletions\DeletionLine;
use App\Services\Deletions\DueDeletion;
use App\Services\Deletions\RestoredAccounts;
use App\Services\Deletions\RestoredCopy;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * After a backup was imported the site is closed (RestoredCopy): what was deleted, ended or taken back since the backup
 * is in it again. This says what that is, in counts, and with --apply deletes it again, signs everyone out and opens the
 * site (AfterRestore; docs/runbooks/BACKUP_RESTORE.md "After a restore"). Without --apply nothing changes.
 *
 * Its output holds counts and row numbers, never a name, an address or a title.
 */
final class OpenRestoredBackup extends Command
{
    protected $signature = 'echoledger:after-restore
        {--apply : Delete it again, sign everyone out and open the site (asks first)}
        {--force : With --apply: do not ask}
        {--list= : A folder with the off-site copy of the list (the bucket\'s deletions/, downloaded by hand), instead of the bucket}
        {--unsealed : With --list: the folder is a server\'s own list (its storage/app/private/deletions), whose files are not sealed. Never for files from the bucket}
        {--incomplete : Go on although the list has gaps or the stored files are not back}
        {--no-mark : The database was put back from a copy that carries no mark (the hosting\'s own backup, a dump made by hand); --apply then needs `php artisan down`}
        {--backup-time= : With --no-mark: when that copy was made, in UTC, as "2026-12-25 02:00". Not known: leave it out, and the whole list is applied}
        {--brought-back : On the running site: things on the list that are in the database again were brought back on purpose; a later restore keeps them}';

    protected $description = 'Brings a restored backup up to date with what was deleted since, and opens the site (only counts without --apply)';

    private const NUMBERS_SHOWN = 20;

    /** One stored file in so many may be missing: it is said, and does not stop. */
    private const FEW = 10;

    public function handle(AfterRestore $restore): int
    {
        if (($wrong = $this->wrongOptions()) !== null) {
            return $this->stop($wrong);
        }
        $mark = RestoredCopy::find();
        if ($this->option('brought-back')) {
            return $this->broughtBack($restore, $mark);
        }
        if ($mark === null && ! $this->option('no-mark')) {
            $this->info('This database is not a restored copy, so there is nothing to do. (One put back from a copy without a mark needs --no-mark.)');

            return $this->option('apply') ? self::FAILURE : self::SUCCESS;
        }
        if (($cannot = $this->cannotCompare($mark)) !== null) {
            return $this->stop($cannot);
        }

        $since = $mark !== null ? $mark->madeAt : $this->backupTime();
        $known = $restore->known($this->folder(), (bool) $this->option('unsealed'), keep: (bool) $this->option('apply'));
        $lines = $known->since($since);
        $due = $restore->due($lines);
        $gaps = $known->problems;
        if ($known->days === []) {
            $gaps[] = 'No list of deletions was found, neither on this server nor off it.';
        } elseif (($missing = $known->missingDays($since ?? now()->getTimestamp() - RestoredCopy::MARGIN_SECONDS)) !== []) {
            $gaps[] = 'The list has no file for '.implode(', ', $missing).': what was deleted then is not known. (If the server was off, nothing was.)';
        }
        if ($mark?->clock === null && ($shifted = $restore->shifted($lines)) > 0) {
            $gaps[] = "{$shifted} rows have a number of the list, and were made hours earlier or later than it says: this database server has another time zone than the one the copy was made on. Give it the same time zone, then run this again.";
        }
        $files = $restore->files($due);
        $notes = $files['missing'] === 0 ? [] : ["{$files['missing']} of {$files['looked']} stored recordings that were looked up are not on this server. Put the files back first: files of deleted recordings that arrive later would stay."];
        if ($files['looked'] <= $files['missing'] * self::FEW) {
            [$gaps, $notes] = [[...$gaps, ...$notes], []]; // not just one that was lost long ago
        }

        $this->show($since, count($lines), $due, $known->days);
        foreach ([...$notes, ...$gaps] as $said) {
            $this->warn($said);
        }
        if ($gaps !== [] && ! $this->option('incomplete')) {
            return $this->stop('Nothing was changed. Put this right and run it again, or go on as it is with --incomplete.');
        }
        if (! $this->option('apply')) {
            $this->info('Nothing was changed. Run it again with --apply to delete this again, sign everyone out and open the site.');

            return self::SUCCESS;
        }
        if (! $this->option('force') && ! $this->confirm('Delete this again, sign everyone out and open the site now?')) {
            return $this->stop('Nothing was changed.');
        }

        return $this->apply($restore, $lines);
    }

    /** @param  list<DeletionLine>  $lines */
    private function apply(AfterRestore $restore, array $lines): int
    {
        $result = $restore->redo($lines);
        $summary = $result['done'] === [] ? 'nothing had to be deleted again'
            : implode(', ', array_map(static fn (string $label, int $count): string => "{$label}: {$count}", array_keys($result['done']), $result['done']));
        $this->line('Done again: '.$summary.'.');
        if ($result['left'] !== []) {
            $this->error('These could not be done; the log says why:');
            foreach ($result['left'] as $due) {
                $this->line("  {$due->line->kind} {$due->line->id}");
            }

            return $this->stop('The site stays closed. Put it right (or delete these by hand) and run this again.');
        }
        if ($result['errors'] > 0) {
            $this->warn("There were {$result['errors']} errors on the way, all done at another try: see the log.");
        }
        $this->line($restore->open('Restored backup: '.$summary).'. People sign in again.');
        // A queue worker that runs on has read that the site is closed, and would sleep until its time is over.
        $this->callSilently('queue:restart');
        $this->info($this->laravel->isDownForMaintenance() ? 'This database is up to date. The site is still closed by `php artisan down`: `php artisan up` opens it.' : 'The site is open.');
        if (app(RestoredAccounts::class)->all() !== []) {
            $this->call(ConfirmRestoredAccount::class);
        }
        if (! User::query()->where('is_super_admin', true)->whereNull('suspended_at')->exists()) {
            $this->warn('Nobody can use the admin panel now. If its owner\'s account is closed, confirm it; otherwise: `php artisan echoledger:make-admin`.');
        }
        $this->line('Now make a backup of it as it is: `php artisan echoledger:backup`.');

        return self::SUCCESS;
    }

    private function broughtBack(AfterRestore $restore, ?RestoredCopy $mark): int
    {
        if ($mark !== null || $this->laravel->isDownForMaintenance()) {
            return $this->stop('--brought-back is for the running site only.');
        }
        $there = $restore->broughtBack($restore->known($this->folder(), (bool) $this->option('unsealed')));
        if ($there === []) {
            $this->info('Nothing on the list is in the database.');

            return self::SUCCESS;
        }
        $this->line('Deleted, and in the database all the same:');
        foreach ($there as $due) {
            $this->line("  {$due->line->kind} {$due->line->id}, deleted ".self::time($due->line->at));
        }
        if (! $this->option('force') && ! $this->confirm('Were these brought back on purpose, so that a later restore keeps them?')) {
            return $this->stop('Nothing was changed.');
        }
        $restore->keepBroughtBack($there);
        $this->info('Noted: a later restore keeps them.');

        return self::SUCCESS;
    }

    private function wrongOptions(): ?string
    {
        if ($this->folder() !== null && ! is_dir($this->folder())) {
            return 'There is no folder '.$this->folder().'.';
        }
        if ($this->option('unsealed') && $this->folder() === null) {
            return '--unsealed goes with --list: files in the bucket are always sealed.';
        }
        if ($this->option('backup-time') !== null) {
            if (! $this->option('no-mark')) {
                return '--backup-time goes with --no-mark: a backup made by echoledger:backup says itself when it was made.';
            }
            try {
                $time = $this->backupTime();
            } catch (Throwable) {
                return '--backup-time is a date and time in UTC, as "2026-12-25 02:00".';
            }
            if ($time === null || $time > now()->getTimestamp()) {
                return '--backup-time is in the future.';
            }
        }

        return null;
    }

    /** Why this database cannot be compared with the list; with any of these the counts would be wrong, so nothing goes past them. */
    private function cannotCompare(?RestoredCopy $mark): ?string
    {
        if ($mark !== null && ! $mark->complete) {
            return 'The import of this backup stopped before its end. Empty the database, import the file again and look for an error; then run this again.';
        }
        if ($mark === null && $this->option('apply') && ! $this->laravel->isDownForMaintenance()) {
            return 'Close the site first: `php artisan down`.';
        }
        /** @var Migrator $migrator */
        $migrator = app('migrator');
        $pending = array_diff(array_keys($migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()])), $migrator->getRepository()->getRan());
        if ($pending !== []) {
            return 'The database is older than the app ('.count($pending).' pending): run `php artisan migrate --force` first.';
        }
        if ($mark?->clock !== null && ($clock = RestoredCopy::clock()) !== null && $clock !== $mark->clock) {
            return 'This database server has another time zone than the one the backup was made on, so rows cannot be told apart by when they were made. Give it the same time zone, then run this again.';
        }

        return null;
    }

    /**
     * @param  list<DueDeletion>  $due
     * @param  list<string>  $days  the days there is a file of (Ymd), oldest first
     */
    private function show(?int $since, int $lines, array $due, array $days): void
    {
        $this->line(($since === null ? 'It is not known when this copy was made: the whole list counts.'
            : 'This copy was made '.self::time($since + RestoredCopy::MARGIN_SECONDS).'.')." Lines on the list since: {$lines}.");
        if ($days !== []) {
            // A server that was lost wrote a file on its last day too: an older one means that the rest did not get here.
            $this->line('The newest day of the list: '.gmdate('Y-m-d', (int) strtotime(end($days).' UTC')).'.');
        }
        $this->line($due === [] ? 'Nothing that was deleted since is in it.' : 'Deleted, ended or changed since, and in this copy as before:');
        $ids = [];
        foreach ($due as $one) {
            $ids[$one->step->label][] = $one->line->id;
        }
        foreach ($ids as $label => $some) {
            $more = '';
            if ($label === 'accounts') {
                $more = ', with '.CaptureSession::acrossPeople()->withTrashed()->whereIn('user_id', $some)->count().' recordings and '
                    .Client::acrossPeople()->whereIn('user_id', $some)->count().' projects';
            }
            $numbers = ctype_digit($some[0]) ? ' (number '.implode(', ', array_slice($some, 0, self::NUMBERS_SHOWN)).(count($some) > self::NUMBERS_SHOWN ? ', …' : '').')' : '';
            $this->line("  {$label}: ".count($some).$more.$numbers);
        }
    }

    private function folder(): ?string
    {
        $folder = $this->option('list');

        return is_string($folder) && $folder !== '' ? rtrim($folder, '/') : null;
    }

    /** From when the list counts, by --backup-time; null when it is not known. */
    private function backupTime(): ?int
    {
        $time = $this->option('backup-time');

        return is_string($time) && $time !== '' ? Carbon::parse($time, 'UTC')->getTimestamp() - RestoredCopy::MARGIN_SECONDS : null;
    }

    private static function time(int $at): string
    {
        return gmdate('Y-m-d H:i', $at).' UTC';
    }

    private function stop(string $why): int
    {
        $this->error($why);

        return self::FAILURE;
    }
}
