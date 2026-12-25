<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Pages\SubmissionsPage;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Support\Shell;
use App\Livewire\Shell\Sidebar;
use App\Livewire\Submissions;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\RequestSubmission;
use App\Models\RequestUpload;
use App\Models\User;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use App\Services\Sharing\RequestLinks;
use App\Services\Sharing\RequestMessage;
use App\Services\Sharing\RequestSubmissionView;
use App\Services\Sharing\RequestSubmissionZip;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\Workspaces;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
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

it('says a part is being filed only while it is, and shows no words of a message in Trash', function () {
    $submission = consoleSubmission($this, $this->project);
    $upload = $submission->uploads()->sole();
    $upload->update(['path' => 'request-held/a.elr']);
    $card = fn (): string => $this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id])->html();
    expect(substr_count($card(), 'Being filed'))->toBe(2);

    // Moved back to the message, or its copy deleted from the project: it stays with the message.
    $this->travel(1)->minutes();
    $upload->touch();
    expect(substr_count($card(), 'Being filed'))->toBe(1)->and($card())->toContain('No project');
    // What the queue could not file by then (no room) stays too; a recording put back waits for the queue.
    $this->travel(1)->hours();
    expect($card())->not->toContain('Being filed');
    $upload->update(['kind' => 'recording', 'part' => null]);
    expect(substr_count($card(), 'Being filed'))->toBe(1);

    $submission->update(['message_removed_at' => now()]);
    expect($card())->toContain('The message is in Trash.')->toContain('In Trash')->not->toContain('<strong>invoices</strong>')->not->toContain('data-copy-message');
});

it('shows the Submissions tab on the new project page too, before Members and Settings', function () {
    consoleSubmission($this, $this->project);
    foreach ([...InterfaceFlags::UI_V2, InterfaceFlags::PROJECTS_V2] as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }

    $html = $this->panelComponent(ViewClient::class, ['record' => $this->project->id])->set('tab', 'submissions')->html();
    preg_match_all('/wire:key="client-tab-([a-z]+)"/', $html, $tabs);
    $files = (int) array_search('files', $tabs[1], true);
    expect(array_slice($tabs[1], $files, 2))->toBe(['files', 'submissions'])
        ->and(array_slice($tabs[1], -2))->toBe(['members', 'settings'])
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

    // Longer than a list carries: whole once it is opened.
    $html = $this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id])->call('openMessage', RequestSubmission::acrossPeople()->sole()->id)->html();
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

it('shows 30 cards more with Show more up to 60, turns the page past that, and never takes how many from the page', function () {
    $first = consoleSubmission($this, null);
    $row = $first->only(['request_link_id', 'workspace_id', 'user_id', 'message_html', 'message_text', 'message_chars']);
    foreach (range(1, 61) as $n) {
        RequestSubmission::acrossPeople()->create([...$row, 'sender_name' => 'Sender '.$n]);
    }
    RequestSubmission::acrossPeople()->whereKey($first->id)->update(['created_at' => now()->subDay()]);
    $cards = fn ($component): int => substr_count($component->html(), 'data-submission-menu');
    $component = $this->panelComponent(Submissions::class, ['clientId' => null]);

    expect($cards($component))->toBe(30)->and($component->html())->toContain('wire:click="showMore"')->not->toContain('wire:click="next"')->not->toContain('wire:click="previous"')
        ->and($cards($component->call('showMore')))->toBe(60)->and($component->html())->toContain('wire:click="next"')->not->toContain('wire:click="showMore"')
        // Asked for again (a second click): never past 60.
        ->and($cards($component->call('showMore')))->toBe(60)
        ->and($cards($component->call('next')))->toBe(2)->and($component->html())->toContain('Submission from Ahmed')->toContain('wire:click="previous"')->not->toContain('wire:click="next"')
        ->and(fn () => $component->set('shown', 1_000_000))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => $component->set('start', 1))->toThrow(CannotUpdateLockedPropertyException::class);

    // The last cards of a page gone: the page before it, never an empty one.
    RequestSubmission::acrossPeople()->orderBy('created_at')->orderBy('id')->limit(2)->get()->each->delete();
    expect($cards($component->call('$refresh')))->toBe(60)->and($component->get('start'))->toBe(0)
        ->and($cards($component->call('previous')))->toBe(60);
});

