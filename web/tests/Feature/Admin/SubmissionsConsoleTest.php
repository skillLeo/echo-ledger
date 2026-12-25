<?php

declare(strict_types=1);

use App\Filament\Pages\SubmissionsPage;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Support\Shell;
use App\Livewire\Submissions;
use App\Models\Client;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Services\InterfaceFlags;
use App\Services\Sharing\RequestLinks;
use App\Services\Sharing\RequestMessage;
use Filament\Facades\Filament;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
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

it('shows the Submissions tab on the new project page too, before Members and Settings', function () {
    consoleSubmission($this, $this->project);
    foreach ([...InterfaceFlags::UI_V2, InterfaceFlags::PROJECTS_V2] as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }

    $html = $this->panelComponent(ViewClient::class, ['record' => $this->project->id])->set('tab', 'submissions')->html();
    preg_match_all('/wire:key="client-tab-([a-z]+)"/', $html, $tabs);
    expect(array_slice($tabs[1], -3))->toBe(['submissions', 'members', 'settings'])
        ->and($html)->toContain('aria-labelledby="tab-submissions"');
});

it('shows a message only as the allow-list keeps it, even if what was stored had more', function () {
    consoleSubmission($this, $this->project, '<p>Hi <span data-color="red">there</span></p><img src="x" onerror="alert(1)"><script>alert(2)</script><a href="javascript:alert(3)">go</a>');

    expect($this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id])->html())
        ->toContain('<span data-color="red">there</span>')->not->toContain('<script')->not->toContain('onerror')->not->toContain('javascript:');
});

it('shows a stored message larger than a page may send, cleaned as any', function () {
    $paragraphs = intdiv(RequestMessage::MAX_STORED_ELEMENTS, 2) - 1;
    consoleSubmission($this, $this->project, str_repeat('<p>a</p>', $paragraphs).'<script>alert(1)</script>');

    $html = $this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id])->html();
    expect(substr_count($html, '<p>a</p>'))->toBe($paragraphs)->and($paragraphs * 2)->toBeGreaterThan(RequestMessage::MAX_ELEMENTS)
        ->and($html)->not->toContain('<script>alert(1)');
});

it('shows a stored message too large to clean again as its plain-text copy, escaped, never as nothing', function () {
    // More elements than a stored message may have, and more bytes than the sanitizer reads.
    consoleSubmission($this, $this->project, str_repeat('<p>a</p>', intdiv(RequestMessage::MAX_STORED_ELEMENTS, 2) + 1))
        ->forceFill(['message_text' => "Many <b>a</b>\nlines & more"])->save();
    consoleSubmission($this, $this->project, '<p>'.str_repeat('b', RequestMessage::MAX_HTML_BYTES).'</p>')
        ->forceFill(['message_text' => "Long <i>b</i>\nwords"])->save();

    expect($this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id])->html())
        ->toContain("Many &lt;b&gt;a&lt;/b&gt;<br>\nlines &amp; more")->toContain("Long &lt;i&gt;b&lt;/i&gt;<br>\nwords")
        ->not->toContain('<p>a</p>')->not->toContain('bbbb');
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

it('shows 30 cards more with each Show more, and never takes how many from the page', function () {
    $component = $this->panelComponent(Submissions::class, ['clientId' => null]);

    expect($component->call('showMore')->get('shown'))->toBe(Submissions::PAGE * 2)
        ->and(fn () => $component->set('shown', 1_000_000))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and($component->get('shown'))->toBe(Submissions::PAGE * 2);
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
