<?php

declare(strict_types=1);

namespace Tests\Feature\Deletions\Support;

use App\Services\Deletions\DeletionList;
use App\Services\Deletions\RestoredCopy;
use App\Services\SettingsRepository;
use Closure;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Pest\TestSuite;

/**
 * A backup of a test's site, every row and every stored file, and its restore later in the test: the database is then as
 * it was when the backup was made, with the mark a real backup file carries (RestoredCopy). On SQLite and on MariaDB.
 */
final class SiteBackup
{
    /** @var array<string, list<array<string, mixed>>>|null every row the migrations leave, before any test wrote one (MariaDB) */
    private static ?array $untouched = null;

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
        self::endTestTransaction();
        self::put($this->rows);
        if ($files) {
            $disk = Storage::disk('recordings');
            $disk->delete($disk->allFiles());
            foreach ($this->files as $path => $content) {
                $disk->put($path, $content);
            }
        }
        if ($mark) {
            [$head, $tail] = RestoredCopy::sql($this->startedAt, null);
            // The statements of the backup file. SQLite is still in the test's transaction: a COMMIT would end it.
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
    public static function rows(?string $connection = null): array
    {
        $rows = [];
        foreach (self::tables($connection) as $table) {
            if ($table !== RestoredCopy::TABLE) {
                $rows[$table] = DB::connection($connection)->table($table)->get()->map(static fn (object $row): array => (array) $row)->all();
            }
        }

        return $rows;
    }

    /** [$write] may leave rows that point at one that is not there (yet), as while a backup is read in. */
    public static function inAnyOrder(Closure $write): void
    {
        if (self::onSqlite()) {
            // Until the test's transaction ends, which never saves anything.
            DB::statement('PRAGMA defer_foreign_keys = ON');
            $write();
        } else {
            Schema::withoutForeignKeyConstraints($write);
        }
    }

    public static function onSqlite(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite';
    }

    /** @return list<string> */
    private static function tables(?string $connection = null): array
    {
        $schema = Schema::connection($connection);

        return $schema->getTableListing($schema->getCurrentSchemaName(), schemaQualified: false);
    }

    /** @param  array<string, list<array<string, mixed>>>  $tables  the rows each table has from now on, and no other */
    private static function put(array $tables): void
    {
        self::inAnyOrder(static fn () => DB::transaction(static function () use ($tables): void {
            foreach (array_keys($tables) as $table) {
                DB::table($table)->delete();
            }
            foreach ($tables as $table => $rows) {
                foreach (array_chunk($rows, 20) as $some) {
                    DB::table($table)->insert($some);
                }
            }
        }));
    }

    /**
     * MariaDB ends a transaction by itself when a table is made or dropped, and the mark is a table. So the one a test
     * runs in ends here, before the restore: from then on the test writes as the running site does, each transaction of
     * the app is a real one, and after the test every table is again as the migrations left it.
     */
    private static function endTestTransaction(): void
    {
        $database = DB::connection();
        if (self::onSqlite() || $database->transactionLevel() === 0) {
            return;
        }
        if (self::$untouched === null) {
            // Another connection does not see what this test has written so far.
            config(['database.connections.before-the-test' => config('database.connections.'.$database->getName())]);
            self::$untouched = self::rows('before-the-test');
            DB::purge('before-the-test');
        }
        while ($database->transactionLevel() > 0) {
            $database->commit();
        }
        // The test's own manager counts its transaction as open: what waits for a commit would not wait.
        app()->instance('db.transactions', $transactions = new DatabaseTransactionsManager);
        $database->setTransactionManager($transactions);

        $after = static function (): void {
            Schema::dropIfExists(RestoredCopy::TABLE);
            self::put(self::$untouched ?? []);
            // Else every table is made anew for the next test, as after any test that ended its transaction.
            RefreshDatabaseState::$migrated = self::tables() === array_keys(self::$untouched ?? []);
            DB::disconnect();
        };
        (function () use ($after): void {
            $this->beforeApplicationDestroyed($after);
        })->call(TestSuite::getInstance()->test);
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