it('draws 60 of the longest messages in under two seconds and under 2 MB, each cut to its first words until it is opened', function (string $html, string $text) {
    $worst = app(RequestMessage::class)->clean($html);
    expect(app(RequestMessage::class)->storable($worst))->toBeTrue();
    $row = [...consoleSubmission($this, $this->project)->only(['request_link_id', 'workspace_id', 'user_id', 'client_id']), 'message_html' => $worst, 'message_text' => $text, 'message_chars' => mb_strlen($text)];
    foreach (range(1, 60) as $n) {
        $last = RequestSubmission::acrossPeople()->create([...$row, 'sender_name' => 'Sender '.$n]);
    }
    $spent = static function (): float {
        $use = getrusage() ?: [];

        return ($use['ru_utime.tv_sec'] ?? 0) + ($use['ru_stime.tv_sec'] ?? 0) + (($use['ru_utime.tv_usec'] ?? 0) + ($use['ru_stime.tv_usec'] ?? 0)) / 1e6;
    };
    $component = $this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id]);

    // The time the server works on it, not the time that passes. A small test machine with four tests at once needed 1.1 seconds.
    $before = $spent();
    $component->call('showMore');
    $time = $spent() - $before;
    expect(substr_count($component->html(), 'data-submission-menu'))->toBe(60)
        ->and($time)->toBeLessThan(2.0)->and(strlen($component->html()))->toBeLessThan(2_000_000);

    // One opened is whole and the only one; Copy message gives any of them whole.
    $before = $spent();
    $component->call('openMessage', $last->id);
    expect($spent() - $before)->toBeLessThan(2.0)->and($component->html())->toContain($worst)
        ->and($component->instance()->messageText($last->id))->toBe($text);
})->with([
    'links' => ['<p>'.str_repeat('<a href="https://example.com/aaaaaaaaaaaaaaaaaaaa">x</a>', 4998).'</p>', str_repeat('x', 4998)],
    'tags' => ['<p>'.str_repeat('<b>x</b>', 4998).'</p>', str_repeat('x', 4998)],
    'tags, just within what a list carries' => ['<p>'.str_repeat('<b>x</b>', 2200).'</p>', str_repeat('x', 2200)],
    'long words' => ['<p>'.str_repeat('a', 280_000).'</p>', str_repeat('a', 280_000)],
]);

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
        ->toContain('پیغام کاپی کریں')->toContain('منتقل کریں')->toContain('سب ڈاؤن لوڈ کریں')
        ->not->toContain('Submission from')->not->toContain('Through ')->not->toContain('No project')->not->toContain('Copy message')->not->toContain('Download all');
});

it('moves a submission, or only one of its parts, to another project or to none', function () {
    $submission = consoleSubmission($this, $this->project);
    $other = Client::factory()->create(['user_id' => $this->admin->id, 'workspace_id' => $this->admin->current_workspace_id, 'name' => 'Beta']);

    $this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id])
        ->callAction('move', ['project' => (string) $other->id], ['submission' => $submission->id, 'part' => RequestSubmissionView::MESSAGE_PART])
        ->assertNotified('Moved to Beta');
    $parts = collect(app(RequestSubmissionView::class)->one($submission->refresh())['parts'])->keyBy('kind');
    expect($submission->client_id)->toBe($this->project->id)
        ->and($parts['message']['client_id'])->toBe($other->id);

    $this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id])
        ->callAction('move', ['project' => Submissions::NO_PROJECT], ['submission' => $submission->id])->assertNotified('Moved, with no project');
    expect($submission->refresh()->client_id)->toBeNull()
        ->and($this->panelComponent(Submissions::class, ['clientId' => null])->html())->toContain('Submission from Ahmed');
});

