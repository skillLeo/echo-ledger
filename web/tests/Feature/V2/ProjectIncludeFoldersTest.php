<?php

declare(strict_types=1);

use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Support\SettingsContext;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * A project's Recordings with "Include its folders" (the apps' RecordingsTab, bugs/PARITY.md section 2): its
 * subfolders' recordings at every level, each row's line naming its folder, in the new Library; in the parity world
 * (tests/Feature/V2/Support/parity_world.php).
 */

require_once __DIR__.'/Support/parity_world.php';

beforeEach(function () {
    [$this->owner] = webParityWorld();
    $this->project = Client::query()->where('user_id', $this->owner->id)->where('name', 'Qureshi Textiles')->firstOrFail();
    $this->samples = tap(Fx::client($this->owner, 'March samples'), fn (Client $c) => $c->forceFill(['parent_id' => $this->project->id])->save());
    $this->courier = tap(Fx::client($this->owner, 'Courier'), fn (Client $c) => $c->forceFill(['parent_id' => $this->samples->id])->save());
    foreach ([[$this->samples, 'Swatch colours'], [$this->courier, 'Pickup on Friday']] as $i => [$folder, $title]) {
        Fx::session($this->owner, null, ['title' => $title, 'client_id' => $folder->id, 'started_at' => Carbon::parse('2026-11-17 10:00')->addMinutes($i)]);
    }
});

/** The project's Recordings tab as the person gets it, in the new design or classic. */
function foldersTab(object $test, Client $project, bool $v2 = true): Testable
{
    webParityDesign($v2);
    app('auth')->forgetGuards();
    SettingsContext::forget();
    $test->actingAs($test->owner->fresh(), 'web');

    return Livewire::test(ViewClient::class, ['record' => $project->id])->call('setTab', 'recordings');
}

/** The rows' titles and meta lines, in order. */
function foldersRows(string $html): array
{
    // The Library's own rows (the new design's v2-, classic's el-), each title then its line.
    preg_match_all('~<span class="(?:el|v2)-row-title"[^>]*>(.*?)</span>.*?<span class="(?:el|v2)-row-meta"[^>]*>(.*?)</span>~s', $html, $m, PREG_SET_ORDER);

    return array_map(fn (array $row): string => html_entity_decode($row[1]).' | '.html_entity_decode($row[2]), $m);
}

it('adds the subfolders\' recordings at every level when Include its folders is on, each naming its folder', function () {
    $tab = foldersTab($this, $this->project);
    $off = $tab->html();
    expect($off)->toContain('data-include-folders')->toContain('Include its folders')->toContain('wire:model.live="withFolders"')
        ->and(foldersRows($off))->each->not->toMatch('~^(Swatch colours|Pickup on Friday) \|~');

    $rows = foldersRows($tab->set('withFolders', true)->html());
    expect(collect($rows)->first(fn (string $r): bool => str_starts_with($r, 'Pickup on Friday')))->toStartWith('Pickup on Friday | ')->toEndWith(' · Courier')
        ->and(collect($rows)->first(fn (string $r): bool => str_starts_with($r, 'Swatch colours')))->toStartWith('Swatch colours | ')->toEndWith(' · March samples')
        // The project's own recordings name the project.
        ->and(collect($rows)->first(fn (string $r): bool => str_starts_with($r, 'Payment terms')))->toEndWith(' · Qureshi Textiles');

    // From the subfolder, only what is below it.
    $below = foldersRows(foldersTab($this, $this->samples)->set('withFolders', true)->html());
    expect(array_map(fn (string $r): string => explode(' | ', $r)[0], $below))->toBe(['Pickup on Friday', 'Swatch colours']);
});

it('shows no toggle for a project without subfolders, or in classic, where the tab stays as it was', function () {
    expect(foldersTab($this, $this->courier)->html())->not->toContain('data-include-folders');

    $classic = foldersTab($this, $this->project, false)->set('withFolders', true)->html();
    expect($classic)->not->toContain('data-include-folders')->not->toContain('Swatch colours')->not->toContain('Pickup on Friday');
});

it('never brings in another person\'s recordings', function () {
    $mate = User::query()->where('email', 'sana@qureshi-textiles.example')->firstOrFail();
    Fx::session($mate, null, ['title' => 'Sana call', 'workspace_id' => $this->owner->current_workspace_id, 'client_id' => $this->samples->id]);
    expect(foldersTab($this, $this->project)->set('withFolders', true)->html())->not->toContain('Sana call');
    expect(CaptureSession::query()->withoutGlobalScopes()->where('title', 'Sana call')->exists())->toBeTrue();
});

it('says Include its folders in Urdu', function () {
    expect(__('Include its folders', [], 'ur'))->not->toBe('Include its folders');
});

it('lets a recording\'s title take its own direction, so in Urdu an English title keeps its first words and ends in "…"', function () {
    // The Library's own rows, in the new design and classic.
    expect(foldersTab($this, $this->project)->html())->toContain('<span class="v2-row-title" dir="auto">')
        ->and(foldersTab($this, $this->project, false)->html())->toContain('<span class="el-row-title" dir="auto">');
    $css = (string) preg_replace('/\s+/', ' ', (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(resource_path('css/filament/admin/theme.css'))));
    expect($css)->toContain("html[dir='rtl'] .el-row-title[dir='auto'] { text-align: right; }");
});
