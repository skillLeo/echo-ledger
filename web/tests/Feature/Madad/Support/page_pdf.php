<?php

declare(strict_types=1);

use App\Services\Documents\PopplerTool;

/*
 * PDFs drawn by hand for the page reader's tests: letters at a place, in a size, a colour or none, so that each way to
 * hide text on a page can be tried; and stand-ins for the programs, for what the real ones do only on a bad day.
 */

/** Poppler runs here; on GitHub it has to (docs/DEPLOY_VPS.md "Software"). */
function requirePoppler(): void
{
    if (app(PopplerTool::class)->version() === null) {
        if (getenv('CI') !== false) {
            throw new RuntimeException('poppler-utils is missing on this runner (.github/workflows/web.yml).');
        }
        test()->markTestSkipped('poppler is not installed (docs/DEPLOY_VPS.md "Software").');
    }
}

/**
 * A PDF with a page for each content stream; the font is F1 (Helvetica), and G draws with almost no ink.
 *
 * @param  list<string>  $streams
 */
function pagePdf(array $streams, string $page = ''): string
{
    $objects = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        4 => '<< /Font << /F1 3 0 R >> /ExtGState << /G << /ca 0.02 >> /N << /ca 1 >> >> >>',
    ];
    $kids = [];
    foreach ($streams as $i => $stream) {
        [$sheet, $content] = [5 + 2 * $i, 6 + 2 * $i];
        $kids[] = $sheet.' 0 R';
        $objects[$sheet] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] {$page} /Contents {$content} 0 R /Resources 4 0 R >>";
        $objects[$content] = '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream";
    }
    $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
    ksort($objects);
    $out = "%PDF-1.7\n";
    $offsets = [];
    foreach ($objects as $number => $body) {
        $offsets[] = strlen($out);
        $out .= "{$number} 0 obj\n{$body}\nendobj\n";
    }
    $xref = strlen($out);
    $out .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
    foreach ($offsets as $offset) {
        $out .= sprintf("%010d 00000 n \n", $offset);
    }

    return $out."trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
}

/** Letters at a place (points from the bottom left corner), in a size, after what sets their colour or way of drawing. */
function letters(int $x, int $y, string $text, int $size = 12, string $before = '0 g 0 Tr'): string
{
    return "BT {$before} /F1 {$size} Tf 1 0 0 1 {$x} {$y} Tm ({$text}) Tj ET\n";
}

/** Two sentences a person sees, so that the page is one for code. */
function plainLines(): string
{
    return letters(72, 700, 'This offer is for the website of the shop in Riyadh.').letters(72, 680, 'The price is 5,000 riyals per month.');
}

/** The programs' folder with shell scripts in their places: name => what it does. Gone when the test ends. */
function pretendPoppler(array $scripts): string
{
    $folder = sys_get_temp_dir().'/el-poppler-'.bin2hex(random_bytes(6));
    mkdir($folder.'/bin', 0700, true);
    foreach ($scripts as $name => $does) {
        file_put_contents("{$folder}/bin/{$name}", "#!/bin/sh\n{$does}\n");
        chmod("{$folder}/bin/{$name}", 0700);
    }
    config(['madad.MM-03c.poppler' => $folder]);

    return $folder;
}

/** Poppler as if a file's pages held these texts: the kind of page and the numbers are tried without a PDF. */
function popplerSaying(string ...$pages): PopplerTool
{
    return new class(array_values($pages)) extends PopplerTool
    {
        /** @param list<string> $said */
        public function __construct(private readonly array $said) {}

        public function version(): ?string
        {
            return '26.12.0';
        }

        public function text(string $path, bool $rows, float $seconds): array
        {
            return ['state' => self::OK, 'pages' => $this->said];
        }

        public function seen(string $path, float $seconds): ?array
        {
            return array_fill(1, count($this->said), [0.0, 0.0, 918.0, 1188.0]);
        }

        public function pieces(string $path, bool $invisible, float $seconds): ?string
        {
            return null;
        }
    };
}

/** A PopplerTool that finds this text on one page, and these pieces (lines of `pdftohtml -xml`) with it. */
function popplerWithPieces(string $text, string $pieces): PopplerTool
{
    return new class($text, $pieces) extends PopplerTool
    {
        public function __construct(private readonly string $text, private readonly string $pieces) {}

        public function version(): ?string
        {
            return '26.12.0';
        }

        public function text(string $path, bool $rows, float $seconds): array
        {
            return ['state' => self::OK, 'pages' => [$this->text]];
        }

        public function seen(string $path, float $seconds): ?array
        {
            return [1 => [0.0, 0.0, 918.0, 1188.0]];
        }

        public function pieces(string $path, bool $invisible, float $seconds): ?string
        {
            return "<?xml version=\"1.0\"?>\n<pdf2xml producer=\"poppler\">\n<page number=\"1\" position=\"absolute\" top=\"0\" left=\"0\" height=\"1188\" width=\"918\">\n"
                .$this->pieces."\n</page>\n</pdf2xml>\n";
        }

        public function greys(string $path, int $first, int $last, int $edge, float $seconds): ?string
        {
            return "P5\n40 50\n255\n".str_repeat("\x00\xFF", 1000);
        }
    };
}

/** What a person reads in a PDF, sheet after sheet, as poppler finds it. */
function pdfReads(string $pdf): string
{
    requirePoppler();
    $made = Process::input($pdf)->run(['pdftotext', '-raw', '-enc', 'UTF-8', '-', '-']);

    return trim((string) preg_replace(['/[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '/\s+/u'], ['', ' '], $made->output()));
}
