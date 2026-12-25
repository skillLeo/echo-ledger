<?php

declare(strict_types=1);

/*
 * The console's own menus (filament.v2.context-menu-script): an item's words keep their own direction (dir="auto", so
 * an English label name reads left to right in an Urdu menu), but sit at the menu's start edge, on the right in Urdu.
 * While their box filled the item, they took their own alignment, and Clients, Done and Follow up sat on the left of
 * the Urdu Labels › menu. Measured in a browser too (designs, row menu pictures).
 */

it('puts an item\'s words at the menu\'s start edge whatever their own direction', function () {
    $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(resource_path('css/v2/console.css')));
    preg_match('~(?:^|\})\s*\.v2-ctx-label\s*\{([^}]*)\}~', $css, $rule);

    preg_match('~(?:^|\})\s*\.v2-ctx-more\s*\{([^}]*)\}~', $css, $more);

    expect($rule[1] ?? '')->toContain('flex: 0 1 auto;')->not->toContain('flex: 1;')->not->toContain('margin-inline')
        ->and($more[1] ?? '')->toContain('margin-inline-start: auto;')
        ->and((string) file_get_contents(resource_path('views/filament/v2/context-menu-script.blade.php')))->toContain("words.dir = 'auto';");
});
