<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Services\Deletions\RestoredCopy;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Writes the database to one gzipped file (QA-H01). MySQL and MariaDB with `mysqldump --single-transaction` (a
 * consistent copy without locking the tables; the password goes in the environment, never on the command line, where
 * other users of a shared host could read it); SQLite by copying its file. BACKUP_DB_CONNECTION picks another
 * connection than the default; BACKUP_MYSQLDUMP the program when it is not on the PATH.
 *
 * The copy carries a mark the live database does not have (Deletions\RestoredCopy): once it is imported the site stays
 * closed until what was deleted since was deleted there too.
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
        $prefix = (string) ($config['prefix'] ?? '');
        // Before the dump: what is deleted while it runs may still be in the copy.
        $startedAt = now()->getTimestamp();
        [$head, $tail] = ['', ''];
        try {
            switch ($config['driver'] ?? null) {
                case 'mysql':
                case 'mariadb':
                    $this->mysql($config, $raw);
                    [$head, $tail] = RestoredCopy::sql($startedAt, $this->clock($name), $prefix);
                    break;
                case 'sqlite':
                    $this->sqlite($config, $raw);
                    RestoredCopy::markFile($raw, $startedAt, $prefix);
                    break;
                default:
                    throw new RuntimeException('Backups support MySQL, MariaDB and SQLite, not '.($config['driver'] ?? 'this database').'.');
            }
            self::gzip($raw, $target, $head, $tail);
        } finally {
            @unlink($raw);
        }
        clearstatcache(true, $target);

        return (int) filesize($target);
    }

    /** How the copied database reads a fixed time (RestoredCopy::clock). */
    protected function clock(string $connection): ?string
    {
        return RestoredCopy::clock($connection);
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

    private static function gzip(string $source, string $target, string $head = '', string $tail = ''): void
    {
        $in = fopen($source, 'rb');
        $out = gzopen($target, 'wb6');
        if ($in === false || $out === false) {
            throw new RuntimeException('The database backup could not be written.');
        }
        try {
            gzwrite($out, $head);
            while (! feof($in)) {
                gzwrite($out, (string) fread($in, 1024 * 1024));
            }
            gzwrite($out, $tail);
        } finally {
            fclose($in);
            gzclose($out);
        }
        @chmod($target, 0600);
    }
}
