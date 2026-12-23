<?php

declare(strict_types=1);

use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Filament\Support\SettingsContext;
use App\Models\CaptureSession;
use Livewire\Livewire;

/*
 * The web rows of docs/v2/audit/parity.csv (docs/PLAN_V2_PARITY.md section 1). Every web row whose test is this file has
 * a check in web-parity-checks.json, and it must hold in the new design:
 *  - control: a control with that text in one scope of the page (main: the page's own content, outside its navs and the
 *    settings menu; or the sidebar, top bar, avatar menu, workspace switcher, player, recording tabs), drawn shown;
 *    a menu's items are read as parts of its button ("menuitem|<button> › <item>");
 *  - controls: every one of a list of such controls (a menu with its items, a page's controls as they were), and every
 *    given string when it has some (`contains`: a Settings page's group in the panel, marked as the one open);
 *  - controlmatch: a control whose key matches a pattern (a part of every row, whose id differs);
 *  - html: the page's HTML has every given string (the frame's key handler and its target, a marker class);
 *  - selected: the page as it draws once something is selected (the selection bar's own x-show is true then): every
 *    given control, and every given string (the count's words);
 *  - panel: the page as it draws with the Library's filter panel open (its own x-show is true then): every given control
 *    of the panel, by its role and name ("input|today", a checkbox or radio named by its label);
 *  - widget: a Home card renders with the given words;
 *  - exportformats: the selection's Export offers every given format, and each one downloads a zip.
 * Every page read must be drawn by the v2.0 frame, and a done web row without a test fails the sheet.
 */

require_once __DIR__.'/Support/parity_world.php';

const WEB_PARITY_CHECKS = __DIR__.'/web-parity-checks.json';

function webParitySheet(): array
{
    $lines = file(dirname(__DIR__, 4).'/docs/v2/audit/parity.csv', FILE_IGNORE_NEW_LINES) ?: [];

    return array_values(array_filter(array_map('str_getcsv', array_slice($lines, 1)), fn (array $r): bool => ($r[1] ?? '') === 'web'));
}

/** Whether one check holds in [$html] (control, controls, controlmatch, html and selected checks only). */
function webParityHolds(array $check, string $html): bool
{
    return match ($check['type']) {
        'control' => array_key_exists($check['key'], webParityControls($html, $check['scope'])),
        'controls' => $check['keys'] !== [] && array_diff($check['keys'], array_keys(webParityControls($html, $check['scope']))) === []
            && webParityHolds(['type' => 'html', 'contains' => $check['contains'] ?? []], $html),
        'controlmatch' => preg_grep('~'.$check['pattern'].'~u', array_keys(webParityControls($html, $check['scope']))) !== [],
        'html' => collect($check['contains'])->every(fn (string $needle): bool => str_contains($html, $needle)),
        'selected' => webParityHolds(['type' => 'controls', 'scope' => $check['scope'], 'keys' => $check['keys']], webParitySelected($html))
            && webParityHolds(['type' => 'html', 'contains' => $check['contains']], $html),
        'panel' => webParityHolds(['type' => 'controls', 'scope' => 'panel', 'keys' => $check['keys']], webParityPanelOpen($html)),
        default => false,
    };
}

/** The page as it shows with the filter panel open (2.0.0-p): the panel's own x-show is true then. */
function webParityPanelOpen(string $html): string
{
    return str_replace('x-show="filtersOpen"', '', $html);
}

/** The page as it shows with something selected: the selection's own x-show (the count, Select all) is true then. */
function webParitySelected(string $html): string
{
    return str_replace(['x-show="getSelectedRecordsCount()"', 'x-show="canSelectAllRecords()"'], '', $html);
}

it('holds every web row\'s check in the new design, on pages drawn by the v2.0 frame', function () {
    $checks = json_decode((string) file_get_contents(WEB_PARITY_CHECKS), true);
    [$owner, $pages] = webParityWorld();
    webParityDesign(true);
    $html = [];
    $failed = [];
    foreach ($checks as $id => $check) {
        if (in_array($check['type'], ['control', 'controls', 'controlmatch', 'html', 'selected', 'panel'], true)) {
            $page = $check['page'];
            if (! isset($html[$page])) {
                $this->app['auth']->forgetGuards();
                SettingsContext::forget();
                $response = $this->actingAs($owner->fresh(), 'web')->get($pages[$page]);
                expect($response->getStatusCode())->toBe(200, "{$page} answers")
                    ->and(webParityIsV2((string) $response->getContent()))->toBeTrue("{$page} is drawn by the v2.0 frame");
                $html[$page] = (string) $response->getContent();
            }
            if (! webParityHolds($check, $html[$page])) {
                $failed[] = "{$id} on {$page}: ".json_encode($check, JSON_UNESCAPED_UNICODE);
            }
        } elseif ($check['type'] === 'widget') {
            $this->actingAs($owner->fresh(), 'web');
            $widget = Livewire::test($check['class'])->assertOk();
            foreach ($check['see'] as $words) {
                $widget->assertSee($words);
            }
        } elseif ($check['type'] === 'exportformats') {
            // Each format is an item of the new Library's Export sub-menu, and downloads.
            $this->actingAs($owner->fresh(), 'web');
            $ids = CaptureSession::query()->whereHas('finalTranscript')->orderBy('started_at')->pluck('id')->all();
            expect($ids)->not->toBe([], 'the world has a transcript to export');
            foreach ($check['formats'] as $format) {
                $page = Livewire::test(ListCaptureSessions::class)->callTableBulkAction('export'.ucfirst($format), $ids, data: ['view' => null]);
                $download = data_get($page->effects, 'download');
                if ($page->errors()->isNotEmpty() || ! is_array($download) || ! str_ends_with((string) ($download['name'] ?? ''), '.zip') || ($download['content'] ?? '') === '') {
                    $failed[] = "{$id}: Export ▸ {$format} did not download";
                }
            }
        }
    }

    expect($failed)->toBe([]);
});

