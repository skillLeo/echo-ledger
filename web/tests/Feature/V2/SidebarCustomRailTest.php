<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Filament\Pages\Ask;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Support\NavFrame;
use App\Filament\Support\SettingsContext;
use App\Livewire\Shell\Sidebar;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Sidebar\SidebarLayout;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Process;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

/*
 * The person's own sidebar on the console's rail (sidebar_custom, docs/API.md "Customizing the sidebar", since 2.0.0-cg),
 * as in the apps: their order with Help among the items, the hidden ones in ⋯ More (which carries Activity's count),
 * names under icons or icons only, a dot on a place new to them; Customize mode from a right-click on the rail
 * (filament.v2.sidebar-custom, its decisions in resources/js/sidebar-core.cjs) saves once with Undo; Settings ›
 * Appearance › Sidebar changes it one step at a time. Off, the rail is as before.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->admin = $this->signInAsAdmin(['name' => 'Bilal Qureshi']);
    $this->isolatedStorage();
    foreach (['ui_v2.shell', 'ui_v2.library'] as $flag) {
        app(InterfaceFlags::class)->set($flag, false, 0, [], [$this->admin->id]);
    }
    $this->rail = function (?string $url = null): string {
        app('auth')->forgetGuards();
        SettingsContext::forget();
        $html = (string) $this->actingAs($this->admin->fresh(), 'web')->get($url ?? CaptureSessionResource::getUrl('index'))->assertOk()->getContent();

        return (string) preg_replace('~^.*?(<nav class="v2-rail".*?</nav>).*$~s', '$1', $html);
    };
});

/** The person's own sidebar on for [$user] (the admin's list). */
function sidebarRailOn(User $user): void
{
    app(InterfaceFlags::class)->set(InterfaceFlags::SIDEBAR_CUSTOM, false, 0, [], [$user->id]);
}

/** Keeps [$change] for [$user] as an app would send it. @param array<string, mixed> $change */
function sidebarRailKeep(User $user, array $change): void
{
    app(SidebarLayout::class)->update($user->fresh(), $user->current_workspace_id, $change);
}

/** The rail's items in the order drawn, as [key => hidden]. @return array<string, bool> */
function sidebarRailItems(string $rail): array
{
    preg_match_all('~<li data-sidebar-item="([a-z]+)"([^>]*)>~', $rail, $m, PREG_SET_ORDER);

    return collect($m)->mapWithKeys(fn (array $item): array => [$item[1] => (bool) preg_match('~\shidden(\s|$)~', $item[2])])->all();
}

it('leaves the rail as it was while the flag is off: Help at its foot, no Customize mode', function () {
    $rail = ($this->rail)();

    expect($rail)->not->toContain('data-sidebar-custom')->not->toContain('data-sidebar-item')
        ->and((string) preg_replace('~^.*?<div class="v2-rail-foot">~s', '', $rail))->toContain('data-module="help"')
        ->and(NavFrame::rail()['sidebar'])->toBeNull();
});

it('draws the sidebar as it comes with Help among the items, Settings and the account locked for Customize mode', function () {
    sidebarRailOn($this->admin);
    $rail = ($this->rail)();
    $foot = (string) preg_replace('~^.*?<div class="v2-rail-foot">~s', '', $rail);

    // The default order is the server's: with the Call Assistant's names (ca_names) Ask comes before the Assistant.
    $default = app(SidebarLayout::class)->payload($this->admin->fresh(), $this->admin->current_workspace_id)['default']['order'];
    expect(array_keys(sidebarRailItems($rail)))->toBe(array_values(array_intersect($default, ['library', 'projects', 'live', 'ask', 'activity', 'help'])))
        ->and(array_filter(sidebarRailItems($rail)))->toBe([])
        ->and($rail)->toContain('data-sidebar-custom')->toContain('data-sidebar-config')->toContain('data-sidebar-bar')->toContain('Customize sidebar…')
        ->not->toContain('data-sidebar-more')
        ->and($foot)->not->toContain('data-module="help"')->toContain('v2-sb-locked')->toContain('data-rail="settings"')
        ->and(substr_count($rail, 'class="v2-sb-lock"'))->toBe(3);
});

it('draws the person\'s order, keeps the hidden items in More with Activity\'s count, and their shortcuts', function () {
    sidebarRailOn($this->admin);
    sidebarRailKeep($this->admin, ['order' => ['record', 'ask', 'library', 'projects', 'live', 'coach', 'activity', 'help', 'settings', 'account'], 'hidden' => ['activity', 'help']]);
    $rail = ($this->rail)();

    expect(sidebarRailItems($rail))->toBe(['ask' => false, 'library' => false, 'projects' => false, 'live' => false, 'activity' => true, 'help' => true])
        ->and($rail)->toContain('data-sidebar-more')->toContain('data-rail-more')->toContain('data-more-item="activity"')->toContain('data-more-item="help"')
        // A hidden place keeps its ⌘ number (the item is there, hidden).
        ->toMatch('~data-sidebar-item="activity"[^>]*hidden.*?data-rail-shortcut="5"~s');
});

