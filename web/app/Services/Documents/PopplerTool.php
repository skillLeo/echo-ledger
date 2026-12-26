<?php

declare(strict_types=1);

namespace App\Services\Documents;

use Illuminate\Support\Facades\Log;
use OverflowException;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Poppler's pdftotext, pdftohtml, pdfinfo and pdftoppm (docs/DEPLOY_VPS.md "Software", built by deploy/poppler), run on a file
 * from a stranger as PdfTool runs qpdf: a list of arguments, no words of a user in it, a memory limit, a time limit, and
 * here also a limit on the answer and an environment without the server's settings. Nothing of a file or of an answer
 * goes into a log or an error. Without the programs nothing here answers, and the caller keeps today's way.
 */
class PopplerTool
{
    /** Seconds one run may take; PageText gives all its runs together no more. */
    public const TIMEOUT = 10;

    public const OK = 'ok';

    public const NOT_AVAILABLE = 'not_available';

    public const PASSWORD = 'password';

    public const BROKEN = 'broken';

    public const TOO_SLOW = 'too_slow';

    /** The first poppler whose pdftotext has `-remove-hyphens`. */
    private const KEEPS_HYPHENS = '26.05';

    /** The long side of a page's picture for a person or a model, in pixels: a model reads no more. */
    private const PICTURE_EDGE = DocumentText::PHOTO_EDGE_PX;

    /** pdftohtml counts in 1.5 pixels for a point. */
    public const PIXELS_PER_POINT = 1.5;

    /** The memory one run may use, in KiB (1 GiB). */
    private const MEMORY_KIB = 1_048_576;

    /** The most one run may answer: 500 full pages are 2 MB of text or 4 MB of pieces, 30 small pictures 8 MB. */
    private const MAX_ANSWER = 10 * 1024 * 1024;

    /** The largest file a run may write, in blocks of 512 bytes (32 MB): it is asked to write none. */
    private const FILE_BLOCKS = 65_536;

    /** @var array<string, string|null> the version by program, once a process */
    private static array $versions = [];

    /** The version (`26.12.0`), or null when pdftotext is missing or doesn't run. */
    public function version(): ?string
    {
        $program = $this->program('pdftotext');
        if (! array_key_exists($program, self::$versions)) {
            $run = $this->run('pdftotext', ['-v'], self::TIMEOUT);
            self::$versions[$program] = preg_match('/pdftotext version ([\d.]+)/', $run['said'], $m) === 1 ? $m[1] : null;
        }

        return self::$versions[$program];
    }

    /** Why PDFs are not read by these programs here, for the health check; null when they are. */
    public function trouble(): ?string
    {
        return match (true) {
            $this->version() === null => 'not found',
            ! $this->keepsHyphens() && app()->isProduction() => $this->version().' is too old: '.self::KEEPS_HYPHENS.' or later is needed',
            default => null,
        };
    }

    /** Whether the programs run here, and are new enough for a live server. */
    public function available(): bool
    {
        return $this->trouble() === null;
    }

    /**
     * Whether pdftotext can leave a hyphen at the end of a line where it is. Older ones, outside their layout mode, make
     * "10-" and "15" on the next line into 1015: a live server refuses them, a developer's computer reads in layout mode.
     */
    public function keepsHyphens(): bool
    {
        return version_compare($this->version() ?? '0', self::KEEPS_HYPHENS, '>=');
    }

    /**
     * The text of every page, in the order of the pages: as sentences run (columns one after the other), or with
     * [$rows] as it stands on the page (a row of a table on one line).
     *
     * @return array{state: string, pages: list<string>}
     */
    public function text(string $path, bool $rows, float $seconds): array
    {
        $run = $this->run('pdftotext', ['-enc', 'UTF-8', '-eol', 'unix', ...($rows ? ['-layout'] : ['-remove-hyphens', 'none']), $path, '-'], $seconds);
        if ($run['state'] !== self::OK) {
            return ['state' => $run['state'], 'pages' => []];
        }
        // Each page ends with a form feed.
        $pages = explode("\f", mb_scrub($run['answer'], 'UTF-8'));
        array_pop($pages);

        return ['state' => $pages === [] ? self::BROKEN : self::OK, 'pages' => $pages];
    }