it('offers only the maker\'s own projects that take what is moved, and tells a refusal instead of failing', function () {
    $submission = consoleSubmission($this, $this->project);
    Client::factory()->create(['user_id' => $this->admin->id, 'workspace_id' => $this->admin->current_workspace_id, 'name' => 'Old', 'archived_at' => now()]);
    Client::factory()->create(['user_id' => User::factory()->create()->id, 'workspace_id' => $this->admin->current_workspace_id, 'name' => 'Theirs']);

    $page = $this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id])->mountAction('move', ['submission' => $submission->id])
        ->assertFormFieldExists('project', 'mountedActionSchema0', fn (Select $field): bool => $field->getOptions() === [Submissions::NO_PROJECT => 'No project', (string) $this->project->id => 'Acme']
            && $field->getPlaceholder() === 'Choose a project');
    expect($page->instance()->getMountedAction()?->getModalWidth())->toBe('md');

    $theirs = Client::query()->withoutGlobalScopes()->where('name', 'Theirs')->sole();
    $this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id])
        ->callAction('move', ['project' => (string) $theirs->id], ['submission' => $submission->id]);
    expect($submission->refresh()->client_id)->toBe($this->project->id);
});

it('takes a part out to Trash and puts it back, and tells when it can no longer come back', function () {
    // Jobs wait (as on the server, where a worker runs them): one run inline here would start the notices over.
    Queue::fake();
    $submission = consoleSubmission($this, null);
    $shot = RequestUpload::query()->where('request_submission_id', $submission->id)->sole();

    // At once, as the desktop: it can be restored, so nothing is asked first.
    $page = $this->panelComponent(Submissions::class, ['clientId' => null])
        ->call('removePart', $submission->id, $shot->id)->assertNotified('Moved to Trash. You can restore it for 7 days.');
    expect($shot->refresh()->removed_at)->not->toBeNull()
        ->and($html = $page->html())->toContain('In Trash')->toContain('is-removed')
        ->and(substr_count($html, 'wire:click="restorePart('))->toBe(1);

    // Its file was never kept, so it cannot come back: said, not thrown.
    $page->call('restorePart', $submission->id, $shot->id)->assertNotified('This part can no longer be restored.');
    expect($shot->refresh()->removed_at)->not->toBeNull();

    // A notice's title is read as HTML: the sender's words in it are escaped.
    $submission->forceFill(['sender_name' => '<i>Ahmed'])->save();
    $page->call('removePart', $submission->id, RequestSubmissionView::MESSAGE_PART);
    expect($submission->refresh()->message_removed_at)->not->toBeNull();
    $page->call('restorePart', $submission->id, RequestSubmissionView::MESSAGE_PART)->assertNotified('Restored Message from &lt;i&gt;Ahmed.txt');
    expect($submission->refresh()->message_removed_at)->toBeNull();
});

it('puts a card\'s and each part\'s actions in a ⋮ menu, as the desktop does, with Delete and Remove marked danger', function () {
    $submission = consoleSubmission($this, $this->project);
    $shot = RequestUpload::query()->where('request_submission_id', $submission->id)->sole();

    $html = $this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id])->html();
    preg_match_all('/<button[^>]*fi-color-danger[^>]*>.*?<\/button>/s', $html, $danger);
    expect(substr_count($html, 'data-submission-menu'))->toBe(1)
        ->and(substr_count($html, 'data-part-menu'))->toBe(2)
        ->and(substr_count($html, 'Move to project…'))->toBe(3)
        ->and($html)->toContain('Copy message')->toContain('Delete…')->not->toContain('style="display')
        ->and(collect($danger[0])->map(fn (string $b): string => trim(strip_tags($b)))->unique()->values()->all())->toBe(['Delete…', 'Remove']);

    // What each click asks for, as the browser reads it: the submission's and the part's own ids, nothing left uncompiled.
    preg_match_all('/<button[^>]*?wire:click="([^"]*)"/', $html, $clicks);
    $menu = collect($clicks[1])->map(fn (string $c): string => html_entity_decode($c, ENT_QUOTES))->sort()->values()->all();
    expect($menu)->toBe(collect([
        "mountAction('move', { submission: '{$submission->id}' })", "mountAction('deleteSubmission', { submission: '{$submission->id}' })",
        "mountAction('move', { submission: '{$submission->id}', part: 'message' })", "removePart('{$submission->id}', 'message')",
        "mountAction('move', { submission: '{$submission->id}', part: '{$shot->id}' })", "removePart('{$submission->id}', '{$shot->id}')",
    ])->sort()->values()->all())
        ->and(html_entity_decode($html, ENT_QUOTES))->toContain("copyMessage('{$submission->id}')")->not->toContain('@js(');
});

