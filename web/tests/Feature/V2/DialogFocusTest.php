<?php

declare(strict_types=1);

/*
 * The console's own dialogs (Help & shortcuts, the Moments viewer, the transcript's and a project's screen viewers)
 * behave as Filament's: while one is open the focus stays in it and the page behind does not scroll, and closing it
 * puts the focus back where it was (Alpine's x-trap with noscroll; the trap returns the focus when it is released).
 * In the new console their scrim and layer come from the tokens, over the panels and the player.
 */

function dialogView(string $view): string
{
    return (string) file_get_contents(resource_path('views/filament/'.$view));
}

it('keeps the focus in each of the console\'s own dialogs and stops the page behind from scrolling', function (string $view, string $dialog) {
    expect(dialogView($view))->toContain($dialog);
})->with([
    'Help & shortcuts' => ['shell/help.blade.php', '<div class="el-help" role="dialog" aria-modal="true" aria-labelledby="el-help-title" x-trap.noscroll="open">'],
    'Moments viewer' => ['v2/recording-moments.blade.php', '<div class="v2-viewer" role="dialog" aria-modal="true" x-bind:aria-label="items[open].label" x-trap.noscroll="open !== null"'],
    'transcript screen viewer' => ['infolists/transcript-player.blade.php', '<div class="el-shot" x-show="shot !== null" x-cloak role="dialog" aria-modal="true" aria-label="{{ __(\'Screen\') }}" x-trap.noscroll="shot !== null"'],
    'project screen viewer' => ['clients/tab-screens.blade.php', 'role="dialog" aria-modal="true" aria-label="{{ __(\'Screen\') }}" x-trap.noscroll="shot !== null"'],
]);

it('lets no console dialog opt out of returning the focus or move it on its own', function () {
    foreach (['shell/help.blade.php', 'v2/recording-moments.blade.php', 'infolists/transcript-player.blade.php', 'clients/tab-screens.blade.php'] as $view) {
        expect(dialogView($view))->not->toContain('x-trap.noscroll.noreturn')->not->toContain('x-trap.noreturn');
    }
    // The trap puts the focus on the dialog's first control (Close), so the old hand-made focus is gone.
    expect(dialogView('shell/help.blade.php'))->not->toContain("x-init=\"\$nextTick(() => \$el.querySelector('button')?.focus())\"");
});

it('draws the dialogs\' scrim and layer from the tokens in the new console', function () {
    $css = (string) file_get_contents(resource_path('css/v2/console.css'));
    expect($css)->toContain(".fi-body .el-help-backdrop,\n.fi-body .el-player .el-shot,\n.fi-body .el-screens-tab .el-shot {\n"
        ."    z-index: calc(var(--el-layer-overlay) + 10);\n    background-color: var(--el-role-scrim-default);\n}");
});