    /**
     * Every piece of text with its place, size and colour, as pdftohtml's XML; with [$invisible] also the pieces drawn
     * with no ink at all. Null when it can't be told.
     */
    public function pieces(string $path, bool $invisible, float $seconds): ?string
    {
        $run = $this->run('pdftohtml', ['-q', '-xml', '-i', '-nodrm', '-stdout', ...($invisible ? ['-hidden'] : []), $path], $seconds);

        return $run['state'] === self::OK ? mb_scrub($run['answer'], 'UTF-8') : null;
    }

    /**
     * The part of each page a person sees (its crop box), in pdftohtml's pixels from the page's top left corner: left,
     * top, right, bottom. As many as the file has pages; null when it can't be told.
     *
     * @return array<int, array{float, float, float, float}>|null
     */
    public function seen(string $path, float $seconds): ?array
    {
        $run = $this->run('pdfinfo', ['-enc', 'UTF-8', '-box', '-f', '1', '-l', '100000', $path], $seconds);
        if ($run['state'] !== self::OK) {
            return null;
        }
        // The file's own title comes first and could look like these lines: the last one of a page counts.
        $pages = [];
        preg_match_all('/^Page\s+(\d+)\s+(rot|MediaBox|CropBox):((?:\s+-?[\d.]+){1,4})\s*$/m', $run['answer'], $lines, PREG_SET_ORDER);
        foreach ($lines as [, $page, $what, $values]) {
            $pages[(int) $page][$what] = array_map(floatval(...), preg_split('/\s+/', trim($values)) ?: []);
        }
        ksort($pages);
        $out = [];
        foreach ($pages as $number => $page) {
            if (count($page['MediaBox'] ?? []) !== 4 || count($page['CropBox'] ?? []) !== 4) {
                return null;
            }
            [$left, $bottom, $right, $top] = $page['MediaBox'];
            [$cropLeft, $cropBottom, $cropRight, $cropTop] = $page['CropBox'];
            // How much is cut off at the left, top, right and bottom of the sheet; a turned page turns these too.
            $cut = [$cropLeft - $left, $top - $cropTop, $right - $cropRight, $cropBottom - $bottom];
            [$width, $height] = [$right - $left, $top - $bottom];
            for ($turns = ((int) ($page['rot'][0] ?? 0) / 90 % 4 + 4) % 4; $turns > 0; $turns--) {
                $cut = [$cut[3], $cut[0], $cut[1], $cut[2]];
                [$width, $height] = [$height, $width];
            }
            $out[$number] = [
                $cut[0] * self::PIXELS_PER_POINT, $cut[1] * self::PIXELS_PER_POINT,
                ($width - $cut[2]) * self::PIXELS_PER_POINT, ($height - $cut[3]) * self::PIXELS_PER_POINT,
            ];
        }

        return $out;
    }

    /**
     * Small grey pictures of pages [$from] to [$to] (whole pages, [$edge] pixels on their long side), one after the
     * other as PGM; null when they can't be made.
     */
    public function greys(string $path, int $from, int $to, int $edge, float $seconds): ?string
    {
        $run = $this->run('pdftoppm', ['-q', '-gray', '-scale-to', (string) $edge, '-f', (string) $from, '-l', (string) $to, $path], $seconds);

        return $run['state'] === self::OK ? $run['answer'] : null;
    }

    /**
     * One page (1-based) as a person sees it, a PNG; null when it can't be made. For "Check this" and for the model that
     * reads a page: made when it is asked for, never stored.
     *
     * @param  int  $edge  its longer side in pixels
     */
    public function picture(string $pdf, int $page, int $edge = self::PICTURE_EDGE): ?string
    {
        return $this->withFile($pdf, function (string $path) use ($page, $edge): ?string {
            $run = $this->run('pdftoppm', ['-q', '-png', '-cropbox', '-singlefile', '-scale-to', (string) $edge,
                '-f', (string) $page, '-l', (string) $page, $path], self::TIMEOUT);

            return $run['state'] === self::OK && str_starts_with($run['answer'], "\x89PNG") ? $run['answer'] : null;
        });
    }