it('shows the icons only when the person turned names off, and a dot on a place new to them until they open it', function () {
    sidebarRailOn($this->admin);
    $this->admin->forceFill(['sidebar' => json_encode(['names' => false, 'seen' => ['record', 'library', 'projects', 'live', 'coach', 'activity', 'help', 'settings', 'account']])])->save();

    $page = (string) $this->actingAs($this->admin->fresh(), 'web')->get(CaptureSessionResource::getUrl('index'))->assertOk()->getContent();
    $rail = (string) preg_replace('~^.*?(<nav class="v2-rail".*?</nav>).*$~s', '$1', $page);
    expect($page)->toContain('data-compact-rail')
        ->and($rail)->toMatch('~data-rail="ask".*?data-rail-new~s')->toContain(', new')
        ->and(substr_count($rail, 'data-rail-new'))->toBe(1);

    $version = (int) $this->admin->fresh()->sidebar_version;
    ($this->rail)(Ask::getUrl());
    expect(app(SidebarLayout::class)->payload($this->admin->fresh(), $this->admin->current_workspace_id)['new'])->toBe([])
        ->and((int) $this->admin->fresh()->sidebar_version)->toBe($version + 1)
        ->and(($this->rail)())->not->toContain('data-rail-new');
});

it('saves Customize mode\'s Done once, with Undo for the layout from before, and Reset after asking', function () {
    sidebarRailOn($this->admin);
    $layout = fn (): array => app(SidebarLayout::class)->payload($this->admin->fresh(), $this->admin->current_workspace_id);
    $before = $layout();

    $sidebar = $this->panelComponent(Sidebar::class)
        ->call('saveSidebar', ['record', 'ask', 'library', 'projects', 'live', 'coach', 'activity', 'help', 'settings', 'account'], ['help'])
        ->assertDispatched('el-sidebar-saved')->assertNotified('Sidebar saved');
    expect($layout()['order'][1])->toBe('ask')->and($layout()['hidden'])->toBe(['help'])->and($layout()['version'])->toBe($before['version'] + 1);

    $sidebar->dispatch('el-sidebar-undo', order: $before['order'], hidden: $before['hidden']);
    expect($layout()['order'])->toBe($before['order'])->and($layout()['hidden'])->toBe([])->and($layout()['version'])->toBe($before['version'] + 2);

    sidebarRailKeep($this->admin, ['hidden' => ['activity'], 'names' => false]);
    $this->panelComponent(Sidebar::class)->callAction('resetSidebar')->assertDispatched('el-sidebar-saved');
    expect($layout()['is_default'])->toBeTrue()->and($layout()['hidden'])->toBe([]);
});

it('saves nothing the server would refuse, and nothing at all while the flag is off', function () {
    $layout = fn (): array => app(SidebarLayout::class)->payload($this->admin->fresh(), $this->admin->current_workspace_id);
    $this->panelComponent(Sidebar::class)->call('saveSidebar', ['record', 'ask'], [])->assertNotDispatched('el-sidebar-saved');
    expect($layout()['version'])->toBe(0);

    sidebarRailOn($this->admin);
    $this->panelComponent(Sidebar::class)->call('saveSidebar', [str_repeat('x', 60)], [])->assertNotified("Couldn't save the sidebar. Try again.");
    expect($layout()['version'])->toBe(0);
});

it('changes the sidebar from Settings › Appearance › Sidebar one step at a time, and the rail follows', function () {
    $appearance = fn () => $this->get(EditProfile::settingsUrl('appearance'))->assertOk();
    $appearance()->assertDontSee('data-sidebar-list', false)->assertSee('setting-appearance.compact_rail', false);

    sidebarRailOn($this->admin);
    $appearance()->assertSee('data-sidebar-list', false)->assertSee('Show names under icons')->assertSee('Reset sidebar to default')
        ->assertDontSee('setting-appearance.compact_rail', false);
    $layout = fn (): array => app(SidebarLayout::class)->payload($this->admin->fresh(), $this->admin->current_workspace_id);
    $page = fn () => $this->panelComponent(EditProfile::class, ['subpage' => 'appearance']);

    $page()->call('sidebarMove', 'ask', -1)->assertDispatched('el-sidebar-changed');
    // Coach isn't drawn on the console: it keeps its slot, as in the apps. Ask goes above the Assistant, or above
    // Projects in the order with the Call Assistant's names (Ask already before the Assistant there).
    $named = $layout()['default']['order'] === SidebarLayout::NAMED_IDS;
    expect(array_slice($layout()['order'], 1, 5))->toBe($named ? ['library', 'ask', 'coach', 'projects', 'live'] : ['library', 'projects', 'ask', 'coach', 'live']);
    $page()->call('sidebarShow', 'activity', false);
    expect($layout()['hidden'])->toBe(['activity']);
    $page()->call('sidebarShow', 'activity', true);
    expect($layout()['hidden'])->toBe([]);
    $page()->call('sidebarNames', false);
    expect($layout()['names'])->toBeFalse();
    // Dragged by its handle: the whole list of what the console draws, in its new order.
    $page()->call('sidebarOrder', ['help', 'library', 'projects', 'ask', 'live', 'activity']);
    expect(array_slice($layout()['order'], 0, 3))->toBe(['record', 'help', 'library'])
        ->and(array_values(array_diff($layout()['order'], ['record', 'coach', 'settings', 'account'])))->toBe(['help', 'library', 'projects', 'ask', 'live', 'activity']);
    // A list that isn't the console's items is ignored.
    $page()->call('sidebarOrder', ['help', 'library']);
    expect($layout()['order'][1])->toBe('help');

    $page()->callAction('resetSidebar');
    expect($layout()['is_default'])->toBeTrue();
    $this->panelComponent(Sidebar::class)->dispatch('el-sidebar-changed')->assertOk();
});

it('decides Customize mode in Node too (resources/js/sidebar-core.cjs)', function () {
    $result = Process::path(base_path())->timeout(120)->run(['node', '--test', 'tests/js/sidebar-core.test.mjs']);

    expect($result->successful())->toBeTrue($result->output().$result->errorOutput());
})->skip(fn (): bool => trim((string) shell_exec('command -v node')) === '', 'Node is not installed here');
