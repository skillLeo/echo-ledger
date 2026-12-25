<?php

declare(strict_types=1);

namespace App\Services\Deletions;

use App\Services\SettingsRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use Throwable;

/**
 * The mark of a database that came out of a backup: a small table of its own, `restored_copy`, which the backup file
 * makes before anything else (DatabaseDumper) and the live database never has. While it is there the site is closed
 * (ClosedAfterRestore), until the list of deletions was applied (AfterRestore).
 *
 * It holds when the copy was made, whether the import reached the end of the file (its last statement says so), and how
 * the database that was copied reads one fixed time, so a server in another time zone is noticed.
 */
final readonly class RestoredCopy
{
    public const TABLE = 'restored_copy';

    /** So long before the copy began a line still counts as written after it: the server's clock may have been put right since. */
    public const MARGIN_SECONDS = 600;

    /** One in winter and one in summer: two time zones can agree on one of them. */
    private const FIXED_TIMES = ['2026-01-01 00:00:00', '2026-07-01 00:00:00'];

    /**
     * @param  int|null  $madeAt  the copy holds everything up to then (null: the import broke off before it said)
     * @param  string|null  $clock  what clock() said where the copy was made
     */
    private function __construct(public ?int $madeAt, public bool $complete, public ?string $clock) {}

    /** The mark in this database, or null: it is no restored copy, or its list was applied. */
    public static function find(?string $connection = null): ?self
    {
        if (! Schema::connection($connection)->hasTable(self::TABLE)) {
            return null;
        }
        $row = DB::connection($connection)->table(self::TABLE)->first();

        return new self($row === null ? null : (int) $row->made_at, $row !== null && (int) $row->complete === 1, $row?->clock === null ? null : (string) $row->clock);
    }

    /** Takes the mark away: the site opens. */
    public static function clear(): void
    {
        Schema::dropIfExists(self::TABLE);
        app(SettingsRepository::class)->flush();
    }

    /**
     * What a copy of MySQL or MariaDB begins and ends with. The mark comes before the first table, so an import that
     * breaks off anywhere leaves the site closed, and the last statement is the only one that says it is whole.
     *
     * @return array{0: string, 1: string}
     */
    public static function sql(int $startedAt, ?string $clock, string $prefix = ''): array
    {
        $table = '`'.$prefix.self::TABLE.'`';
        $clock = $clock !== null && preg_match('/^[\d ]{1,40}$/', $clock) === 1 ? "'{$clock}'" : 'NULL';

        return [
            "-- A copy of the site's database. After an import the site stays closed until `php artisan echoledger:after-restore`.\n"
                ."DROP TABLE IF EXISTS {$table};\n"
                ."CREATE TABLE {$table} (`made_at` BIGINT NOT NULL, `complete` TINYINT NOT NULL DEFAULT 0, `clock` VARCHAR(40) NULL);\n"
                ."INSERT INTO {$table} (`made_at`, `clock`) VALUES (".($startedAt - self::MARGIN_SECONDS).", {$clock});\n",
            "\nUPDATE {$table} SET `complete` = 1;\nCOMMIT;\n",
        ];
    }

    /** Marks the copied file of an SQLite database (a file cut short is no database, so this copy is whole). */
    public static function markFile(string $file, int $startedAt, string $prefix = ''): void
    {
        $copy = new PDO('sqlite:'.$file, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $table = '"'.$prefix.self::TABLE.'"';
        $copy->exec("CREATE TABLE {$table} (made_at INTEGER NOT NULL, complete INTEGER NOT NULL DEFAULT 0, clock TEXT NULL)");
        $copy->exec("INSERT INTO {$table} (made_at, complete) VALUES (".($startedAt - self::MARGIN_SECONDS).', 1)');
    }

    /**
     * What the database makes of two fixed times, in Unix seconds: other numbers are another time zone, and there every
     * row would look as if it was made at another time. Null where it has none (SQLite) or cannot say.
     */
    public static function clock(?string $connection = null): ?string
    {
        try {
            $database = DB::connection($connection);

            return in_array($database->getDriverName(), ['mysql', 'mariadb'], true)
                ? (string) $database->scalar("select concat(unix_timestamp(?), ' ', unix_timestamp(?))", self::FIXED_TIMES) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
