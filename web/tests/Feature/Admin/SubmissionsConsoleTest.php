<?php

declare(strict_types=1);

use App\Filament\Pages\SubmissionsPage;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Support\Shell;
use App\Livewire\Submissions;
use App\Models\Client;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Services\InterfaceFlags;
use App\Services\Sharing\RequestLinks;
use App\Services\Sharing\RequestSubmissionNotices;
use Filament\Facades\Filament;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

/*
 * The console's submissions (request messages, since 2.0.0-cc; flag request_messages), as the desktop shows them: a
 * project's Submissions tab and the Library's Submissions (no project), for the link's maker only.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->admin = $this->signInAsAdmin();
    $this->isolatedStorage();
    $this->project = Client::factory()->create(['user_id' => $this->admin->id, 'workspace_id' => $this->admin->current_workspace_id, 'name' => 'Acme']);
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$this->admin->id]);
});

/** A submission from Ahmed on a link of the admin's, in [$project] (or none), with a screenshot whose name is a stranger's. */
function consoleSubmission(object $test, ?Client $project, string $html = '<p>Here are the <strong>invoices</strong>.</p>'): RequestSubmission
{
    ['link' => $link] = app(RequestLinks::class)->create((int) $test->admin->current_workspace_id, $test->admin->id, $project, 'Send me the March order', null, 20, 100);
    $submission = RequestSubmission::acrossPeople()->create(['request_link_id' => $link->id, 'workspace_id' => $link->workspace_id, 'user_id' => $test->admin->id,
        'client_id' => $project?->id, 'sender_name' => 'Ahmed', 'sender_email' => 'ahmed@example.test', 'message_html' => $html, 'message_text' => strip_tags($html),
        'message_chars' => mb_strlen(strip_tags($html)), 'screenshots' => 1]);
    RequestUpload::query()->create(['request_link_id' => $link->id, 'request_submission_id' => $submission->id, 'kind' => 'file', 'part' => 'screenshot',
        'name' => '<b>shot</b>.png', 'size_bytes' => 2_516_582, 'sha256' => str_repeat('a', 64), 'status' => 'ready', 'mime' => 'image/png']);

    return $submission;
}

it('shows what came through a project\'s request links on its Submissions tab', function () {
    consoleSubmission($this, $this->project);

    $html = $this->panelComponent(ViewClient::class, ['record' => $this->project->id])->set('tab', 'submissions')->html();
    expect($html)->toContain('client-tab-submissions')
        ->and($this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id])->html())
        ->toContain('Submission from Ahmed')->toContain('Through Send me the March order')->toContain('ahmed@example.test')
        ->toContain('Here are the <strong>invoices</strong>.')
        ->toContain('&lt;b&gt;shot&lt;/b&gt;.png')->not->toContain('<b>shot</b>')
        ->toContain('Screenshot')->toContain('2.4 MB')->toContain('Being filed');
});

it('shows the Submissions tab on the new project page too, after Files and before Members and Settings', function () {
    consoleSubmission($this, $this->project);
    foreach ([...InterfaceFlags::UI_V2, InterfaceFlags::PROJECTS_V2] as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }

    $html = $this->panelComponent(ViewClient::class, ['record' => $this->project->id])->set('tab', 'submissions')->html();
    preg_match_all('/wire:key="client-tab-([a-z]+)"/', $html, $tabs);
    $files = array_search('files', $tabs[1], true);
    expect($tabs[1][$files + 1] ?? null)->toBe('submissions')->and(array_slice($tabs[1], -2))->toBe(['members', 'settings'])
        ->and($html)->toContain('aria-labelledby="tab-submissions"');
});

it('puts the Submissions tab right after Files, as the apps, in both project layouts', function () {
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
        expect($files)->not->toBeFalse()->and($tabs[$files + 1] ?? null)->toBe('submissions');
    }
    expect($redesigned)->toContain('settings');
});

it('keeps the Library\'s Submissions in the Library: its rail place and panel, the row right after Shared', function () {
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    consoleSubmission($this, null);
    $row = fn (string $html): ?string => preg_match('/<a [^>]*data-place="submissions"[^>]*>.*?<\/a>/s', $html, $m) ? $m[0] : null;

    // On its own page: the Library is the open place, and its row is the current one.
    $page = $this->get(SubmissionsPage::getUrl(panel: 'app'))->assertOk()->getContent();
    expect($page)->toContain('data-place="library"')
        ->and($row($page))->toContain('aria-current="page"')->toContain('Submissions')->toContain('>1</span>');

    // From any Library page, after Shared when there is one.
    $library = $this->get(CaptureSessionResource::getUrl('index', panel: 'app'))->assertOk()->getContent();
    expect($row($library))->not->toBeNull()->not->toContain('aria-current');
    if (str_contains($library, 'data-place="shared"')) {
        expect(strpos($library, 'data-place="submissions"'))->toBeGreaterThan(strpos($library, 'data-place="shared"'));
    }
});

