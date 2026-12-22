<?php

declare(strict_types=1);

namespace App\Services\Documents;

use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * A PDF's page count and its parts, from qpdf (docs/DEPLOY_VPS.md "Software"), never parsed by hand. qpdf runs on a
 * temporary copy with a time limit and a memory limit (which also caps what it may unpack); a part it writes is never
 * larger than the file it came from allows. When qpdf is missing, or can't read the file (encrypted, broken), the
 * answer is null and the caller refuses the PDF: a page count is never guessed.
 */
class PdfTool
{
    /**
     * Seconds one qpdf run may take: counting the pages and cutting a part are quick, and a PDF read (a job on the
     * assist-prep queue, 180 s at most) has its model calls to fit around them.
     */
    public const TIMEOUT = 10;

    /** The memory one qpdf run may use, in KiB (1 GiB): with it, what qpdf unpacks stays bounded. */
    private const MEMORY_KIB = 1_048_576;

    /** @var array<string, string|null> qpdf's version by binary, once a process */
    private static array $versions = [];

    /** qpdf's version line (`qpdf version 12.4.3`), or null when the binary is missing or doesn't run. */
    public function version(): ?string
    {
        $binary = (string) config('assist_prep.qpdf', 'qpdf');
        if (! array_key_exists($binary, self::$versions)) {
            $out = $this->run(['--version']);
            self::$versions[$binary] = $out !== null && preg_match('/qpdf version [\d.]+/i', $out, $m) === 1 ? $m[0] : null;
        }

        return self::$versions[$binary];
    }

    /** Whether qpdf runs here (else PDFs are refused with `503 pdf_not_set_up`). */
    public function available(): bool
    {
        return $this->version() !== null;
    }

    /** How many pages a PDF has; null when it can't be told. */
    public function pages(string $pdf): ?int
    {
        if (! str_starts_with(ltrim(substr($pdf, 0, 1024)), '%PDF-')) {
            return null;
        }

        return $this->withFile($pdf, function (string $path): ?int {
            $out = $this->run(['--show-npages', $path]);
            if ($out === null || preg_match('/^\s*(\d+)\s*$/', $out, $m) !== 1) {
                return null;
            }
            $pages = (int) $m[1];

            return $pages > 0 && $pages <= 100_000 ? $pages : null;
        });
    }

    /**
     * Pages [$from] to [$to] (1-based, inclusive) of [$pdf] as a PDF of their own, at most [$maxBytes] long; null when
     * qpdf can't write it.
     */
    public function part(string $pdf, int $from, int $to, int $maxBytes): ?string
    {
        return $this->withFile($pdf, function (string $path) use ($from, $to, $maxBytes): ?string {
            $target = $path.'.part.pdf';
            try {
                if ($this->run(['--empty', '--pages', $path, $from.'-'.$to, '--', $target]) === null || ! is_file($target)) {
                    return null;
                }
                $size = (int) filesize($target);
                if ($size <= 0 || $size > $maxBytes) {
                    return null;
                }

                return (string) file_get_contents($target);
            } finally {
                @unlink($target);
            }
        });
    }

    /**
     * @template T
     *
     * @param  callable(string): T  $use
     * @return T|null
     */
    private function withFile(string $pdf, callable $use): mixed
    {
        $path = tempnam(sys_get_temp_dir(), 'el-pdf-');
        if ($path === false) {
            return null;
        }
        try {
            file_put_contents($path, $pdf);

            return $use($path);
        } finally {
            @unlink($path);
        }
    }

    /**
     * qpdf's output for [$arguments]; null when it is missing, fails or runs too long. Its warnings (exit code 3, a
     * file it could repair) still count as read.
     *
     * @param  list<string>  $arguments
     */
    protected function run(array $arguments): ?string
    {
        $binary = (string) config('assist_prep.qpdf', 'qpdf');
        // The memory limit where the system has one (Linux); `exec` keeps qpdf the process the time limit stops.
        $flags = $arguments === ['--version'] ? [] : ['--no-warn'];
        $process = new Process(['sh', '-c', 'ulimit -v '.self::MEMORY_KIB.' 2>/dev/null; exec "$@"', 'sh', $binary, ...$flags, ...$arguments]);
        $process->setTimeout(self::TIMEOUT);
        try {
            $process->run();
        } catch (ProcessTimedOutException|ProcessFailedException) {
            return null;
        } catch (Throwable) {
            return null;
        }

        return in_array($process->getExitCode(), [0, 3], true) ? $process->getOutput() : null;
    }
}
