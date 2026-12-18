<?php

declare(strict_types=1);

namespace App\Services\Backup;

use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Writes the database to one gzipped file (QA-H01). MySQL and MariaDB with `mysqldump --single-transaction` (a
 * consistent copy without locking the tables; the password goes in the environment, never on the command line, where
 * other users of a shared host could read it); SQLite by copying its file. BACKUP_DB_CONNECTION picks another
 * connection than the default; BACKUP_MYSQLDUMP the program when it is not on the PATH.
 */
class DatabaseDumper
{
    /** Dumps into [$target] (gzipped) and returns its size in bytes. */
    public function dump(string $target): int
    {
        $name = (string) (config('echoledger.backup.connection') ?: config('database.default'));
        $config = config("database.connections.{$name}");
        if (! is_array($config)) {
            throw new RuntimeException("The database connection {$name} is not configured.");
        }
        $raw = $target.'.raw';
        try {
            match ($config['driver'] ?? null) {
                'mysql', 'mariadb' => $this->mysql($config, $raw),
                'sqlite' => $this->sqlite($config, $raw),
                default => throw new RuntimeException('Backups support MySQL, MariaDB and SQLite, not '.($config['driver'] ?? 'this database').'.'),
            };
            self::gzip($raw, $target);
        } finally {
            @unlink($raw);
        }
        clearstatcache(true, $target);

        return (int) filesize($target);
    }

    /** @param  array<string, mixed>  $config */
    private function mysql(array $config, string $raw): void
    {
        $command = [(string) config('echoledger.backup.mysqldump', 'mysqldump'),
            '--single-transaction', '--quick', '--no-tablespaces', '--hex-blob', '--default-character-set=utf8mb4',
            '--result-file='.$raw];
        if (filled($config['unix_socket'] ?? null)) {
            $command[] = '--socket='.$config['unix_socket'];
        } else {
            $command[] = '--host='.($config['host'] ?? '127.0.0.1');
            $command[] = '--port='.($config['port'] ?? 3306);
        }
        $command[] = '--user='.($config['username'] ?? '');
        $command[] = (string) ($config['database'] ?? '');

        $result = Process::timeout(3600)->env(['MYSQL_PWD' => (string) ($config['password'] ?? '')])->run($command);
        clearstatcache(true, $raw);
        if (! $result->successful() || ! is_file($raw) || filesize($raw) === 0) {
            // mysqldump's own words name the problem (a wrong password, a missing grant); they never hold the password.
            throw new RuntimeException('mysqldump failed: '.trim(mb_substr($result->errorOutput(), 0, 300)));
        }
    }

    /** @param  array<string, mixed>  $config */
    private function sqlite(array $config, string $raw): void
    {
        $path = (string) ($config['database'] ?? '');
        if ($path === '' || $path === ':memory:' || ! is_file($path)) {
            throw new RuntimeException('The SQLite database is not a file, so there is nothing to copy.');
        }
        if (! copy($path, $raw)) {
            throw new RuntimeException('The SQLite database file could not be copied.');
        }
    }

    private static function gzip(string $source, string $target): void
    {
        $in = fopen($source, 'rb');
        $out = gzopen($target, 'wb6');
        if ($in === false || $out === false) {
            throw new RuntimeException('The database backup could not be written.');
        }
        try {
            while (! feof($in)) {
                gzwrite($out, (string) fread($in, 1024 * 1024));
            }
        } finally {
            fclose($in);
            gzclose($out);
        }
        @chmod($target, 0600);
    }
}
