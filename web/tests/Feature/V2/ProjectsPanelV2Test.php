<?php

declare(strict_types=1);

use App\Enums\SourceApp;
use App\Filament\Support\ProjectsPanelV2;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\Shell;
use App\Livewire\Shell\Sidebar;
use App\Models\CaptureSession;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The redesigned Projects panel (projects_v2, PROJECTS_REDESIGN.md 1; the desktop's ProjectsSidebar) on the web console:
 * All projects, Pinned, Projects with Sort projects and Archived; each project row is its mark, its name, a chevron
 * that shows its folders and its 5 newest recordings with "View all", and its menu's chevron. The panel's keys, search
 * and kept open rows are decided in Node (tests/js/projects-panel-core.test.mjs).
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-24 15:00:00', 'UTC'));
    Fx::fakeRecordingsDisk();
    $this->owner = Fx::user(['name' => 'Bilal Qureshi']);
    $this->device = Fx::device($this->owner, ['name' => 'Galaxy S25']);
    $this->acme = Fx::client($this->owner, 'Acme Holdings');
    $this->beta = Fx::client($this->owner, 'Beta');
    $this->beta->forceFill(['pinned' => true])->save();
    $this->quiet = Fx::client($this->owner, 'Quiet');
    $this->old = Fx::client($this->owner, 'Old work');
    $this->old->forceFill(['archived_at' => now()->subDay()])->save();
    $this->folder = Fx::client($this->owner, 'Invoices');
    $this->folder->forceFill(['parent_id' => $this->acme->id])->save();
    // Acme: seven calls, the newest an hour ago; Quiet: one, a week and a half ago.
    foreach (range(1, 7) as $n) {
        Fx::session($this->owner, $this->device, ['title' => "Acme call {$n}", 'source_app' => SourceApp::WhatsApp, 'client_id' => $this->acme->id, 'started_at' => now()->subHours($n)]);
    }
    Fx::session($this->owner, $this->device, ['title' => 'Quiet note', 'source_app' => SourceApp::VoiceNote, 'client_id' => $this->quiet->id, 'started_at' => now()->subDays(10)]);
    Filament::setCurrentPanel('app');
    foreach ([...InterfaceFlags::UI_V2, InterfaceFlags::PROJECTS_V2] as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->page = function (string $url): string {
        app('auth')->forgetGuards();
        SettingsContext::forget();

        return (string) $this->actingAs($this->owner->fresh(), 'web')->get($url)->assertOk()->getContent();
    };
});

/** The Projects panel's part of a page. */
function projectsPanelOf(string $html): string
{
    return preg_match('~<div class="v2-pv2".*?(?=<div class="v2-panel-edge")~s', $html, $m) === 1 ? $m[0] : '';
}

/** The names of a section's projects, in order. */
function projectsSection(string $panel, string $key): array
{
    if (preg_match('~data-projects-section="'.$key.'".*?</section>~s', $panel, $m) !== 1) {
        return [];
    }
    preg_match_all('~<li class="v2-pv2-item" style="--el-tree-depth: 0"[^>]*>.*?<span class="v2-pv2-name" dir="auto">(.*?)</span>~s', $m[0], $names);

    return array_map(fn (string $n): string => html_entity_decode($n), $names[1]);
}

it('draws All projects, Pinned, Projects and Archived, with the head\'s search and New project', function () {
    $html = ($this->page)('/app/clients');
    $panel = projectsPanelOf($html);

    expect($panel)->toContain('data-projects-v2')->toContain('data-projects-all')->toMatch('~v2-pv2-all is-on"\s+aria-current="page"~')
        // The old panel's views are gone with the flag.
        ->not->toContain('data-projects-view=')
        ->and(projectsSection($panel, 'pinned'))->toBe(['Beta'])
        ->and(projectsSection($panel, 'projects'))->toBe(['Acme Holdings', 'Quiet'])
        ->and(projectsSection($panel, 'archived'))->toBe(['Old work'])
        ->and($html)->toContain('data-projects-find')->toContain('<button type="button" class="v2-icon-btn v2-panel-tool" wire:click="mountAction(\'newProject\')" x-on:el-new-project.window="$wire.mountAction(\'newProject\')" aria-label="New project"');
});