    /**
     * [$use] with [$pdf] as a file, which is gone afterwards.
     *
     * @template T
     *
     * @param  callable(string): T  $use
     * @return T|null
     */
    public function withFile(string $pdf, callable $use): mixed
    {
        $path = tempnam(sys_get_temp_dir(), 'el-pdf-');
        if ($path === false) {
            return null;
        }
        try {
            return file_put_contents($path, $pdf) === strlen($pdf) ? $use($path) : null;
        } finally {
            @unlink($path);
        }
    }

    /** The folder deploy/poppler builds (its programs in bin/, its fonts beside them); null for the ones on the PATH. */
    private function folder(): ?string
    {
        $folder = config('madad.MM-03c.poppler');

        return is_string($folder) && $folder !== '' ? rtrim($folder, '/') : null;
    }

    private function program(string $name): string
    {
        $folder = $this->folder();

        return $folder === null ? $name : $folder.'/bin/'.$name;
    }

    /**
     * @param  list<string>  $arguments
     * @return array{state: string, answer: string, said: string}
     */
    protected function run(string $name, array $arguments, float $seconds): array
    {
        $folder = $this->folder();
        $fonts = $folder !== null && is_file($folder.'/fonts.conf') ? ['FONTCONFIG_FILE='.$folder.'/fonts.conf'] : [];
        // The memory limit where the system has one (Linux); a crash leaves no copy of the page behind (-c 0). `env -i`: a
        // file that breaks the program finds no settings of the server there. `exec` keeps the program the process that
        // the time limit stops.
        $limits = 'ulimit -c 0; ulimit -t '.self::TIMEOUT.'; ulimit -f '.self::FILE_BLOCKS.'; ulimit -v '.self::MEMORY_KIB.' 2>/dev/null; ';
        $process = new Process(['sh', '-c', $limits.'exec env -i PATH="$PATH" "$@"', 'sh',
            ...$fonts, $this->program($name), ...$arguments]);
        $process->setTimeout(max(0.1, min($seconds, self::TIMEOUT)));
        $answer = '';
        $said = '';
        $full = false;
        try {
            $process->disableOutput();
            $code = $process->run(function (string $type, string $data) use (&$answer, &$said, &$full): void {
                // What is still in the pipe when a program is stopped comes here too.
                if ($full) {
                    return;
                }
                if ($type === Process::ERR) {
                    $said = substr($said.$data, 0, 4096);

                    return;
                }
                if (strlen($answer) + strlen($data) > self::MAX_ANSWER) {
                    $full = true;
                    throw new OverflowException('The program answered too much.');
                }
                $answer .= $data;
            });
        } catch (ProcessTimedOutException) {
            return ['state' => self::TOO_SLOW, 'answer' => '', 'said' => ''];
        } catch (OverflowException) {
            $process->stop(0);

            return ['state' => self::BROKEN, 'answer' => '', 'said' => ''];
        } catch (ProcessSignaledException $e) {
            // It crashed, or ran out of processor time. Counted without a word of the file or its name.
            Log::warning('A PDF program was stopped by a signal.', ['program' => $name, 'signal' => $e->getSignal()]);

            return ['state' => self::BROKEN, 'answer' => '', 'said' => ''];
        } catch (Throwable) {
            return ['state' => self::NOT_AVAILABLE, 'answer' => '', 'said' => ''];
        }
        $state = match (true) {
            $code === 0 => self::OK,
            // The shell's answers for a program that is not there or may not be started.
            in_array($code, [126, 127], true) => self::NOT_AVAILABLE,
            str_contains($said, 'Incorrect password') => self::PASSWORD,
            default => self::BROKEN,
        };

        return ['state' => $state, 'answer' => $answer, 'said' => $said];
    }
}
