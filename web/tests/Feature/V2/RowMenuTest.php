<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Models\SessionOpen;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Since 2.0.0-cf (row_menu_v2, ROW_MENU.md) on the web console's Library: the rows' state is drawn, not offered (the
 * pin beside the time, the title bold only while unread, at most 3 label dots after the title, then "+2"), no hover
 * pin or ⋯, and one arrow under the time opens the row's menu; the menus are placed by context-menu-core's position()
 * (tests/js/context-menu-core.test.mjs). Off, the rows are as before.
 */

function rowMenuConsole(bool $on): void
{
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    app(InterfaceFlags::class)->set(InterfaceFlags::ROW_MENU_V2, $on, 0, [], [], $on ? 'everyone' : 'off');
}

/** The Library row of recording [$id] in [$html], up to the next row. */
function rowMenuRow(string $html, string|int $id): string
{
    foreach (explode('<div class="v2-lib-row"', $html) as $part) {
        if (str_starts_with(ltrim($part), 'data-recording="'.$id.'"')) {
            return $part;
        }
    }

    return '';
}

beforeEach(function () {
    $this->owner = Fx::user();
    $device = Fx::device($this->owner);
    $this->pinned = Fx::session($this->owner, $device, ['title' => 'Rate for 12 mm rebar', 'pinned' => true]);
    $this->labelled = Fx::session($this->owner, $device, ['title' => 'Site visit']);
    foreach (['Clients', 'Urgent', 'Follow up', 'Done', 'Pending'] as $label) {
        $this->labelled->labels()->create(['label' => $label]);
    }
    $this->read = Fx::session($this->owner, $device, ['title' => 'Payment terms']);
    SessionOpen::query()->create(['capture_session_id' => $this->read->id, 'user_id' => $this->owner->id, 'opened_at' => now()]);
    Filament::setCurrentPanel('app');
    $this->actingAs($this->owner->fresh(), 'web');
});

it('gives each row one arrow under the time for its menu, and no hover pin or ⋯', function () {
    rowMenuConsole(true);
    $html = Livewire::test(ListCaptureSessions::class)->html();
    $row = rowMenuRow($html, $this->read->id);

    expect($html)->toContain('v2-library el-library is-row-menu')
        ->not->toContain('data-pin=')->not->toContain('data-row-menu')
        ->and($row)->toMatch('~<time [^>]*>[^<]*</time>\s*</span>\s*<span class="v2-row-when">\s*<span class="v2-row-length">[^<]*</span>~')
        ->toContain('aria-label="More for Payment terms"')->toContain('aria-haspopup="menu"')->toContain('data-row-more')
        ->toContain('window.elV2ContextMenu.openFromButton($el, $event)')
        ->and(substr_count($html, 'data-row-more'))->toBe(3);
});

it('draws the row\'s state: the pin beside the time, bold only while unread, three label dots and "+2"', function () {
    rowMenuConsole(true);
    $html = Livewire::test(ListCaptureSessions::class)->html();
    $pinned = rowMenuRow($html, $this->pinned->id);
    $labelled = rowMenuRow($html, $this->labelled->id);

    expect($pinned)->toMatch('~data-pinned-mark>.*?</span>\s*(<!--.*?-->\s*)*<time ~s')
        ->and(rowMenuRow($html, $this->read->id))->not->toContain('data-pinned-mark')->toContain('data-opened="1"')
        ->and($labelled)->toContain('data-opened="0"')
        // The dots follow the title on its line; the rest are counted, named for a screen reader and on hover.
        ->and(substr_count($labelled, 'data-label-dot='))->toBe(3)
        ->and($labelled)->toMatch('~v2-row-title[^>]*>Site visit</span>\s*(<!--.*?-->\s*)*<button type="button" class="v2-label-quick"~')
        ->toContain('aria-label="2 more labels: Pending, Urgent" title="Pending, Urgent" data-labels-more>+2</span>');
});

it('places its menus with the one placement while on, and leaves the rows as they were while off', function () {
    rowMenuConsole(true);
    expect(view('filament.v2.context-menu-script')->render())->toContain('const rowMenu = true;');

    rowMenuConsole(false);
    $html = Livewire::test(ListCaptureSessions::class)->html();
    expect(view('filament.v2.context-menu-script')->render())->toContain('const rowMenu = false;')
        ->and($html)->not->toContain('is-row-menu')->not->toContain('data-row-more')
        ->toContain('data-pin="'.$this->pinned->id.'"')->toContain('data-row-menu')
        ->and(substr_count(rowMenuRow($html, $this->labelled->id), 'data-label-dot='))->toBe(3)
        ->and(rowMenuRow($html, $this->labelled->id))->not->toContain('data-labels-more');
});

it('says the hidden labels in Urdu too', function () {
    app()->setLocale('ur');
    expect(__(':count more labels: :names', ['count' => 2, 'names' => 'Pending, Urgent']))->toContain('مزید لیبل');
});