it('gives each project its mark, its menu\'s chevron and the project\'s right-click menu', function () {
    $panel = projectsPanelOf(($this->page)('/app/clients'));

    expect($panel)->toContain('data-v2-object="project" data-v2-object-id="'.$this->acme->id.'"')
        ->toContain('class="v2-project-icon v2-project-icon--sm v2-project-icon--blue" aria-hidden="true" data-project-color="indigo"><span class="v2-project-icon-letters" dir="auto">AH</span>')
        ->toContain('data-projects-more="'.$this->acme->id.'"')->toContain('aria-label="More for Acme Holdings"')
        ->toContain('openObjectFromButton($el, $event)')
        // A recording let go on a project moves there; an archived one takes none.
        ->toContain('data-el-drop="project:'.$this->acme->id.'"')->not->toContain('data-el-drop="project:'.$this->old->id.'"');
});

it('draws a project in the colour and with the initials it keeps, as the server answers them', function () {
    // Picked in an app or the dialog (2.0.0-cd), and its own initials (avatar): no longer the ones its name gives.
    $this->acme->forceFill(['color_token' => 'green', 'avatar' => 'AX'])->save();
    $this->quiet->forceFill(['color_token' => 'cyan'])->save();
    $panel = projectsPanelOf(($this->page)('/app/clients'));

    expect($panel)->toContain('v2-project-icon--sm v2-project-icon--green" aria-hidden="true" data-project-color="green"><span class="v2-project-icon-letters" dir="auto">AX</span>')
        // A colour the console has no look of its own for comes as its nearest, and keeps its own name.
        ->toContain('v2-project-icon--sm v2-project-icon--teal" aria-hidden="true" data-project-color="cyan"><span class="v2-project-icon-letters" dir="auto">QU</span>');
});

it('draws a project\'s icon in its mark, in the panel\'s search too, and its initials for one the console doesn\'t draw', function () {
    $this->acme->forceFill(['icon' => 'building-store', 'color_token' => 'green'])->save();
    $this->quiet->forceFill(['icon' => 'from-a-newer-app'])->save();
    $panel = projectsPanelOf(($this->page)('/app/clients'));

    expect($panel)->toMatch('~v2-project-icon--sm v2-project-icon--green" aria-hidden="true" data-project-color="green"><svg class="v2-icon" [^>]*data-icon="building-store">~')
        ->toContain('<span class="v2-project-icon-letters" dir="auto">QU</span>')->not->toContain('from-a-newer-app')
        // The search's rows carry the drawing, or nothing and draw the initials.
        ->toContain('x-html="match.mark"')->toContain('x-show="! match.mark"')
        ->and(substr_count($panel, 'data-icon=\\\\u0022building-store\\\\u0022'))->toBe(1);
});

it('shows a project\'s folder and its 5 newest recordings, the newest first, then View all', function () {
    $panel = projectsPanelOf(($this->page)('/app/clients'));
    preg_match('~data-projects-fold="'.$this->acme->id.'".*?(?=<li class="v2-pv2-item" style="--el-tree-depth: 0")~s', $panel, $acme);
    preg_match_all('~<span class="v2-pv2-rec-title" dir="auto">(.*?)</span>~', $acme[0], $titles);

    expect($titles[1])->toBe(['Acme call 1', 'Acme call 2', 'Acme call 3', 'Acme call 4', 'Acme call 5'])
        ->and($acme[0])->toContain('<span class="v2-pv2-name" dir="auto">Invoices</span>')->toContain('style="--el-tree-depth: 1"')
        ->toContain('data-projects-view-all="'.$this->acme->id.'">View all 7</a>')
        // Open or folded is this browser's (filament.v2.projects-panel-script): folded until opened.
        ->toContain('x-show="isOpen(')
        // Today's show the time (the clock in the person's choice).
        ->toContain('<bdi>2:00 PM</bdi>')
        ->and($panel)->toContain('aria-label="Show Acme Holdings&#039;s recordings"');
    // A project with nothing in it has no chevron, only its room.
    expect($panel)->not->toContain('data-projects-fold="'.$this->beta->id.'"');
});

it('shows a short day in the last week and the date before it', function () {
    $now = Carbon::parse('2026-12-24 15:00:00', 'UTC');

    expect(ProjectsPanelV2::shortWhen($now->copy()->subDays(2), $now))->toBe('Tue')
        ->and(ProjectsPanelV2::shortWhen($now->copy()->subDays(10), $now))->toBe('14 Dec')
        // A day of another year has its year; within the last week its name says enough, also over New Year.
        ->and(ProjectsPanelV2::shortWhen($now, $now->copy()->addDays(27)))->toBe('24 Dec 2026')
        ->and(ProjectsPanelV2::shortWhen($now->copy()->subYear(), $now))->toBe('24 Dec 2025')
        ->and(ProjectsPanelV2::shortWhen(Carbon::parse('2026-12-30 15:00:00', 'UTC'), Carbon::parse('2027-01-02 15:00:00', 'UTC')))->toBe('Wed')
        ->and(ProjectsPanelV2::shortWhen($now->copy()->subHours(1), $now))->toBe('2:00 PM');
});

