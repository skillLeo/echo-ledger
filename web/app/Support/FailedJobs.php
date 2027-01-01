<?php

declare(strict_types=1);

namespace App\Support;

use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use PDOException;
use Throwable;

/**
 * Keeps in `failed_jobs`, which nobody clears, what went wrong with a job, without anybody's words. A database error names what
 * was to be written (the title of a call, an address) in its statement and in the database's own words ("Duplicate entry '…'"):
 * of it stay its class, the SQLSTATE, the database's number, the statement with question marks and where it happened. Every
 * other error stays as it is. What a function was given stands in no trace at all (AppServiceProvider).
 */
final class FailedJobs extends DatabaseUuidFailedJobProvider
{
    public function log($connection, $queue, $payload, $exception)
    {
        return parent::log($connection, $queue, $payload, new class(self::withoutValues($exception)) extends Exception
        {
            public function __toString(): string
            {
                return $this->message;
            }
        });
    }

    /** [$e] as PHP writes it, with every error before it, and none of them with the values of a statement. */
    public static function withoutValues(Throwable $e): string
    {
        $text = (string) $e;
        // The outer one first: a query's message begins with its driver's. Also where another error repeats them.
        for ($one = $e; $one !== null; $one = $one->getPrevious()) {
            if ($one instanceof PDOException && $one->getMessage() !== '') {
                $text = str_replace($one->getMessage(), self::ofDatabase($one), $text);
            }
        }

        return $text;
    }

    private static function ofDatabase(PDOException $e): string
    {
        $driver = $e instanceof QueryException ? (string) $e->getPrevious()?->getMessage() : $e->getMessage();
        $state = $e->errorInfo[0] ?? (preg_match('/SQLSTATE\[(\w+)\]/', $driver, $named) === 1 ? $named[1] : null);
        // Without one it is PHP that speaks ("There is no active transaction"), and it names no value.
        $said = $state === null ? $driver : trim("SQLSTATE[{$state}] ".($e->errorInfo[1] ?? ''));

        return $e instanceof QueryException ? "{$said} (Connection: {$e->getConnectionName()}, SQL: {$e->getSql()})" : $said;
    }
}
