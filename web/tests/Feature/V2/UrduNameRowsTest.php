<?php

declare(strict_types=1);

use App\Models\LabelList;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Symfony\Component\Finder\Finder;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Names in a right-to-left console sit beside their icon or dot. A name held as <span dir="auto"><bdi>…</bdi></span> did not:
 * dir="auto" skips a bdi, finds no letters and goes left to right, so in Urdu the name sat at the far end of its row. A name
 * takes its own direction on its span instead (dir="auto", the name as its text), and right to left keeps the right edge.
 */
function rtlConsoleCss(): string
{
    return (string) preg_replace('/\s+/', ' ', (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(resource_path('css/v2/console.css'))));
}

it('has no view that gives dir="auto" to an element holding only a bdi', function () {
    $found = [];
    foreach (Finder::create()->files()->in(resource_path('views'))->name('*.blade.php') as $file) {
        if (preg_match_all('~<[a-z]+[^>]*\sdir="auto"[^>]*>\s*<bdi>~', $file->getContents(), $m) > 0) {
            $found[] = $file->getRelativePathname().': '.implode(' | ', $m[0]);
        }
    }

    expect($found)->toBe([]);
});

it('keeps a name at the right edge in right to left, so it sits beside its icon or dot', function () {
    expect(rtlConsoleCss())->toContain("html[dir='rtl'] :is(.v2-sb-label, .v2-lib-opt-label, .v2-project-card-name, .v2-ap-tile-name, "
        .".v2-ap-tile-description, .v2-po-rec-title, .v2-ps-value, .v2-pv2-name, .v2-pv2-rec-title)[dir='auto'] { text-align: right; }");
});

it('keeps a name at the left edge on an English page, so an Urdu name sits beside its icon or mark too (BW-93)', function () {
    // dir="auto" gives an Urdu name or description its own right to left, whose start is the right: on an English page it sat at
    // the far end of its box (a project card's name 10-35 px in, All projects' list row, a project's Recent), away from its icon.
    expect(rtlConsoleCss())->toContain("html:not([dir='rtl']) :is(.v2-sb-label, .v2-lib-opt-label, .v2-project-card-name, .v2-ap-tile-name, "
        .".v2-ap-tile-description, .v2-po-rec-title, .v2-ps-value, .v2-pv2-name, .v2-pv2-rec-title)[dir='auto'] { text-align: left; }");
});

it('cuts a long English name at its end in Urdu, never at its start: the Projects panel, a project\'s files, a submission\'s parts (BW-140)', function () {
    // Without a direction of its own a name was cut where the Urdu line ends, over its first letters: "…ge from Ahmed Raza.txt".
    foreach (['filament/v2/projects-panel-row' => '<span class="v2-pv2-name" dir="auto">{{ $name }}</span>',
        'filament/v2/frame-panel-projects-v2' => '<span class="v2-pv2-name" dir="auto" x-text="match.name"></span>',
        'livewire/submissions' => '<span class="el-row-title" dir="auto">{{ $part[\'name\'] }}</span>',
        'filament/clients/tab-files' => '<span class="el-row-title" dir="auto">{{ $file->name }}</span>',
        'filament/clients/row' => '<span class="el-row-title" dir="auto">{{ $client->name }}</span>'] as $view => $name) {
        expect((string) file_get_contents(resource_path('views/'.$view.'.blade.php')))->toContain($name);
    }
    $theme = (string) preg_replace('/\s+/', ' ', (string) file_get_contents(resource_path('css/filament/admin/theme.css')));
    expect($theme)->toContain("html[dir='rtl'] .el-row-title[dir='auto'] { text-align: right; }")
        ->toContain("html:not([dir='rtl']) .el-row-title[dir='auto'] { text-align: left; }");
});

it('keeps an Urdu row title or Library line at the list\'s left edge on an English page (BW-93)', function () {
    // The right to left twins (a row's title, a Library row's lines) had no left to right one: on the English Home, an Urdu
    // recording's title sat 1048 px from its icon, at the far end of the row.
    expect(rtlConsoleCss())->toContain("html:not([dir='rtl']) .v2-row-title[dir='auto'], html:not([dir='rtl']) .v2-lib-line .v2-row-meta[dir='auto'] { text-align: left; }");
});

it('cuts a one-line name or label sideways only in Urdu, so its tallest letters keep their tops (BW-94)', function () {
    // "…" needs the overflow hidden, and hidden both ways it also cut the letters above the line: the rail's "سرگرمی"
    // (Activity) read "سرلرمی". Every class that ends in "…" is in the one rule that clips sideways, a new one too.
    $css = rtlConsoleCss();
    expect(preg_match('~(html\[lang=\'ur\'\] :is\(\.v2-rail-label[^{]*)\{([^}]*)\}~', $css, $rule))->toBe(1)
        ->and(trim($rule[2]))->toBe('overflow-x: clip; overflow-y: visible; min-inline-size: 0;');

    $missing = [];
    foreach (['css/v2/console.css', 'css/filament/admin/theme.css'] as $file) {
        $plain = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(resource_path($file)));
        preg_match_all('~([^{}]+)\{[^{}]*text-overflow:\s*ellipsis[^{}]*\}~', $plain, $rules);
        expect($rules[1])->not->toBeEmpty();
        foreach ($rules[1] as $selectors) {
            foreach (explode(',', $selectors) as $selector) {
                $selector = trim((string) preg_replace('/\s+/', ' ', $selector));
                if (preg_match('~'.preg_quote($selector, '~').'(?![\w-])~', $rule[1]) !== 1) {
                    $missing[] = "$file: $selector";
                }
            }
        }
    }

    expect($missing)->toBe([]);
});

it('keeps the upper stroke of an Urdu initial in a project\'s mark (BW-107)', function () {
    expect(rtlConsoleCss())->toContain('.v2-project-icon-letters { overflow-x: clip; overflow-y: visible; white-space: nowrap; }');
});

it('leaves room for the tall letters between a rail place\'s icon and its Urdu name (BW-94)', function () {
    expect(rtlConsoleCss())->toContain("html[lang='ur'] .v2-rail-item { gap: var(--el-space-4); padding-block-start: var(--el-space-4); }")
        ->toContain("html[lang='ur'] .v2-rail-label { padding-block-start: var(--el-space-4); }");
});

it('gives a sidebar label its own direction in Urdu, the name as the span\'s text', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-25 10:00:00', 'UTC'));
    Fx::fakeRecordingsDisk();
    $owner = Fx::user(['name' => 'Bilal Qureshi']);
    $owner->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    $call = Fx::session($owner, Fx::device($owner), ['title' => 'Payment terms', 'started_at' => now()->subHour()]);
    $call->labels()->create(['label' => 'کلائنٹس']);
    LabelList::query()->create(['workspace_id' => (int) $owner->current_workspace_id, 'user_id' => $owner->id, 'label_key' => 'کلائنٹس',
        'name' => 'کلائنٹس', 'color' => '#e15f56', 'position' => 0]);
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->actingAs($owner->fresh(), 'web');
    app()->setLocale('ur');

    $html = (string) $this->get('/app/sessions')->assertOk()->getContent();

    expect($html)->toContain('dir="rtl"')->toContain('<span class="v2-sb-label" dir="auto">کلائنٹس</span>')
        ->not->toContain('dir="auto"><bdi>');
});
