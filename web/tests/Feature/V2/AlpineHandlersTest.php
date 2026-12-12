<?php

declare(strict_types=1);

/*
 * FIX-09: Alpine runs a handler (x-on:…, @…) as an expression, so one that starts with a statement Alpine does not wrap
 * (try, for, while, switch, throw) fails as the page loads ("Unexpected token 'try'") and its control does nothing.
 * Such a handler runs inside a function instead: (async () => { try { … } catch (e) { … } })().
 */

it('has no Alpine handler that starts with a statement Alpine cannot run as an expression', function () {
    $bad = [];
    $views = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('views'), FilesystemIterator::SKIP_DOTS));
    foreach ($views as $file) {
        if (! str_ends_with($file->getFilename(), '.blade.php')) {
            continue;
        }
        $html = (string) file_get_contents($file->getPathname());
        preg_match_all('/(?:x-on:|@)[a-z][\w.:-]*="\s*(try|for|while|switch|throw|do)\b/i', $html, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[0] as [$text, $at]) {
            $bad[] = str_replace(resource_path('views').'/', '', $file->getPathname()).':'.(substr_count(substr($html, 0, $at), "\n") + 1).' '.trim($text);
        }
    }

    expect($bad)->toBe([]);
});