it('shows a part\'s name in its own direction, the card\'s line muted, and a message from the side it was written', function () {
    consoleSubmission($this, $this->project);

    // "Message from احمد رضا.txt" in an Urdu console: isolated, so ".txt" stays at the end of its own words.
    expect($this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id])->html())
        ->toContain('<span class="el-row-title" dir="auto">&lt;b&gt;shot&lt;/b&gt;.png</span>');
    $css = (string) file_get_contents(resource_path('css/filament/admin/theme.css'));
    expect($css)->toContain('.el-submission-head .el-row-meta { margin: 0; color: var(--text-muted); }')
        ->toContain("html[dir='rtl'] .fi-body .el-message :is(p, li, h2, h3, blockquote, td, th) { text-align: start; }")
        ->toContain('.el-submission:is(:target, .is-opened) { box-shadow: 0 0 0 2px var(--accent); }')
        ->toContain('.el-submission { scroll-margin-top: calc(56px + var(--space-4)); }');
});

it('draws a request\'s Activity item as Request files, not as the plain bell', function () {
    app(RequestSubmissionNotices::class)->received(consoleSubmission($this, $this->project));
    $drawing = fn (string $icon): string => preg_match('/ d="([^"]+)"/', svg($icon)->toHtml(), $m) ? $m[1] : '';

    $html = (string) $this->get('/app/activity')->assertOk()->getContent();
    // The item's own row: from its button to its title (the rail draws a bell of its own).
    $title = strpos($html, 'New message and 1 file from Ahmed');
    expect($title)->not->toBeFalse();
    $start = (int) strrpos(substr($html, 0, (int) $title), 'class="el-row el-row-btn"');
    $row = substr($html, $start, (int) $title - $start);
    expect($row)->toContain($drawing('heroicon-o-inbox-arrow-down'))->not->toContain($drawing('heroicon-o-bell'));
});

it('shows a message only as the allow-list keeps it, even if what was stored had more', function () {
    consoleSubmission($this, $this->project, '<p>Hi <span data-color="red">there</span></p><img src="x" onerror="alert(1)"><script>alert(2)</script><a href="javascript:alert(3)">go</a>');

    expect($this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id])->html())
        ->toContain('<span data-color="red">there</span>')->not->toContain('<script')->not->toContain('onerror')->not->toContain('javascript:');
});

it('lists what came with no project in the Library\'s Submissions, with its row in the Library', function () {
    consoleSubmission($this, null);
    consoleSubmission($this, $this->project);

    expect(SubmissionsPage::canAccess())->toBeTrue()
        ->and(collect(Shell::libraryPlaces())->firstWhere('key', 'submissions'))->toMatchArray(['count' => 1, 'url' => SubmissionsPage::getUrl()])
        ->and($none = $this->panelComponent(Submissions::class, ['clientId' => null])->html())->toContain('No project')
        ->and(substr_count($none, 'Submission from Ahmed'))->toBe(1)
        ->and($this->get(SubmissionsPage::getUrl())->assertOk()->getContent())->toContain('Submission from Ahmed');
});

it('shows nothing of submissions while the flag is off', function () {
    consoleSubmission($this, $this->project);
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], []);

    expect(SubmissionsPage::canAccess())->toBeFalse()
        ->and(collect(Shell::libraryPlaces())->firstWhere('key', 'submissions'))->toBeNull()
        ->and($this->panelComponent(ViewClient::class, ['record' => $this->project->id])->html())->not->toContain('client-tab-submissions');
});

it('says what comes here before anything has', function () {
    expect($this->panelComponent(Submissions::class, ['clientId' => null])->html())->toContain('No submissions yet')
        ->toContain('What people send through a request link with no project comes here');
});

it('reads in Urdu when the console is in Urdu (the new frame), the sender\'s words as they were sent', function () {
    consoleSubmission($this, null);
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->admin->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    app('auth')->forgetGuards();

    $html = (string) $this->actingAs($this->admin->fresh(), 'web')->get(SubmissionsPage::getUrl())->assertOk()->getContent();
    $words = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace('#<(script|style)\b.*?</\1>#is', '', $html) ?? ''))) ?? '';
    app()->setLocale('en');

    expect($words)->toContain('موصول پیغامات')->toContain('کا موصول پیغام')->toContain('کے ذریعے')->toContain('اسکرین شاٹ')
        ->toContain('Here are the invoices.')->toContain('Send me the March order')
        ->not->toContain('Submission from')->not->toContain('Through ')->not->toContain('No project');
});
