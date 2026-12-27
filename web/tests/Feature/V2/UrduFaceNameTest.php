<?php

declare(strict_types=1);

/*
 * The Urdu face we send has a name of its own, "EL Nastaliq". Macs come with a "Noto Nastaliq Urdu", and Safari
 * draws that one for weights 400 and 700 when our face carries its name: narrower words, and its own digits.
 */

/** @return array<string, string> every page, stylesheet and class that can name a font, by path */
function urduFaceSources(): array
{
    $sources = [];
    foreach (['resources/views' => '/\.blade\.php$/', 'resources/css' => '/\.css$/', 'app' => '/\.php$/'] as $folder => $kind) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($folder), FilesystemIterator::SKIP_DOTS)) as $file) {
            if (preg_match($kind, $file->getFilename()) === 1) {
                $sources[str_replace(base_path().'/', '', $file->getPathname())] = (string) file_get_contents($file->getPathname());
            }
        }
    }

    return $sources;
}

it('never gives the face we send the name of a font a Mac has', function () {
    $sources = urduFaceSources();
    $clash = array_filter($sources, fn (string $text): bool => preg_match('/@font-face\s*\{\s*font-family:\s*["\']Noto Nastaliq Urdu["\']/', $text) === 1);

    expect(array_keys($clash))->toBe([])
        ->and(implode("\n", $sources))->toContain('@font-face { font-family: "EL Nastaliq"; src: url(')
        ->and($sources['resources/css/tokens.css'])->toContain('--el-font-family-urdu: "EL Nastaliq", ');
});

it('names the computer\'s own Nastaliq only where no Urdu face is sent', function () {
    $named = array_keys(array_filter(urduFaceSources(), fn (string $text): bool => preg_match('/["\']Noto Nastaliq Urdu["\']/', (string) preg_replace('/\{\{--.*?--\}\}/s', '', $text)) === 1));
    sort($named);

    // Exported pages, which are files on their own (also the mark in one, and a client's copy of what was agreed), and "اردو" in
    // the website's footer on English pages.
    expect($named)->toBe([
        'app/Services/TranscriptExporter.php',
        'app/Services/Views/CheckMarks.php',
        'resources/views/agreement/copy.blade.php',
        'resources/views/exports/ai-waiting.blade.php',
        'resources/views/site/layout.blade.php',
        'resources/views/site/v2/layout.blade.php',
    ]);
});
