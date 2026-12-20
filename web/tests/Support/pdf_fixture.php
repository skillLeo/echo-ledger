<?php

declare(strict_types=1);

/*
 * A small, valid PDF (catalog, page tree, cross-reference table) of a given number of blank pages, for tests that
 * count or split pages with qpdf. Skips the test where qpdf is not installed.
 */

if (! function_exists('pdfFixture')) {
    function pdfFixture(int $pages): string
    {
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>'];
        $kids = [];
        for ($i = 0; $i < $pages; $i++) {
            $kids[] = (3 + $i).' 0 R';
            $objects[3 + $i] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>';
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.$pages.' >>';
        ksort($objects);
        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($out);
            $out .= "{$number} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $out .= sprintf("%010d 00000 n \n", $offset);
        }

        return $out.'trailer'."\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    function requireQpdf(): void
    {
        $binary = (string) config('assist_prep.qpdf', 'qpdf');
        exec('command -v '.escapeshellarg($binary).' 2>/dev/null', $out, $code);
        if ($code !== 0) {
            test()->markTestSkipped('qpdf is not installed (docs/DEPLOY_VPS.md "Software").');
        }
    }
}
