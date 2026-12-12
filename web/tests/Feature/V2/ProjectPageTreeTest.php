<?php

declare(strict_types=1);

use App\Filament\Support\SettingsContext;

/*
 * FIX-09 (W-244, lead decision): in the new frame a project's page does not repeat the projects tree beside the
 * Projects panel, which is that tree (docs/PLAN_NAV_3_LEVELS.md: never the same thing at two levels); the page shows the
 * project alone. Classic keeps its column of projects.
 */

require_once __DIR__.'/Support/parity_world.php';

beforeEach(function () {
    [$this->owner, $this->pages] = webParityWorld();
});

function projectTreePage(object $test, bool $v2): string
{
    webParityDesign($v2);
    app('auth')->forgetGuards();
    SettingsContext::forget();

    return (string) $test->actingAs($test->owner->fresh(), 'web')->get($test->pages['project-overview'])->assertOk()->getContent();
}

it('shows a project without a second projects tree in the new frame, and with its column in classic', function () {
    $v2 = projectTreePage($this, true);
    expect($v2)->not->toContain('<aside class="el-col"')->not->toContain('el-with-col')
        // The panel's own list of projects is still there.
        ->toContain('data-projects-view=');

    $classic = projectTreePage($this, false);
    expect($classic)->toContain('<aside class="el-col"')->toContain('el-with-col el-project-with-col');
});