it('deletes a submission, and copies its message as plain text', function () {
    $submission = consoleSubmission($this, $this->project);
    $page = $this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id]);
    expect($page->html())->toContain('data-copy-message')
        ->and($page->instance()->messageText($submission->id))->toBe('Here are the invoices.');

    $page->callAction('deleteSubmission', [], ['submission' => $submission->id])->assertNotified('Submission deleted');
    expect(RequestSubmission::acrossPeople()->whereKey($submission->id)->exists())->toBeFalse();
});

it('changes only the person\'s own submissions in this list, and only in the whole console with the flag on', function () {
    $mine = consoleSubmission($this, $this->project);
    $elsewhere = consoleSubmission($this, null);

    // Another list's submission is not found here, so it is not changed.
    expect(fn () => $this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id])->instance()->messageText($elsewhere->id))
        ->toThrow(NotFoundHttpException::class);
    $this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id])->callAction('deleteSubmission', [], ['submission' => $elsewhere->id]);
    expect(RequestSubmission::acrossPeople()->whereKey($elsewhere->id)->exists())->toBeTrue();

    // A member's small console reads: no Move, Remove or Delete there.
    $member = User::factory()->create();
    app(Workspaces::class)->addMember(Workspace::query()->findOrFail($this->admin->current_workspace_id), $member, WorkspaceRole::Member);
    $member->forceFill(['current_workspace_id' => $this->admin->current_workspace_id])->save();
    $mine->forceFill(['user_id' => $member->id])->save();
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], [$member->id]);
    $this->actingAs($member->fresh(), 'web');
    expect(ConsoleAccess::readOnly())->toBeTrue();
    $page = $this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id]);
    expect($page->html())->toContain('Submission from Ahmed')->toContain('data-copy-message')->toContain('data-submission-zip')->not->toContain('mountAction(')->not->toContain('removePart')->not->toContain('restorePart')
        ->and(fn () => $page->instance()->restorePart($mine->id, RequestSubmissionView::MESSAGE_PART))->toThrow(NotFoundHttpException::class)
        ->and(fn () => $page->instance()->removePart($mine->id, RequestSubmissionView::MESSAGE_PART))->toThrow(NotFoundHttpException::class);
    $page->assertActionHidden('move')->assertActionHidden('deleteSubmission');
});

it('says in each delete dialog that what a message brought stays in Submissions, and only where such a file is', function () {
    $file = fn (string $name, ?string $submission): ClientFile => ClientFile::query()->create(['workspace_id' => $this->project->workspace_id, 'user_id' => $this->admin->id,
        'client_id' => $this->project->id, 'name' => $name, 'mime' => 'text/plain', 'size_bytes' => 5, 'status' => 'ready', 'request_submission_id' => $submission]);
    $stays = 'What came with request messages stays in Submissions.';
    $said = function (string $action, array $arguments = []): string {
        $page = Livewire::test(ViewClient::class, ['record' => $this->project->getRouteKey()])->mountAction(TestAction::make($action)->arguments($arguments));

        return (string) $page->instance()->getMountedAction()?->getModalDescription();
    };
    $sidebar = fn (): string => (string) Livewire::test(Sidebar::class)->mountAction('deleteProject', ['id' => $this->project->id])->instance()->getMountedAction()?->getModalDescription();
    $own = $file('Notes.txt', null);

    expect($said('removeFile', ['file' => $own->id]))->toContain('the text read from it are deleted')
        ->and($said('deleteProject'))->toContain('Its files, brief, notes')->not->toContain('Submissions')
        ->and($sidebar())->toContain('Its files, brief, notes')->not->toContain('Submissions');

    $sent = $file('scope.txt', consoleSubmission($this, $this->project)->id);
    expect($said('removeFile', ['file' => $sent->id]))->toBe('It came with a request message and stays with it in Submissions. Only the copy in this project is deleted.')
        ->and($said('removeFile', ['file' => $own->id]))->toContain('the text read from it are deleted')
        ->and($said('deleteProject'))->toEndWith($stays)
        ->and($sidebar())->toEndWith($stays);
});

