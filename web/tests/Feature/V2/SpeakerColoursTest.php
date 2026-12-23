<?php

declare(strict_types=1);

/*
 * The speakers take the speaker roles of tokens/ (speaker.me, speaker.them), as in the apps: you in blue, the other
 * side in green, each contrast-tested there in both themes. Until those roles are in resources/css/tokens.css the new
 * console keeps the colours it had (you in the accent, the other side in the text colour); the classic theme names the
 * roles' own values. What only borrowed a speaker's colour keeps its own: the player's text buttons the accent, an
 * information line of a file the text colour.
 */

function speakerCss(string $file): string
{
    return (string) file_get_contents(resource_path($file));
}

it('points the new console\'s speakers at the speaker roles', function () {
    expect(speakerCss('css/v2/values.css'))
        ->toContain("    --me: var(--el-role-speaker-me, var(--el-role-accent-text));\n    --client: var(--el-role-speaker-them, var(--el-role-text-primary));\n")
        ->and(speakerCss('css/v2/console.css'))
        ->toContain("    --el-me: var(--me);\n    --el-client: var(--client);\n")
        ->not->toContain('--el-me: var(--el-role-accent-text);');
});

it('gives the classic theme the speaker roles\' values in both themes', function () {
    $theme = speakerCss('css/filament/admin/theme.css');

    expect($theme)->toContain("    --me: var(--el-role-speaker-me, #2b63c6);\n    --client: var(--el-role-speaker-them, #00715d);\n")
        ->toContain("    --me: var(--el-role-speaker-me, #9cc0ff);\n    --client: var(--el-role-speaker-them, #0bd8b6);\n")
        ->not->toContain('--me: #0f6e6a;')
        ->not->toContain('--me: #3fb8af;');
});

it('keeps the accent on the player\'s text buttons and the text colour on a file\'s information line', function () {
    expect(speakerCss('css/v2/console.css'))->toContain("html .fi-body .el-player .el-btn-text {\n    color: var(--el-role-accent-text);\n}")
        ->and(speakerCss('css/filament/admin/theme.css'))->toContain(".el-file-status.el-tone-info {\n    color: var(--text);\n}");
});
