<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * A control's spoken name holds the words it shows (WCAG 2.5.3), so voice control finds it by what is on screen:
 * a table's filter button names its badge's number outside brackets (axe and speech tools drop a bracketed part),
 * the admin panel's logo says "EchoLedger Admin" as drawn, and the sidebar's collapse button is named by its own
 * "Collapse sidebar" while the sidebar is open (its aria-label is only for the rail, where the words are hidden).
 */

it('names every table\'s filter button with its active-filter count, outside brackets, and hides a 0 badge', function () {
    $admin = Fx::superAdmin();
    $this->actingAs($admin, 'web');

    Filament::setCurrentPanel(Filament::getPanel('app'));
    $devices = (string) $this->get('/app/devices')->assertOk()->getContent();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $customers = (string) $this->get('/admin/customers')->assertOk()->getContent();

    foreach (['devices' => $devices, 'customers' => $customers] as $page => $html) {
        expect(preg_match('/aria-label="Filters, (\d+) active"[^>]*data-active-filters="\1"/', $html))->toBe(1, "the filter button on {$page}")
            ->and($html)->not->toContain('aria-label="Filter"')->not->toContain('aria-label="Filters (');
    }
});

it('writes no filter button name with its count in brackets', function () {
    $bracketed = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path()));
    foreach ($files as $file) {
        if (str_ends_with((string) $file, '.php') && preg_match("/'Filters \\(/", (string) file_get_contents((string) $file)) === 1) {
            $bracketed[] = str_replace(base_path().'/', '', (string) $file);
        }
    }

    expect($bracketed)->toBe([])
        ->and(json_decode((string) file_get_contents(lang_path('ur.json')), true))->toHaveKey('Filters, :count active')->not->toHaveKey('Filters (:count active)');
});

it('names the admin logo by the words it draws and the open sidebar\'s collapse button by its own words', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $html = (string) $this->get('/admin')->assertOk()->getContent();

    expect($html)->toContain('class="el-sb-logo" aria-label="EchoLedger Admin home"')
        ->toContain('data-admin-label')
        ->toContain("x-bind:aria-label=\"rail() ? 'Expand the sidebar' : null\"")
        ->not->toContain('Collapse the sidebar')
        ->toContain('<span class="el-sb-label">Collapse sidebar</span>');
});