it('lists only the person\'s own recordings that are not in Trash, in one query', function () {
    $other = Fx::user();
    $otherDevice = Fx::device($other);
    // Another person's recording with the same project id never shows; nor one in Trash.
    $foreign = Fx::session($other, $otherDevice, ['title' => 'Someone else\'s call', 'client_id' => $this->quiet->id, 'started_at' => now()]);
    CaptureSession::query()->where('title', 'Acme call 1')->firstOrFail()->delete();
    DB::enableQueryLog();
    $panel = projectsPanelOf(($this->page)('/app/clients'));
    $ranked = array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'ROW_NUMBER() OVER'));
    DB::disableQueryLog();

    expect($panel)->not->toContain('Someone else')->not->toContain('Acme call 1<')->toContain('Acme call 6')
        ->and($ranked)->toHaveCount(1);
    expect($foreign->exists)->toBeTrue();
});

it('sorts the projects by name, or Recent, the newest recording first, kept for the person', function () {
    $panel = projectsPanelOf(($this->page)('/app/clients'));
    expect(projectsSection($panel, 'projects'))->toBe(['Acme Holdings', 'Quiet'])
        ->and($panel)->toContain('aria-label="Sort projects: Name"');

    // Quiet gets the newest recording: Recent puts it first.
    Fx::session($this->owner, $this->device, ['title' => 'Quiet today', 'client_id' => $this->quiet->id, 'started_at' => now()->subMinutes(5)]);
    $this->actingAs($this->owner->fresh(), 'web');
    Livewire::test(Sidebar::class)->call('sortProjects', 'recent')->assertOk();
    expect(Shell::preferences($this->owner->fresh())['projects_sort'])->toBe('recent');
    $panel = projectsPanelOf(($this->page)('/app/clients'));
    expect(projectsSection($panel, 'projects'))->toBe(['Quiet', 'Acme Holdings'])->and($panel)->toContain('aria-label="Sort projects: Recent"');

    // Anything else is refused, and the choice stays.
    Livewire::test(Sidebar::class)->call('sortProjects', 'size');
    expect(Shell::preferences($this->owner->fresh())['projects_sort'])->toBe('recent');
});

it('marks the project whose page is open, and the recording open from it', function () {
    $panel = projectsPanelOf(($this->page)('/app/clients/'.$this->acme->id));
    expect($panel)->toMatch('~<div class="v2-pv2-row is-on" data-v2-object="project" data-v2-object-id="'.$this->acme->id.'"~')
        ->toMatch('~<a href="[^"]*" class="v2-pv2-main"\s+aria-current="page"\s+data-project="'.$this->acme->id.'"~');

    $call = CaptureSession::query()->where('title', 'Acme call 2')->firstOrFail();
    $panel = projectsPanelOf(($this->page)('/app/sessions/'.$call->id));
    expect($panel)->toMatch('~class="v2-pv2-rec-hit"\s+aria-current="page"\s+data-recording="'.$call->id.'"~');
});

it('keeps today\'s panel without the flag, and in Urdu says it in Urdu', function () {
    app(InterfaceFlags::class)->set(InterfaceFlags::PROJECTS_V2, false, 0, [], [], 'off');
    $html = ($this->page)('/app/clients');
    expect($html)->toContain('data-projects-view="all"')->not->toContain('data-projects-v2')->not->toContain('data-projects-find');

    app(InterfaceFlags::class)->set(InterfaceFlags::PROJECTS_V2, true, 0, [], [], 'everyone');
    $this->owner->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    $panel = projectsPanelOf(($this->page)('/app/clients'));
    // The names and numbers in a sentence are isolated (U+2068 … U+2069), so a Latin name keeps its place in Urdu.
    expect($panel)->toContain('تمام پروجیکٹس')->toContain("تمام \u{2068}7\u{2069} دیکھیں")->toContain("\u{2068}Acme Holdings\u{2069} کی ریکارڈنگز دکھائیں");
});
