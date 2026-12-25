<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Deletes the database cache's rows past their time, and its locks'. Reading an expired row removes only that one, so a
 * key nobody asks for again (a limit's count for an address that never came back) would stay for good. Daily.
 */
final class PruneCache extends Command
{
    /** At most this many rows in one DELETE, so a big clean-up never holds the table for long. */
    private const CHUNK = 1000;

    protected $signature = 'echoledger:prune-cache';

    protected $description = 'Delete expired rows from the database cache and its locks';

    public function handle(): int
    {
        /** @var array{connection?: string|null, table?: string|null, lock_connection?: string|null, lock_table?: string|null} $store */
        $store = (array) config('cache.stores.database');
        $rows = $this->prune($store['connection'] ?? null, $store['table'] ?? 'cache');
        $locks = $this->prune($store['lock_connection'] ?? $store['connection'] ?? null, $store['lock_table'] ?? 'cache_locks');
        $this->info("Removed {$rows} expired cache row(s) and {$locks} lock(s).");

        return self::SUCCESS;
    }

    /** The same rule as the store's own: a row is over from the second in `expiration`. */
    private function prune(?string $connection, string $table): int
    {
        $now = now()->getTimestamp();
        $removed = 0;
        do {
            $gone = DB::connection($connection)->table($table)->where('expiration', '<=', $now)->limit(self::CHUNK)->delete();
            $removed += $gone;
        } while ($gone === self::CHUNK);

        return $removed;
    }
}
