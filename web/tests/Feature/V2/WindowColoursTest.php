<?php

declare(strict_types=1);

/*
 * One teal accent and the theme's own colours (C10 item 5): the console windows that style their own lists (a
 * recording's Compare transcripts and Engine results, a share link's log) take the muted text, the warning and the
 * danger colours from the theme's tokens, so they match the rest of the console in light and dark, not Tailwind's
 * slate, amber and rose.
 */

it('colours the windows\' own lists by the theme\'s tokens, with no colour of their own', function (string $view, array $tokens) {
    $html = (string) file_get_contents(resource_path("views/filament/pages/{$view}.blade.php"));

    expect($html)->not->toMatch('~#[0-9A-Fa-f]{3,8}\b~')
        ->and(array_filter($tokens, fn (string $token): bool => ! str_contains($html, "var({$token})")))->toBe([]);
})->with([
    'transcript compare' => ['transcript-compare', ['--text-muted', '--danger']],
    'share log' => ['share-log', ['--text-muted']],
    'engine results' => ['engine-results', ['--text-muted', '--warning']],
]);
