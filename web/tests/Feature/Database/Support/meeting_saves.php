<?php

declare(strict_types=1);

use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Two people who save at the same moment, one step after the other in one test. On MariaDB and MySQL the second one has a
 * connection of its own, so the first one's transaction shows its plain reads as they were when it began. On SQLite, where
 * the tests run in memory, both share one connection: the order of the steps is the same, only that part is missing.
 */

/** Whether the tests run on a server that locks rows. */
function locksRows(): bool
{
    return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
}

/**
 * From here on what the test saves is saved for everybody: the transaction RefreshDatabase keeps around a test ends, and
 * putBackWhatWasThere() undoes the test afterwards. Nothing to do on SQLite.
 */
function saveForEverybody(object $test): void
{
    if (! locksRows()) {
        return;
    }
    DB::rollBack(0);
    // With a name of its own: a model remembers the name of the connection it came from and saves itself there.
    config(['database.connections.somebody_else' => [...DB::connection()->getConfig(), 'name' => 'somebody_else']]);
    // A test that waits for itself fails soon, and somebody who has to wait for us (hasToWait()) gives up sooner.
    DB::statement('set session innodb_lock_wait_timeout = 3');
    DB::connection('somebody_else')->statement('set session innodb_lock_wait_timeout = 1');
    $test->wasThere = [];
    foreach (DB::connection()->getSchemaBuilder()->getTableListing(DB::connection()->getDatabaseName(), schemaQualified: false) as $table) {
        $test->wasThere[$table] = DB::table($table)->get()->map(fn (object $row): array => (array) $row)->all();
    }
}

function putBackWhatWasThere(object $test): void
{
    if (! isset($test->wasThere)) {
        return;
    }
    DB::rollBack(0);
    DB::purge('somebody_else');
    DB::statement('set session foreign_key_checks = 0');
    foreach ($test->wasThere as $table => $rows) {
        if (DB::table($table)->get()->map(fn (object $row): array => (array) $row)->all() === $rows) {
            continue;
        }
        DB::table($table)->delete();
        foreach (array_chunk($rows, 100) as $some) {
            DB::table($table)->insert($some);
        }
    }
    DB::statement('set session foreign_key_checks = 1');
    // RefreshDatabase builds all tables again for the next test when it finds no transaction open here.
    DB::beginTransaction();
}

/**
 * @template T
 *
 * @param  Closure(): T  $do
 * @return T
 */
function asSomebodyElse(Closure $do): mixed
{
    if (! locksRows()) {
        return $do();
    }
    $mine = DB::getDefaultConnection();
    DB::setDefaultConnection('somebody_else');
    try {
        return $do();
    } finally {
        DB::setDefaultConnection($mine);
    }
}

/**
 * Whether [$do] has to wait for a row our transaction holds. In a test it would wait for ever, so it gives up after a
 * second and nothing of it is saved; a real request goes on when we are done, which the test does by hand.
 */
function hasToWait(Closure $do): bool
{
    try {
        $do();
    } catch (QueryException|DeadlockException $e) {
        // In a transaction inside another one the framework puts its own around it.
        $told = $e instanceof DeadlockException ? $e->getPrevious() : $e;
        if ($told instanceof QueryException && ($told->errorInfo[1] ?? null) === 1205) {
            return true;
        }

        throw $e;
    }

    return false;
}

/**
 * Somebody else does [$do] right after the first of our queries that matches [$query] (names without quotes), once.
 * Returns how often it happened, so a test can say that it did.
 *
 * @return Closure(): int
 */
function meanwhile(string $query, Closure $do): Closure
{
    $times = 0;
    $mine = DB::getDefaultConnection();
    DB::listen(function (QueryExecuted $event) use (&$times, $query, $do, $mine): void {
        if ($times > 0 || $event->connectionName !== $mine || preg_match($query, plainSql($event->sql)) !== 1) {
            return;
        }
        $times++;
        asSomebodyElse($do);
    });

    return function () use (&$times): int {
        return $times;
    };
}
