<?php

declare(strict_types=1);

use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Livewire\Submissions;
use App\Models\Client;
use App\Models\RequestSubmission;
use App\Services\InterfaceFlags;
use App\Services\Sharing\RequestLinks;
use App\Services\Sharing\RequestMessage;
use App\Services\Sharing\RequestSubmissionNotices;
use Filament\Facades\Filament;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

/*
 * How the console shows what came through a request link (since 2.0.0-cc): the tab's place, the card a notice opened, and
 * the sign of its Activity item. What stands on a card is in SubmissionsConsoleTest.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->admin = $this->signInAsAdmin();
    $this->isolatedStorage();
    $this->project = Client::factory()->create(['user_id' => $this->admin->id, 'workspace_id' => $this->admin->current_workspace_id, 'name' => 'Acme']);
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$this->admin->id]);
    ['link' => $link] = app(RequestLinks::class)->create((int) $this->admin->current_workspace_id, $this->admin->id, $this->project, 'Send me the March order', null, 20, 100);
    $this->submission = RequestSubmission::acrossPeople()->create(['request_link_id' => $link->id, 'workspace_id' => $link->workspace_id, 'user_id' => $this->admin->id,
        'client_id' => $this->project->id, 'sender_name' => 'Ahmed', 'sender_email' => 'ahmed@example.test', 'message_html' => '<p>Hello</p>', 'message_text' => 'Hello',
        'message_chars' => 5, 'screenshots' => 0]);
});

it('puts the Submissions tab right after Files, as the apps do, in both project layouts', function () {
    $order = function (): array {
        $html = $this->panelComponent(ViewClient::class, ['record' => $this->project->id])->html();
        preg_match_all('/wire:key="client-tab-([a-z]+)"/', $html, $m);

        return $m[1];
    };
    $classic = $order();
    foreach ([...InterfaceFlags::UI_V2, InterfaceFlags::PROJECTS_V2] as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $redesigned = $order();

    foreach ([$classic, $redesigned] as $tabs) {
        $files = array_search('files', $tabs, true);
        expect($files)->not->toBeFalse()->and($tabs[$files + 1] ?? null)->toBe('submissions')->and(array_count_values($tabs)['submissions'])->toBe(1);
    }
    expect($redesigned)->toContain('settings');
});

it('marks the card a notice opened, also when the bell opens the page in place', function () {
    $html = $this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id])->html();
    // The notice's address ends in the card's own name; the browser's :target does not follow a page opened in place.
    expect($html)->toContain('id="submission-'.$this->submission->id.'"')->toContain("location.hash.startsWith('#submission-')")->toContain("classList.add('is-opened')");

    $css = (string) file_get_contents(resource_path('css/filament/admin/theme.css'));
    expect($css)->toContain('.el-submission-list > .el-submission:is(:target, .is-opened) { box-shadow: 0 0 0 2px var(--accent); }')
        ->toContain('.el-submission-list > .el-submission { scroll-margin-top: calc(56px + var(--space-4)); }');
});

it('stands the dots and numbers of a list before its own words, on an English and on an Urdu page', function () {
    $css = (string) file_get_contents(resource_path('css/filament/admin/theme.css'));
    // The cleaner marks a list that reads right to left; one without the mark reads from the left, whatever is around it.
    expect($css)->toContain(".el-message :is(ul, ol, table):not([dir='rtl']) { direction: ltr; }")
        ->and((new RequestMessage)->clean('<p>Hello</p><ul><li><p>قیمت 5,000 ریال</p></li></ul><ul><li><p>Price</p></li></ul>'))
        ->toBe('<p>Hello</p><ul dir="rtl"><li dir="rtl"><p dir="rtl">قیمت 5,000 ریال</p></li></ul><ul><li><p>Price</p></li></ul>');
    // An Urdu page isolates each item's words. A dot inside the item then has no letter beside it that says where the line
    // begins, and stands behind them: it stays in the list's own space.
    $rules = array_filter(explode("\n", $css), fn (string $line): bool => str_contains($line, '.el-message') && preg_match('/list-style-position|display: inline;/', $line) === 1);
    expect($rules)->toBe([]);
});

it('stands the dot of an Urdu line in an English list beside the others', function () {
    // The editor marks the item and its paragraph; the cleaner leaves both, as the list is an English one.
    $list = '<ul><li dir="auto"><p dir="auto">Price</p></li><li dir="auto"><p dir="auto">قیمت 5,000 ریال</p></li></ul>';
    expect((new RequestMessage)->clean($list))->toBe($list)
        ->and((string) file_get_contents(resource_path('css/filament/admin/theme.css')))
        ->toContain(".el-message li:not([dir='rtl']), .el-message li:not([dir='rtl']) > p, .el-message li > p:not([dir='rtl']) { direction: inherit; unicode-bidi: plaintext; }");
});

it('runs a line of an Urdu list from the right also when its first word is Latin', function () {
    // The cleaner says so on the line itself. An Urdu console goes by the first letter of every line (the rule named in the
    // table's test below: three classes and one element), so this one has to outweigh it.
    expect((new RequestMessage)->clean('<ul><li dir="auto"><p dir="auto">ڈیلیوری جمعرات کو</p></li><li dir="auto"><p dir="auto">WhatsApp پر جواب دیں</p></li></ul>'))
        ->toContain('<p dir="rtl">WhatsApp پر جواب دیں</p>')
        ->and((string) file_get_contents(resource_path('css/filament/admin/theme.css')))
        ->toContain(".el-message :is(ul, ol, table, blockquote)[dir='rtl'] :is(p, h2, h3)[dir='rtl'] { unicode-bidi: isolate; }");
});

it('gives each block of a message its own side in Safari too, where a card in a list hands on "left"', function () {
    expect((string) file_get_contents(resource_path('css/filament/admin/theme.css')))->toMatch('/^\.el-message \{[^}]*text-align: start;[^}]*\}/m');
});

it('reads each English block of a message from the left on an Urdu page, and leaves the Urdu ones', function () {
    // The editor marks every block. A box whose blocks are all marked counts as left to right, whatever they say, so the rule
    // never asks the box.
    expect((new RequestMessage)->clean('<p dir="auto">سلام</p>'))->toBe('<p dir="auto">سلام</p>')
        ->and((string) file_get_contents(resource_path('css/filament/admin/theme.css')))
        ->toContain("html[dir='rtl'] .el-message > :is(p, h2, h3):dir(ltr),\nhtml[dir='rtl'] .el-message > blockquote:not([dir='rtl']) > p:dir(ltr) { text-align: left; }")->not->toContain(".el-message[dir='auto']:dir(");
});

it('stands the words of an English table at the left of their cells on an Urdu page', function () {
    // The console's rule for Urdu pages is one html[dir], one class, one more class in its list and one element; this one has to outweigh it.
    $css = (string) file_get_contents(resource_path('css/filament/admin/theme.css'));
    expect($css)->toContain(".el-message :is(ul, ol, table):not([dir='rtl']) :is(li, td, th):not([dir='rtl']),\n.el-message :is(ul, ol, table):not([dir='rtl']) :is(li, td, th):not([dir='rtl']) > p { text-align: left; }")
        ->and((string) file_get_contents(resource_path('css/v2/console.css')))->toContain("html[dir='rtl'] .fi-body :is(p, h1, h2, h3, h4, li, dt, dd, td, th, label,");
});

it('draws the Activity item of a request message as Request files, not as the plain bell', function () {
    app(RequestSubmissionNotices::class)->received($this->submission);
    $drawing = fn (string $icon): string => preg_match('/ d="([^"]+)"/', svg($icon)->toHtml(), $m) ? $m[1] : '';

    $html = (string) $this->get('/app/activity')->assertOk()->getContent();
    // The item's own row, from its button to its title: the rail draws a bell of its own.
    $title = strpos($html, 'from Ahmed');
    expect($title)->not->toBeFalse();
    $start = (int) strrpos(substr($html, 0, (int) $title), 'class="el-row el-row-btn"');
    $row = substr($html, $start, (int) $title - $start);
    expect($row)->toContain($drawing('heroicon-o-inbox-arrow-down'))->not->toContain($drawing('heroicon-o-bell'));
});