it('downloads a submission as one ZIP from the console, and lets the next one go once it is sent', function () {
    $submission = consoleSubmission($this, $this->project);
    expect($this->panelComponent(Submissions::class, ['clientId' => (string) $this->project->id])->html())
        ->toContain('href="'.route('admin.submissions.zip', $submission->id).'"');

    foreach ([1, 2] as $time) {
        $response = $this->get(route('admin.submissions.zip', $submission->id))->assertOk()->assertHeader('Content-Type', 'application/zip');
        $path = tempnam(sys_get_temp_dir(), 'console-zip');
        file_put_contents($path, $response->streamedContent());
        $zip = new ZipArchive;
        expect($zip->open($path, ZipArchive::CHECKCONS))->toBeTrue()
            ->and($zip->getFromName('message.txt'))->toBe('Here are the invoices.');
        $zip->close();
        @unlink($path);
    }
    expect((string) $response->headers->get('Content-Disposition'))->toContain('Ahmed');

    // A HEAD request (a link checker) takes no turn: one being made meanwhile is not in its way, nor it in theirs.
    $turn = RequestSubmissionZip::lock($this->admin->id);
    expect($turn->get())->toBeTrue();
    $this->call('HEAD', route('admin.submissions.zip', $submission->id))->assertOk()->assertHeader('Content-Type', 'application/zip');
    $turn->release();
    expect(RequestSubmissionZip::lock($this->admin->id)->get())->toBeTrue();
});

it('says so instead of a second ZIP while one is being made, and lets a refused one\'s turn go at once', function () {
    $submission = consoleSubmission($this, $this->project);
    $back = ClientResource::getUrl('view', ['record' => $this->project->id, 'tab' => 'submissions']);
    $turn = RequestSubmissionZip::lock($this->admin->id);
    expect($turn->get())->toBeTrue();
    $this->get(route('admin.submissions.zip', $submission->id))->assertRedirect($back);
    Notification::assertNotified('A ZIP of yours is being made already. Try again once it is done.');
    $turn->release();

    RequestUpload::query()->where('request_submission_id', $submission->id)->update(['path' => 'request-held/x.elr', 'size_bytes' => RequestSubmissionZip::MAX_BYTES + 1]);
    $this->get(route('admin.submissions.zip', $submission->id))->assertRedirect($back);
    Notification::assertNotified('This submission is too large to download as one ZIP.');
    expect(RequestSubmissionZip::lock($this->admin->id)->get())->toBeTrue();
});

it('says why there is no ZIP in the reader\'s language', function () {
    $submission = consoleSubmission($this, $this->project);
    $this->admin->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    // As a real request to the route starts: outside the console's panel, in English.
    Filament::setCurrentPanel(null);
    app()->setLocale('en');
    $turn = RequestSubmissionZip::lock($this->admin->id);
    expect($turn->get())->toBeTrue();
    $this->actingAs($this->admin->fresh(), 'web')->get(route('admin.submissions.zip', $submission->id))->assertRedirect();
    Notification::assertNotified(json_decode((string) file_get_contents(lang_path('ur.json')), true)['A ZIP of yours is being made already. Try again once it is done.']);
    $turn->release();

    RequestUpload::query()->where('request_submission_id', $submission->id)->update(['path' => 'request-held/x.elr', 'size_bytes' => RequestSubmissionZip::MAX_BYTES + 1]);
    app()->setLocale('en');
    $this->get(route('admin.submissions.zip', $submission->id))->assertRedirect();
    Notification::assertNotified(json_decode((string) file_get_contents(lang_path('ur.json')), true)['This submission is too large to download as one ZIP.']);
});

it('gives no ZIP of a submission that is not the person\'s own, nor while the flag is off', function () {
    $mine = consoleSubmission($this, null);
    $theirs = consoleSubmission($this, null);
    $theirs->forceFill(['user_id' => User::factory()->create()->id])->save();

    $this->get(route('admin.submissions.zip', $theirs->id))->assertNotFound();
    // The workspace's owner gets none of a member's either, nor anyone a ZIP of nothing.
    $this->get(route('admin.submissions.zip', (string) Str::ulid()))->assertNotFound();
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, false, 0, [], []);
    $this->get(route('admin.submissions.zip', $mine->id))->assertNotFound();
    expect(RequestSubmissionZip::lock($this->admin->id)->get())->toBeTrue();
});
