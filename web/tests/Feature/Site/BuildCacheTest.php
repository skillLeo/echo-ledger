<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

/*
 * public/.htaccess lets browsers keep Vite's built files for a year: their names carry a hash of their content, so a new
 * build is a new address. Only those names: Filament's and Livewire's files, the fonts and the pictures keep the host's
 * shorter rules, since their names stay the same when they change.
 */

/** The file-name pattern of the year-long rule and the lines inside it. @return array{0: string, 1: string} */
function buildCacheRule(): array
{
    $htaccess = (string) file_get_contents(public_path('.htaccess'));
    expect(preg_match('/<FilesMatch "([^"]+)">(.*?)<\/FilesMatch>/s', $htaccess, $m))->toBe(1);

    return [$m[1], $m[2]];
}

it('keeps every built file a year, unchanged and without asking again', function () {
    [$pattern, $body] = buildCacheRule();

    expect($body)->toContain('Header set Cache-Control "public, max-age=31536000, immutable"')
        ->toContain('Header unset Expires');
    foreach (['site-B86PKdc8.css', 'theme-DqFcwYpy.css', 'console-Cxa1q2qz.css', 'admin-CrV4WEEK.css', 'app-a_b-C9xY.js'] as $name) {
        expect(preg_match('/'.$pattern.'/', $name))->toBe(1, $name);
    }
    $manifest = public_path('build/manifest.json');
    foreach (is_file($manifest) ? (array) json_decode((string) file_get_contents($manifest), true) : [] as $entry) {
        expect(preg_match('/'.$pattern.'/', basename((string) $entry['file'])))->toBe(1, (string) $entry['file']);
    }
});

it('leaves files whose name stays the same when they change to the host\'s own rules', function () {
    [$pattern] = buildCacheRule();
    $names = collect(File::allFiles(public_path()))
        ->reject(fn (SplFileInfo $file): bool => str_starts_with($file->getPathname(), public_path('build')))
        ->map(fn (SplFileInfo $file): string => $file->getFilename())
        ->merge(collect(glob(base_path('vendor/{filament,livewire}/*/dist/{*,*/*,*/*/*}.{js,css}'), GLOB_BRACE))->map(fn (string $path): string => basename($path)))
        ->merge(['livewire.min.js', 'echo.js', 'date-time-picker.js', 'rich-editor.js', 'noto-nastaliq-urdu-arabic.woff2', 'og-image.png', 'favicon.svg']);

    expect($names->count())->toBeGreaterThan(20);
    foreach ($names->unique() as $name) {
        expect(preg_match('/'.$pattern.'/', $name))->toBe(0, $name);
    }
});