it('fails a check when the control is taken away (the checks are not empty matches)', function () {
    $checks = json_decode((string) file_get_contents(WEB_PARITY_CHECKS), true);
    [$owner, $pages] = webParityWorld();
    webParityDesign(true);
    $this->actingAs($owner->fresh(), 'web');
    $html = (string) $this->get($pages['recording'])->getContent();
    SettingsContext::forget();
    $profile = (string) $this->get($pages['settings-profile'])->getContent();
    $revoke = collect($checks)->first(fn (array $c): bool => $c['type'] === 'control' && $c['page'] === 'recording' && $c['key'] === 'menuitem|actions › revoke');

    expect(webParityHolds($revoke, $html))->toBeTrue();
    // The same page without its Revoke buttons (in the share links' ⋮ menu since W-201), and without the frame's key handler.
    $doc = new DOMDocument;
    @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);
    foreach (iterator_to_array((new DOMXPath($doc))->query('//button')) as $button) {
        if (trim($button->textContent) === 'Revoke') {
            $button->parentNode?->removeChild($button);
        }
    }
    $without = (string) $doc->saveHTML();
    expect(webParityHolds($revoke, $without))->toBeFalse()
        ->and(webParityHolds(['type' => 'html', 'contains' => ["e.key === '/'"]], str_replace("e.key === '/'", '', $html)))->toBeFalse()
        // A control drawn hidden (under an x-show the page may not be in) is not there.
        ->and(webParityHolds($revoke, str_replace('<main', '<main x-show="open"', $html)))->toBeFalse()
        // The selection's bar holds only with its controls, and only as drawn once something is selected.
        ->and(webParityHolds($checks['WEB-LIB-025'], $library = (string) $this->get($pages['library'])->getContent()))->toBeTrue()
        ->and(webParityHolds($checks['WEB-LIB-025'], str_replace('aria-label="Move to project"', '', $library)))->toBeFalse()
        ->and(webParityHolds(['type' => 'controls', 'scope' => 'main', 'keys' => ['button|move to project']], $library))->toBeFalse()
        // The filter panel's controls count only as drawn with the panel open, and only while the panel has them.
        ->and(webParityHolds($checks['WEB-LIB-013'], $library))->toBeTrue()
        ->and(webParityHolds(['type' => 'controls', 'scope' => 'panel', 'keys' => $checks['WEB-LIB-013']['keys']], $library))->toBeFalse()
        ->and(webParityHolds($checks['WEB-LIB-013'], str_replace('data-section="status"', 'data-section="gone"', preg_replace('~<label class="v2-lib-opt" for="lf-status-[^"]*">.*?</label>~s', '', $library) ?? '')))->toBeFalse()
        // A control in the settings menu is not one of the page's own.
        ->and(webParityHolds(['type' => 'control', 'scope' => 'main', 'key' => 'a|appearance'], (string) $this->get($pages['settings-appearance'])->getContent()))->toBeFalse()
        // A Settings page's check holds on its group's page only (Account & plan for Profile), and Shortcuts' on its own.
        ->and(webParityHolds($checks['WEB-SET-008'], $profile))->toBeTrue()
        ->and(webParityHolds($checks['WEB-SET-008'], str_replace('aria-current="page"  data-settings-group="account"', 'data-settings-group="account"', $profile)))->toBeFalse()
        ->and(webParityHolds($checks['WEB-SET-007'], $profile))->toBeFalse();
});

it('keeps the sheet and the checks in step, and every done web row tested', function () {
    $checks = json_decode((string) file_get_contents(WEB_PARITY_CHECKS), true);
    $rows = webParitySheet();

    foreach ($rows as [$id, , , $feature, , , $status, $test]) {
        expect(in_array($status, ['done', 'partial', 'missing', 'retired-with-approval'], true))->toBeTrue("{$id}: {$status}");
        if ($status === 'done') {
            expect($test)->not->toBe('none', "{$id} ({$feature}) is done without a test");
        }
        if (str_contains($test, 'WebParityTest.php')) {
            expect($checks)->toHaveKey($id)->and(in_array($status, ['done', 'partial'], true))->toBeTrue("{$id} is {$status}");
        }
    }
    expect(array_diff(array_keys($checks), array_column($rows, 0)))->toBe([])
        ->and(count(array_unique(array_column($rows, 0))))->toBe(count($rows));
});

it('marks the same controls as required in the sheet as its check reads them', function () {
    $checks = json_decode((string) file_get_contents(WEB_PARITY_CHECKS), true);
    $starred = fn (array $names): array => array_values(array_filter(array_map(fn (string $n): string => mb_strtolower(trim($n)), $names), fn (string $n): bool => str_ends_with($n, '*')));
    $listed = 0;
    $differ = [];
    foreach (webParitySheet() as $row) {
        $check = $checks[$row[0]] ?? null;
        if (($check['type'] ?? null) !== 'controls' || preg_match('/\((\d+): ([^;)]*)/u', $row[3] ?? '', $m) !== 1) {
            continue;
        }
        $listed++;
        $sheet = $starred(explode(',', $m[2]));
        $read = $starred(array_map(fn (string $key): string => explode('|', $key, 2)[1] ?? $key, $check['keys']));
        if ($sheet !== $read) {
            $differ[] = $row[0].': the sheet stars '.implode(', ', $sheet ?: ['none']).', the check '.implode(', ', $read ?: ['none']);
        }
    }

    expect($listed)->toBeGreaterThan(30)->and($differ)->toBe([]);
});
