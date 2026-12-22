<?php

declare(strict_types=1);

/*
 * RD-0 in the new console: every secondary button has one look, a hairline in the buttons' line colour and no fill
 * (Filament's grey and outlined buttons, the v2 buttons, the transcript player's buttons and the recording's action
 * chips), a hover with the subtle surface, and the keyboard focus drawn as the 2 px accent outline. The one teal
 * primary per place and the red destructive buttons keep their own look.
 */

function secondaryCss(): string
{
    return (string) file_get_contents(resource_path('css/v2/console.css'));
}

it('draws Filament\'s grey and outlined buttons as a hairline without a fill', function () {
    expect(secondaryCss())->toContain(".fi-body .fi-btn.fi-color-gray:not(.fi-outlined),\n.fi-body .fi-btn:not(.fi-outlined):not(.fi-color),\n"
        .".fi-body .fi-btn.fi-outlined.fi-color-gray,\n.fi-body .fi-btn.fi-outlined:not(.fi-color) {\n"
        ."    /* Filament draws their edge as a 1 px ring: it takes the line colour, and the outlined kind loses its drop shadow. */\n"
        ."    --tw-ring-color: var(--el-role-border-default);\n    --tw-shadow: 0 0 transparent;\n    background-color: transparent;\n    color: var(--el-role-text-primary);\n}")
        ->toContain(".fi-body .fi-btn.fi-outlined:not(.fi-color):not(.fi-disabled):not([disabled]):hover {\n    background-color: var(--el-role-bg-subtle);\n}");
});

it('draws the line on Filament\'s plain buttons too, whose ring the theme takes away', function () {
    // The Filament theme draws plain and grey buttons as filled pills without a ring (box-shadow: none), so without
    // the fill they would read as text: Invite link, Rename and Hand over on Workspace, Add photo on Settings.
    expect((string) file_get_contents(resource_path('css/filament/admin/theme.css')))->toContain(".fi-btn:not(.fi-outlined):not(.fi-color) {\n    background-color: var(--surface-2);\n    color: var(--text);\n    box-shadow: none;");
    expect(secondaryCss())->toContain(".fi-body .fi-btn.fi-color-gray:not(.fi-outlined),\n.fi-body .fi-btn:not(.fi-outlined):not(.fi-color) {\n"
        ."    outline: var(--el-border-hairline) solid var(--el-role-border-default);\n    outline-offset: 0;\n}")
        // The focus outline comes later, so it takes the hairline's place on a keyboard focus.
        ->and(strpos(secondaryCss(), ".fi-body .fi-btn:not(.fi-outlined):not(.fi-color) {\n    outline:"))->toBeLessThan(strpos(secondaryCss(), ".fi-body .fi-btn:not(.fi-color):focus-visible,"));
});

it('gives the v2 buttons, the player\'s buttons and the action chips the same line', function () {
    expect(secondaryCss())->toContain(".v2-btn-secondary {\n    border-color: var(--el-role-border-default);\n    background-color: transparent;\n")
        ->toContain("html .fi-body .el-player .el-btn:not(.el-btn-text) {\n    border: var(--el-border-hairline) solid var(--el-btn-border);\n    background: transparent;\n}")
        ->toContain("    --el-btn-border: var(--el-role-border-default);\n")
        ->toContain(".fi-body .el-chip:not(.el-on):not([aria-pressed='true']) {\n    border-color: var(--el-role-border-default);\n}");
});

it('keeps a visible keyboard focus on the buttons whose ring the hairline replaced', function () {
    expect(secondaryCss())->toContain(".fi-body .fi-btn.fi-color-gray:focus-visible,\n.fi-body .fi-btn:not(.fi-color):focus-visible,\n"
        ."html .fi-body .el-player .el-btn:not(.el-btn-text):focus-visible {\n    outline: var(--el-focus-width) solid var(--el-role-accent-focus);\n    outline-offset: var(--el-focus-offset);\n}");
});

it('leaves the primary and the destructive buttons as they are', function () {
    expect(secondaryCss())->toContain(".fi-btn.fi-outlined.fi-color-danger {\n    border-color: var(--el-role-danger-default);\n    color: var(--el-role-danger-default);\n}")
        ->not->toContain('.fi-body .fi-btn.fi-color-primary {');
});