it('runs the row to its end while on, so a right-click at its end opens its menu too', function () {
    // The old ⋯ column keeps only the hidden Delete, which the keys mount by name; left in place it was 36 px of the
    // row where a right-click opened the browser's menu.
    $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(resource_path('css/v2/console.css')));

    expect($css)->toMatch('~\.v2-library\.is-row-menu \.fi-ta-record \.fi-ta-actions\s*\{\s*display:\s*none;\s*\}~');
});

it('keeps the hidden select box from taking a click at the row\'s start edge while on, as before while off (BW-78)', function () {
    // While on, selecting starts from the menu's Select: the box, kept at opacity 0, took the click at the row's start
    // edge (the row was chosen, not opened) and a right-click there (the browser's menu, not the row's).
    $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(resource_path('css/v2/console.css')));
    $rule = '~\.v2-library\.is-row-menu \.fi-ta-ctn:not\(:has\(\.fi-ta-record-checkbox:checked\)\) \.fi-ta-record > \.fi-ta-record-checkbox:not\(:focus-visible\)\s*\{\s*pointer-events:\s*none;\s*\}~';

    expect($css)->toMatch($rule);
    // Off, and once a row is chosen, the box takes clicks as before: no other rule turns them off.
    preg_match_all('~([^{}]+)\{[^}]*pointer-events:\s*none[^}]*\}~', $css, $m);
    $boxes = array_values(array_filter(array_map('trim', $m[1]), fn (string $s): bool => str_contains($s, 'fi-ta-record-checkbox')));
    // The Library carries is-row-menu only while on (above).
    expect($boxes)->toHaveCount(1)->and($boxes[0])->toStartWith('.v2-library.is-row-menu');
});

it('lists the rows\' one menu while on: Select and For AI, with screens › the browser\'s, Remove important in Urdu too', function () {
    rowMenuConsole(true);
    app()->setLocale('ur');
    $data = Livewire::test(ListCaptureSessions::class)->instance()->menuData();

    expect($data['rowMenu'] ?? null)->toBeTrue()
        ->and($data['runnable'])->toContain('recording.select')->toContain('recording.exportForAi')
        ->and(array_column($data['actions'], 'id'))->toContain('recording.select')->toContain('recording.exportForAi')
        ->and(array_column($data['aiFormats'], 'value'))->toBe(['zip', 'pdf'])
        ->and($data['aiExport'])->toEndWith('/admin-export/sessions/__session__/ai/__format__')
        ->and($data['say']['Remove important'] ?? null)->toBe('اہم سے ہٹائیں')
        ->and($data['say']['Select'] ?? null)->toBe('منتخب کریں');

    rowMenuConsole(false);
    $off = Livewire::test(ListCaptureSessions::class)->instance()->menuData();
    expect($off)->not->toHaveKey('rowMenu')->not->toHaveKey('aiExport')
        ->and($off['runnable'])->toBe(ListCaptureSessions::MENU_ACTIONS);
});

it('marks or removes important as the pick says, so a mix is never toggled the wrong way', function () {
    rowMenuConsole(true);
    $this->pinned->forceFill(['important' => true])->save();
    $ids = [$this->pinned->id, $this->read->id];
    $page = Livewire::test(ListCaptureSessions::class);

    $page->call('menuAction', 'recording.important', $ids, 'on');
    expect($this->pinned->fresh()->important)->toBeTrue()->and($this->read->fresh()->important)->toBeTrue();

    $this->read->forceFill(['important' => false])->save();
    $page->call('menuAction', 'recording.important', $ids, 'off');
    expect($this->pinned->fresh()->important)->toBeFalse()->and($this->read->fresh()->important)->toBeFalse();

    // Without a word it is the old toggle: on for all unless every one is.
    $page->call('menuAction', 'recording.important', $ids);
    expect($this->pinned->fresh()->important)->toBeTrue()->and($this->read->fresh()->important)->toBeTrue();
});

it('marks a row with a finished transcript for For AI, with screens ›', function () {
    rowMenuConsole(true);
    $this->read->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Completed,
        'text' => 'The proforma is ready.', 'segments' => [['speaker' => 'A', 'start_ms' => 0, 'end_ms' => 1000, 'text' => 'The proforma is ready.', 'words' => []]]]);
    $this->labelled->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Failed, 'error_code' => 'engine_error']);
    $html = Livewire::test(ListCaptureSessions::class)->html();

    expect(rowMenuRow($html, $this->read->id))->toContain('data-ai="1"')
        ->and(rowMenuRow($html, $this->labelled->id))->toContain('data-ai="0"')
        ->and(rowMenuRow($html, $this->pinned->id))->toContain('data-ai="0"')
        // Select's glyph is the apps' (list-checks).
        ->and($html)->toContain('<template data-icon="SelectIcon">');
});
