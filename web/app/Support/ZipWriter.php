<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonInterface;
use Closure;
use RuntimeException;

/**
 * A ZIP written as it goes to a stream (the response, while it is made): each entry stored as it is (no packing: sound,
 * pictures and documents gain little), its size and check sum read before it is written, so any unzip program reads it.
 * Entries and the whole stay under 4 GB (the caller's limit is lower; one past it throws before any of it is written). When the other end goes away (a download
 * stopped), nothing more is written: see stopped().
 */
final class ZipWriter
{
    /** The largest size and place the format's 32 bits hold. */
    private const MOST = 0xFFFFFFFF;

    private int $offset = 0;

    /** @var list<string> */
    private array $directory = [];

    private bool $stopped = false;

    /** @var Closure(): bool */
    private readonly Closure $gone;

    /**
     * @param  resource  $out
     * @param  (Closure(): bool)|null  $gone  whether the other end went away; by default the client's connection
     */
    public function __construct(private $out, private readonly CarbonInterface $at, ?Closure $gone = null)
    {
        $this->gone = $gone ?? static fn (): bool => connection_aborted() === 1;
    }

    /** Whether the other end went away: nothing more is written, and the caller can stop making entries. */
    public function stopped(): bool
    {
        return $this->stopped;
    }

    /** [$name] (a safe path inside the ZIP) holding [$bytes]. */
    public function addString(string $name, string $bytes): void
    {
        $this->header($name, (int) hexdec(hash('crc32b', $bytes)), strlen($bytes));
        $this->write($bytes);
    }

    /**
     * [$name] holding [$size] bytes whose check sum is [$crc], which [$pieces] hands over one piece at a time (each to
     * the function it is given) once the header is written: a file read once for its sum and once more into the ZIP is
     * never whole anywhere. Any other count than [$size] throws, so a ZIP never holds less or more than it says.
     *
     * @param  Closure(Closure(string): void): void  $pieces
     */
    public function addPieces(string $name, int $crc, int $size, Closure $pieces): void
    {
        $this->header($name, $crc, $size);
        $given = 0;
        $pieces(function (string $piece) use (&$given): void {
            $given += strlen($piece);
            $this->write($piece);
        });
        if ($given !== $size) {
            throw new RuntimeException('A file for the zip was not the size it was read as.');
        }
    }

    /** The list of entries at the end: the ZIP is whole once this is written. */
    public function finish(): void
    {
        $start = $this->offset;
        $directory = implode('', $this->directory);
        $this->write($directory);
        $count = count($this->directory);
        $this->write(pack('VvvvvVVv', 0x06054B50, 0, 0, $count, $count, strlen($directory), $start, 0));
    }

    private function header(string $name, int $crc, int $size): void
    {
        // 30 bytes are the header's own; the list at the end needs its place under 4 GB too.
        if ($this->offset + 30 + strlen($name) + $size > self::MOST) {
            throw new RuntimeException('A zip holds at most 4 GB.');
        }
        [$time, $date] = $this->dosTime();
        // Version 2.0, names in UTF-8 (bit 11), stored (method 0).
        $common = pack('vvvvvVVVvv', 20, 0x0800, 0, $time, $date, $crc, $size, $size, strlen($name), 0);
        $this->directory[] = pack('Vv', 0x02014B50, 20).$common.pack('vvvVV', 0, 0, 0, 0, $this->offset).$name;
        $this->write(pack('V', 0x04034B50).$common.$name);
    }

    /** @return array{int, int} */
    private function dosTime(): array
    {
        $at = $this->at;

        return [($at->hour << 11) | ($at->minute << 5) | intdiv($at->second, 2), ((max(1980, $at->year) - 1980) << 9) | ($at->month << 5) | $at->day];
    }

    private function write(string $bytes): void
    {
        if ($bytes === '' || $this->stopped) {
            return;
        }
        if (fwrite($this->out, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Could not write the zip.');
        }
        $this->offset += strlen($bytes);
        // Sent on now, so a connection gone is noticed here, not at the end.
        flush();
        $this->stopped = ($this->gone)();
    }
}
