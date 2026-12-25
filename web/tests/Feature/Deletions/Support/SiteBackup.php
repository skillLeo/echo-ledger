<?php

declare(strict_types=1);

namespace Tests\Feature\Deletions\Support;

use App\Services\Deletions\DeletionList;
use App\Services\Deletions\RestoredCopy;
use App\Services\SettingsRepository;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * A backup of a test's site, every row and every stored file, and its restore later in the test: the database is then as
 * it was when the backup was made, with the mark a real backup file carries (RestoredCopy).
 */
final class SiteBackup
{
    /** @param  array<string, list<array<string, mixed>>>  $rows
     *  @param  array<string, string>  $files */
    private function __construct(public readonly int $startedAt, private readonly array $rows, private readonly array $files) {}

    public static function make(): self
    {
        // As the scheduler does every minute: each day has its file, also one on which nothing was deleted.
        foreach ([86400 + RestoredCopy::MARGIN_SECONDS, RestoredCopy::MARGIN_SECONDS, 0] as $ago) {
            app(DeletionList::class)->merge(DeletionList::day(now()->getTimestamp() - $ago), '');
        }

        return new self(now()->getTimestamp(), self::rows(), self::files());
    }

    /**
     * Puts it back. [$mark] false: as from a copy that carries none; [$complete] false: as an import that broke off;
     * [$files] false: only the database, on a server whose stored files are as they were at the end.
     */
    public function restore(bool $mark = true, bool $complete = true, bool $files = true): void
    {
        DB::statement('PRAGMA defer_foreign_keys = ON');
        foreach (array_keys($this->rows) as $table) {
            DB::table($table)->delete();
        }
        foreach ($this->rows as $table => $rows) {
            foreach (array_chunk($rows, 20) as $some) {
                DB::table($table)->insert($some);
            }
        }
        if ($files) {
            $disk = Storage::disk('recordings');
            $disk->delete($disk->allFiles());
            foreach ($this->files as $path => $content) {
                $disk->put($path, $content);
            }
        }
        if ($mark) {
            [$head, $tail] = RestoredCopy::sql($this->startedAt, null);
            // The statements of the backup file, as SQLite knows them.
            foreach (explode(";\n", $head.($complete ? str_replace('COMMIT;', '', $tail) : '')) as $sql) {
                $sql = trim((string) preg_replace('/^--.*$/m', '', $sql));
                $sql === '' || DB::statement($sql);
            }
        }
        // What the app remembers belongs to the site before the restore: a real one is a new process.
        app(SettingsRepository::class)->flush();
        app()->forgetScopedInstances();
        app('auth')->forgetGuards();
    }

    /** @return array<string, list<array<string, mixed>>> every row of every table */
    public static function rows(): array
    {
        $rows = [];
        foreach (DB::table('sqlite_master')->where('type', 'table')->orderBy('name')->pluck('name') as $table) {
            if (! str_starts_with((string) $table, 'sqlite_') && $table !== RestoredCopy::TABLE) {
                $rows[(string) $table] = DB::table((string) $table)->get()->map(static fn (object $row): array => (array) $row)->all();
            }
        }

        return $rows;
    }

    /** @return array<string, string> every stored file: path => content */
    public static function files(): array
    {
        $disk = Storage::disk('recordings');

        return array_combine($disk->allFiles(), array_map(static fn (string $path): string => (string) $disk->get($path), $disk->allFiles()));
    }

    /** The site is closed, and by the mark: nobody ran `artisan down`. */
    public static function closed(): bool
    {
        return Schema::hasTable(RestoredCopy::TABLE) && app()->isDownForMaintenance();
    }

    /**
     * `artisan down`, noted in this test alone: Laravel's file would close the site of every test running beside it.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function down(array $payload = ['status' => 503]): void
    {
        config(['app.maintenance.driver' => 'array']);
        app(MaintenanceMode::class)->activate($payload);
    }
}
