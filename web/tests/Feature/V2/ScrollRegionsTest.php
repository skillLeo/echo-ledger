<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/*
 * A table or chart wider than a phone scrolls sideways inside its own box. That box takes focus and has a name, so the
 * columns off the edge can be reached from the keyboard and a screen reader says what it scrolls (axe
 * scrollable-region-focusable; BW-19: Admin › Overview, Server usage, Live Assist and the console's Usage and People).
 */

it('lets every box that scrolls sideways take focus and say what it holds', function () {
    $bare = [];
    foreach (Finder::create()->files()->in(resource_path('views'))->name('*.blade.php') as $file) {
        preg_match_all('~<div\b[^>]*style="[^"]*overflow-x:\s*auto[^"]*"[^>]*>~', $file->getContents(), $boxes);
        foreach ($boxes[0] as $box) {
            if (! str_contains($box, 'tabindex="0"') || ! preg_match('~aria-label="[^"]+"~', $box)) {
                $bare[] = $file->getRelativePathname().': '.$box;
            }
        }
    }

    expect($bare)->toBe([]);
});

it('names the Overview\'s table of workspaces as a region that takes focus', function () {
    $html = view('filament.pages.workspaces-overview', ['rows' => []])->render();

    expect($html)->toContain('tabindex="0" role="region" aria-label="All workspaces"');
});
