<?php

declare(strict_types=1);

namespace App\Services\Health;

use Illuminate\Cache\Lock;
use RuntimeException;

/**
 * A lock that the system holds on an empty file (ReservedFileStore): it needs no room on the disk, and it is free by itself
 * when its process ends, whatever ended it. Its seconds do not count.
 */
final class FileLock extends Lock
{
    /** @var resource|null */
    private $file = null;

    public function __construct(private readonly string $path, string $name, int $seconds = 0, ?string $owner = null)
    {
        parent::__construct($name, $seconds, $owner);
    }

    public function acquire(): bool
    {
        if (! is_dir(dirname($this->path))) {
            @mkdir(dirname($this->path), 0755, true);
        }
        $file = @fopen($this->path, 'cb');
        if ($file === false) {
            // Nobody else holds it: waiting would only hold up whoever met the problem.
            throw new RuntimeException('The lock of the open problems has no file.');
        }
        if (! flock($file, LOCK_EX | LOCK_NB)) {
            return false;
        }
        $this->file = $file;

        return true;
    }

    public function release(): bool
    {
        if ($this->file === null) {
            return false;
        }
        fclose($this->file);
        $this->file = null;

        return true;
    }

    public function forceRelease(): void
    {
        $this->release();
    }

    protected function getCurrentOwner(): ?string
    {
        return $this->file === null ? null : $this->owner;
    }
}
