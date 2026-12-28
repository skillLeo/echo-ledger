<?php

declare(strict_types=1);

namespace App\Services\Health;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Store;

/**
 * The cache store of the alarms (config/cache.php `alerts`): one file whose room on the disk is taken when it is made, and
 * which is only ever written over in its place. So what is known of the open problems can still be changed when the disk is
 * full, which is the very moment a mail has to go. An ordinary cache file would be emptied first and then not written.
 *
 * The file has two halves. A change goes into the older one, with a number and a checksum: when a write breaks off, the other
 * half still holds what was there before.
 */
final class ReservedFileStore implements LockProvider, Store
{
    /** The room of one half. The most problems that Alarms keeps fit in. */
    public const HALF = 512 * 1024;

    private const HEAD = 16;

    public function __construct(private readonly string $folder) {}

    public function get($key): mixed
    {
        $file = @fopen($this->path(), 'rb');
        if ($file === false) {
            return null;
        }
        try {
            flock($file, LOCK_SH);

            return self::alive(self::newest($file)[0])[$key]['value'] ?? null;
        } finally {
            fclose($file);
        }
    }

    /**
     * @param  array<int, string>  $keys
     * @return array<string, mixed>
     */
    public function many(array $keys): array
    {
        return array_combine($keys, array_map($this->get(...), $keys));
    }

    public function put($key, $value, $seconds): bool
    {
        return $this->change(static function (array $all) use ($key, $value, $seconds): array {
            $all[$key] = ['value' => $value, 'until' => $seconds > 0 ? now()->getTimestamp() + $seconds : null];

            return $all;
        });
    }

    /** @param  array<string, mixed>  $values */
    public function putMany(array $values, $seconds): bool
    {
        $kept = true;
        foreach ($values as $key => $value) {
            $kept = $this->put($key, $value, $seconds) && $kept;
        }

        return $kept;
    }

    public function increment($key, $value = 1): int|bool
    {
        $now = (int) $this->get($key) + $value;

        return $this->forever($key, $now) ? $now : false;
    }

    public function decrement($key, $value = 1): int|bool
    {
        return $this->increment($key, -$value);
    }

    public function forever($key, $value): bool
    {
        return $this->put($key, $value, 0);
    }

    public function touch($key, $seconds): bool
    {
        $value = $this->get($key);

        return $value !== null && $this->put($key, $value, $seconds);
    }

    public function forget($key): bool
    {
        return $this->change(static function (array $all) use ($key): array {
            unset($all[$key]);

            return $all;
        });
    }

    public function flush(): bool
    {
        return $this->change(static fn (): array => []);
    }

    public function getPrefix(): string
    {
        return '';
    }

    public function lock($name, $seconds = 0, $owner = null): FileLock
    {
        return new FileLock($this->folder.'/lock-'.sha1($name), $name, $seconds, $owner);
    }

    public function restoreLock($name, $owner): FileLock
    {
        return $this->lock($name, 0, $owner);
    }

    private function path(): string
    {
        return $this->folder.'/open-problems';
    }

    /** @param  Closure(array<string, array{value: mixed, until: int|null}>): array<string, array{value: mixed, until: int|null}>  $change */
    private function change(Closure $change): bool
    {
        if (! is_dir($this->folder)) {
            @mkdir($this->folder, 0755, true);
        }
        $file = @fopen($this->path(), 'c+b');
        if ($file === false) {
            return false;
        }
        try {
            flock($file, LOCK_EX);
            $missing = 2 * self::HALF - (int) (fstat($file)['size'] ?? 0);
            if ($missing > 0) {
                // Zeros that are really written: a hole in the file would have no room of its own.
                fseek($file, 0, SEEK_END);
                @fwrite($file, str_repeat("\0", $missing));
            }
            [$all, $half, $number] = self::newest($file);
            $text = serialize(self::alive($change($all)));
            if (strlen($text) > self::HALF - self::HEAD) {
                return false;
            }
            $text = pack('JNN', $number + 1, strlen($text), crc32($text)).$text;
            fseek($file, (1 - $half) * self::HALF);

            return @fwrite($file, $text) === strlen($text) && fflush($file);
        } finally {
            fclose($file);
        }
    }

    /**
     * What the newer whole half holds, which half that is, and its number.
     *
     * @param  resource  $file
     * @return array{0: array<string, array{value: mixed, until: int|null}>, 1: int, 2: int}
     */
    private static function newest($file): array
    {
        $newest = [[], 1, 0];
        foreach ([0, 1] as $half) {
            fseek($file, $half * self::HALF);
            $head = (string) fread($file, self::HEAD);
            if (strlen($head) < self::HEAD) {
                continue;
            }
            ['number' => $number, 'length' => $length, 'sum' => $sum] = unpack('Jnumber/Nlength/Nsum', $head);
            if ($number <= $newest[2] || $length < 1 || $length > self::HALF - self::HEAD) {
                continue;
            }
            $text = (string) stream_get_contents($file, $length);
            $all = strlen($text) === $length && crc32($text) === $sum ? @unserialize($text, ['allowed_classes' => false]) : null;
            if (is_array($all)) {
                $newest = [$all, $half, $number];
            }
        }

        return $newest;
    }

    /**
     * @param  array<string, array{value: mixed, until: int|null}>  $all
     * @return array<string, array{value: mixed, until: int|null}>
     */
    private static function alive(array $all): array
    {
        $now = now()->getTimestamp();

        return array_filter($all, static fn (array $entry): bool => $entry['until'] === null || $entry['until'] > $now);
    }
}
