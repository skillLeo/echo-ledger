<?php

declare(strict_types=1);

use App\Enums\RecordingRole;
use App\Enums\SessionStatus;
use App\Enums\SourceApp;
use App\Enums\SourceDevice;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Enums\UploadStatus;
use App\Enums\WorkspaceRole;
use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Filament\Support\ImportingWords;
use App\Filament\Support\LibraryFilterBar;
use App\Filament\Support\NavFrame;
use App\Filament\Support\OnTheWay;
use App\Jobs\TranscribeFinalJob;
use App\Models\CaptureSession;
use App\Models\Recording;
use App\Models\SessionOpen;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ChunkedUploadService;
use App\Services\ConsoleUploads;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Views\TranscriptViews;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * A file on its way from the upload to the finished recording, in the computer app's language (App\Filament\Support\
 * OnTheWay, filament.v2.importing): one row in the group Importing until it is ready, its ring and its line with the numbers
 * the server has, a failure in human words with one Try again, and the same on the recording's page. What the browser
 * works out of it is in tests/js/on-the-way-core.test.mjs.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-01-01 09:00:00', 'UTC'));
    Fx::fakeRecordingsDisk();
    $this->owner = Fx::user(['name' => 'Bilal Qureshi']);
    $this->device = Fx::device($this->owner, ['name' => 'Galaxy S25']);
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->actingAs($this->owner->fresh(), 'web');
});

/** A file uploaded in a browser: [$parts] of ten are there. */
function wayUpload(User $owner, string $file, int $parts, array $session = [], array $recording = []): CaptureSession
{
    $made = Fx::session($owner, null, $session + ['title' => ConsoleUploads::titleFromFileName($file), 'file_name' => $file, 'origin' => CaptureSession::ORIGIN_IMPORTED, 'source_device' => SourceDevice::Web,
        'source_app' => SourceApp::VoiceNote, 'status' => SessionStatus::Uploading, 'duration_ms' => 600_000, 'started_at' => now()->subMinutes(10), 'ended_at' => now()]);
    $row = new Recording;
    $row->forceFill($recording + ['capture_session_id' => $made->id, 'role' => RecordingRole::Primary, 'mime' => 'audio/mp4', 'channels' => 1, 'declared_size_bytes' => 10_000_000, 'sha256' => hash('sha256', $file),
        'chunk_size_bytes' => 1_000_000, 'total_chunks' => 10, 'received_chunks' => $parts === 0 ? [] : range(0, $parts - 1), 'upload_status' => $parts === 0 ? UploadStatus::Pending : UploadStatus::Uploading])->save();

    return $made->fresh();
}

/** Its transcript: [$status], begun [$ago] seconds ago. */
function wayTranscript(CaptureSession $session, TranscriptStatus $status, array $more = [], int $ago = 30): CaptureSession
{
    $session->recordings()->update(['upload_status' => UploadStatus::Ready->value]);
    $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'language' => 'en', 'status' => $status])
        ->forceFill($more + ['attempt_started_at' => now()->subSeconds($ago), 'submitted_at' => now()->subSeconds($ago)])->save();

    return $session->fresh();
}

/** @return array<string, mixed> what the page tells the browser of the files on their way */
function wayFeed(string $html): array
{
    preg_match('/data-importing-feed="([^"]*)"/', $html, $m);

    return json_decode(html_entity_decode($m[1] ?? 'null'), true) ?? [];
}

/** The list's rows by their recording, as HTML. */
function wayRows(string $html): array
{
    preg_match_all('~<div class="v2-lib-row" data-recording="([^"]+)".*?<!--\[if ENDBLOCK\]><!\[endif\]-->\s*</span>\s*</div>~s', $html, $m);
    if ($m[1] === []) {
        preg_match_all('~<div class="v2-lib-row" data-recording="([^"]+)".*?class="v2-row-value".*?</span>\s*</div>~s', $html, $m);
    }

    return array_combine($m[1], $m[0]);
}

it('stands a browser\'s file in the group Importing until it is ready, and never in the list too', function () {
    $up = wayUpload($this->owner, 'WhatsApp Video 2027-01-01 at 09.14.22.mp4', 4);
    $made = wayTranscript(wayUpload($this->owner, 'Interview_with_the_supplier.ogg', 10, ['status' => SessionStatus::Processing]), TranscriptStatus::Processing, ['meta' => ['progress' => ['chunks_done' => 1, 'chunks_total' => 3]]]);
    $call = Fx::session($this->owner, $this->device, ['title' => 'A call that goes up', 'status' => SessionStatus::Uploading]);

    $html = Livewire::test(ListCaptureSessions::class)->html();
    $feed = wayFeed($html);

    expect(array_column($feed['items'], 'id'))->toBe([(string) $up->id, (string) $made->id])
        ->and($feed['items'][0])->toMatchArray(['name' => 'WhatsApp Video 2027-01-01 at 09.14.22', 'film' => true, 'step' => 'upload', 'percent' => 40, 'there' => false, 'quiet' => 0, 'size' => 10_000_000, 'file' => 'WhatsApp Video 2027-01-01 at 09.14.22.mp4'])
        ->and($feed['items'][0]['recording'])->toBe($up->recordings()->value('id'))
        ->and($feed['items'][1])->toMatchArray(['name' => 'Interview with the supplier', 'film' => false, 'step' => 'words', 'percent' => 33, 'line' => 'Transcribing… part 2 of 3', 'short' => 'Transcribing…', 'ran' => 30, 'sound' => 10, 'plain' => true]);
    // One from a phone goes up from there: it stands in its day.
    expect(array_keys(wayRows($html)))->toBe([(string) $call->id]);
});

it('leaves the files in the list of a read-only console, which has no such group', function () {
    $up = wayUpload($this->owner, 'Interview.ogg', 4);
    $owner = Fx::user();
    $workspace = Workspace::query()->findOrFail($owner->current_workspace_id);
    app(Workspaces::class)->addMember($workspace, $this->owner, WorkspaceRole::Viewer);
    app(Workspaces::class)->switchTo($this->owner, $workspace);
    DB::table('capture_sessions')->where('id', $up->id)->update(['workspace_id' => $workspace->id]);
    $this->actingAs($this->owner->fresh(), 'web');

    $html = Livewire::test(ListCaptureSessions::class)->html();
    expect($html)->not->toContain('elImporting(')->and(wayFeed($html)['items'])->toBe([])->and(array_keys(wayRows($html)))->toBe([(string) $up->id]);
});

it('tells nobody of another person\'s files, nor of those sent through a request link or from an app', function () {
    wayUpload(Fx::user(), 'Somebody else.ogg', 4);
    wayUpload($this->owner, 'Sent to me.ogg', 4, ['origin' => CaptureSession::ORIGIN_REQUESTED]);
    wayUpload($this->owner, 'From the phone.ogg', 4, ['source_device' => SourceDevice::Phone, 'device_id' => $this->device->id]);

    expect(wayFeed(Livewire::test(ListCaptureSessions::class)->html())['items'])->toBe([]);
});

it('says how long nothing new came of an upload, and when the server puts it together', function () {
    $quiet = wayUpload($this->owner, 'Closed tab.ogg', 4);
    DB::table('recordings')->where('capture_session_id', $quiet->id)->update(['updated_at' => now()->subMinutes(25)]);
    wayUpload($this->owner, 'All there.ogg', 10, [], ['upload_status' => UploadStatus::Assembling]);
    wayUpload($this->owner, 'Damaged.ogg', 10, [], ['upload_status' => UploadStatus::Failed]);

    $items = wayFeed(Livewire::test(ListCaptureSessions::class)->html())['items'];
    expect($items[0])->toMatchArray(['quiet' => 1500, 'percent' => 40, 'there' => false])
        ->and($items[1])->toMatchArray(['there' => true])
        // Its parts were thrown away: it starts again from nothing.
        ->and($items[2])->toMatchArray(['there' => false, 'percent' => 0]);
});

it('says that a big file did not arrive when the server threw it away after all of it was sent', function () {
    // Over 20 MB the browser hears 202 and the file is put together later; damaged or no sound, it is thrown away then.
    $up = wayUpload($this->owner, 'Long meeting.mp4', 10, [], ['upload_status' => UploadStatus::Assembling]);
    $good = wayUpload($this->owner, 'Other meeting.mp4', 10, [], ['upload_status' => UploadStatus::Assembling]);
    expect(array_column(wayFeed(Livewire::test(ListCaptureSessions::class)->html())['items'], 'stopped'))->toBe([false, false]);

    Carbon::setTestNow(now()->addSeconds(40));
    app(ChunkedUploadService::class)->discard($up->recordings()->first(), ChunkedUploadService::VERIFICATION_FAILED);
    [$lost, $there] = wayFeed(Livewire::test(ListCaptureSessions::class)->html())['items'];
    // What the page that sent it goes by (on-the-way-core.cjs thrownAway): it stopped, and just now.
    expect($lost)->toMatchArray(['id' => (string) $up->id, 'step' => 'upload', 'stopped' => true, 'there' => false, 'percent' => 0, 'quiet' => 0])
        ->and($there)->toMatchArray(['id' => (string) $good->id, 'stopped' => false, 'there' => true]);
});

it('knows a person\'s first file, and a search that finds nothing from a Library with nothing in it', function () {
    wayUpload($this->owner, 'First.ogg', 4);
    $page = Livewire::test(ListCaptureSessions::class);
    expect(wayFeed($page->html())['first'])->toBeTrue()->and($page->html())->toContain('No recordings yet');
    expect(wayFeed($page->set('tableSearch', 'nothing like it')->html())['first'])->toBeFalse();
});

it('tells where a file went that is ready: its own title, and the old name until it is opened', function () {
    $made = wayUpload($this->owner, 'WhatsApp Video 2027-01-01 at 09.14.22.mp4', 10, ['status' => SessionStatus::Completed, 'title' => 'Delivery dates with Kestrel Foods', 'title_auto' => true]);
    wayTranscript($made, TranscriptStatus::Completed, ['text' => 'The first pallets leave on Monday.', 'completed_at' => now()]);

    $page = Livewire::test(ListCaptureSessions::class);
    $feed = wayFeed($page->html());
    expect($feed['items'])->toBe([])
        ->and($feed['ended'])->toBe([['id' => (string) $made->id, 'ready' => true, 'name' => 'Delivery dates with Kestrel Foods', 'film' => true, 'from' => ['from ', 'WhatsApp Video 2027-01-01 at 09.14.22', ''], 'line' => 'The first pallets leave on Monday.']]);
    expect(wayRows($page->html())[(string) $made->id])->toContain('Delivery dates with Kestrel Foods')
        ->toMatch('~title="from WhatsApp Video 2027-01-01 at 09.14.22"><span>from </span><bdi class="is-name">.*?<span class="v2-name-head">WhatsApp Video 2027-01-01 at </span>.*?<span class="v2-name-tail">09.14.22</span>~s');
    // In Urdu the word comes after the name: in parts of its own, as a name in Latin letters would turn the line round and push it out of a narrow row.
    app()->setLocale('ur');
    $urdu = Livewire::test(ListCaptureSessions::class)->html();
    expect(wayFeed($urdu)['ended'][0]['from'])->toBe(['', 'WhatsApp Video 2027-01-01 at 09.14.22', ' سے']);
    expect(wayRows($urdu)[(string) $made->id])->toMatch('~<span class="v2-name-tail">09.14.22</span>\s*(?:<!--.*?-->\s*)*</bdi><span> سے</span>~s');
    app()->setLocale('en');

    SessionOpen::mark((string) $made->id, $this->owner->id);
    expect(wayRows(Livewire::test(ListCaptureSessions::class)->html())[(string) $made->id])->not->toContain('from WhatsApp Video')->toContain('Video · Web upload');

    // A few minutes later it is a recording like any other.
    Carbon::setTestNow(now()->addMinutes(3));
    expect(wayFeed(Livewire::test(ListCaptureSessions::class)->html())['ended'])->toBe([]);
});

/** What the sidebar says beside a place of the Library, and the rail beside the Library itself. */
function wayBadges(): array
{
    $places = array_column(LibraryFilterBar::sidebar('/app/sessions')['places'], 'count', 'key');

    return ['needs' => $places['needs_you'], 'unread' => $places['unread'], 'rail' => (int) (collect(NavFrame::rail()['places'])->firstWhere('key', 'library')['badge'] ?? 0)];
}

it('counts an upload that stopped under Needs you, and its list shows it', function () {
    wayUpload($this->owner, 'Going.ogg', 4);
    $stopped = wayUpload($this->owner, 'Closed tab.ogg', 4);
    DB::table('recordings')->where('capture_session_id', $stopped->id)->update(['updated_at' => now()->subMinutes(25)]);
    $damaged = wayUpload($this->owner, 'Damaged.ogg', 0, [], ['upload_status' => UploadStatus::Failed]);

    // One that goes up needs nobody, and none of them can be read yet.
    expect(wayBadges())->toBe(['needs' => 2, 'unread' => 0, 'rail' => 2]);
    $html = Livewire::withQueryParams(['tab' => 'needs_you'])->test(ListCaptureSessions::class)->html();
    expect(array_column(wayFeed($html)['items'], 'id'))->toBe([(string) $stopped->id, (string) $damaged->id]);
    // The tab counts them; the list's own "Showing …" under it would say another number, so it goes while they stand there.
    expect($html)->toContain('data-importing-over');
    expect(Livewire::withQueryParams(['tab' => 'unread'])->test(ListCaptureSessions::class)->html())->not->toContain('data-importing-over');
    // Under them it never says that there is nothing (the group hides it, data-first).
    expect(wayFeed($html)['first'])->toBeTrue();
    expect(array_column(Livewire::withQueryParams(['tab' => 'needs_you'])->test(ListCaptureSessions::class)->instance()->libraryTabs(), 'count', 'key')['all'])->toBe(2);
    // In Unread there is none of them, in the count and in the list.
    expect(wayFeed(Livewire::withQueryParams(['tab' => 'unread'])->test(ListCaptureSessions::class)->html()))->toMatchArray(['items' => [], 'first' => false]);
    expect(wayFeed(Livewire::withQueryParams(['tab' => 'all'])->test(ListCaptureSessions::class)->html())['items'])->toHaveCount(3);
});

it('hears once from the page that a tab was closed, and counts it at once until something new comes', function () {
    $up = wayUpload($this->owner, 'Closed tab.ogg', 4);
    $other = wayUpload(Fx::user(), 'Not mine.ogg', 4);
    $page = Livewire::withQueryParams(['tab' => 'needs_you'])->test(ListCaptureSessions::class);
    // Nobody at the server can know it yet, so the page is told which to ask its browser for.
    expect(wayBadges()['needs'])->toBe(0)->and(wayFeed($page->html()))->toMatchArray(['items' => [], 'asks' => [(string) $up->id]]);

    $html = $page->call('wayStopped', [(string) $up->id, (string) $other->id, 'nonsense'])->assertDispatched('refresh-sidebar')->html();
    expect(wayBadges()['needs'])->toBe(1)->and(wayFeed($html)['items'][0])->toMatchArray(['id' => (string) $up->id, 'stopped' => true])->and(wayFeed($html)['asks'])->toBe([]);
    $this->actingAs($other->user->fresh(), 'web');
    expect(wayBadges()['needs'])->toBe(0);

    // The same file was chosen again and a part came: it goes up.
    $this->actingAs($this->owner->fresh(), 'web');
    DB::table('recordings')->where('capture_session_id', $up->id)->update(['updated_at' => now()->addSeconds(30)]);
    expect(wayBadges()['needs'])->toBe(0);
});

it('shows in the group what the search and the filters find, and no empty list under it', function () {
    wayUpload($this->owner, 'Interview with the supplier.ogg', 4);
    wayUpload($this->owner, 'Site visit.ogg', 4);
    $page = Livewire::test(ListCaptureSessions::class)->set('tableSearch', 'supplier');
    expect(array_column(wayFeed($page->html())['items'], 'name'))->toBe(['Interview with the supplier'])->and(wayFeed($page->html())['first'])->toBeTrue();
    expect(wayFeed($page->set('tableSearch', 'nothing like it')->html()))->toMatchArray(['items' => [], 'first' => false]);
});

it('asks the database as much for thirty files as for two', function (Closure $make) {
    $asked = function (): int {
        Livewire::test(ListCaptureSessions::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(ListCaptureSessions::class);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    foreach (range(1, 2) as $n) {
        $make($this, $n);
    }
    $two = $asked();
    foreach (range(3, 30) as $n) {
        $make($this, $n);
    }
    expect($asked())->toBe($two);
})->with([
    'going up from a browser' => [fn (object $t, int $n) => wayUpload($t->owner, "u$n.ogg", 4)],
    'transcribed' => [fn (object $t, int $n) => wayTranscript(wayUpload($t->owner, "t$n.ogg", 10, ['status' => SessionStatus::Processing]), TranscriptStatus::Processing, ['attempt_started_at' => now()])],
    'just ready' => [fn (object $t, int $n) => wayTranscript(wayUpload($t->owner, "r$n.ogg", 10, ['status' => SessionStatus::Completed]), TranscriptStatus::Completed, ['text' => 'words', 'completed_at' => now()])],
    'going up from a phone' => [fn (object $t, int $n) => Fx::session($t->owner, $t->device, ['title' => "p$n", 'status' => SessionStatus::Uploading])],
    'not transcribed' => [function (object $t, int $n) {
        $failed = Fx::session($t->owner, $t->device, ['title' => "f$n", 'status' => SessionStatus::Failed]);
        Fx::readyRecording($failed, "x$n");
        wayTranscript($failed, TranscriptStatus::Failed, ['error_code' => 'provider_timeout']);
    }],
    'given up after a week' => [fn (object $t, int $n) => Fx::session($t->owner, $t->device, ['title' => "g$n", 'status' => SessionStatus::Failed])],
]);

it('draws one that is ready beside others, and asks nothing more for each', function () {
    // Outside production a relation that was not loaded with the rest throws; in production it is a question for each.
    wayUpload($this->owner, 'Going.ogg', 4);
    foreach (['One', 'Two', 'Three'] as $name) {
        wayTranscript(wayUpload($this->owner, "$name.ogg", 10, ['status' => SessionStatus::Completed]), TranscriptStatus::Completed, ['text' => 'The first pallets leave on Monday.', 'completed_at' => now()]);
    }
    expect(wayFeed(Livewire::test(ListCaptureSessions::class)->html())['ended'])->toHaveCount(3);
});

it('shortens a long file name in its middle, and only a file name', function () {
    // The same as in tests/js/on-the-way-core.test.mjs.
    expect(OnTheWay::halves('WhatsApp Video 2027-01-01 at 09.14.22 (1)'))->toBe(['WhatsApp Video 2027-01-01 at ', '09.14.22 (1)'])
        ->and(OnTheWay::halves('WhatsApp Video 2027-01-01 at 09.14.22'))->toBe(['WhatsApp Video 2027-01-01 at ', '09.14.22'])
        ->and(OnTheWay::halves('AUD-20270101-WA00123456789012'))->toBe(['AUD-20270101-WA0012', '3456789012'])
        ->and(OnTheWay::halves('Interview'))->toBe(['Interview', ''])
        ->and(OnTheWay::halves('میٹنگ'.str_repeat('ا', 30))[1])->toBe('');

    $file = wayTranscript(wayUpload($this->owner, 'WhatsApp Video 2027-01-01 at 09.14.22 (1).mp4', 10, ['status' => SessionStatus::Failed]), TranscriptStatus::Failed, ['error_code' => 'provider_timeout']);
    $meeting = Fx::session($this->owner, $this->device, ['title' => 'Quarterly planning with the finance team 2027', 'status' => SessionStatus::Completed]);
    $rows = wayRows(Livewire::test(ListCaptureSessions::class)->html());
    expect($rows[(string) $file->id])->toContain('title="WhatsApp Video 2027-01-01 at 09.14.22 (1)"')->toContain('<span class="v2-name-tail">09.14.22 (1)</span>')
        ->and($rows[(string) $meeting->id])->toContain('Quarterly planning with the finance team 2027</span>')->not->toContain('v2-name-tail');
});

it('keeps the name a person gave a file on its way', function () {
    wayUpload($this->owner, 'rec_0001.ogg', 10, ['status' => SessionStatus::Processing, 'title' => 'Board call', 'title_by_person' => true]);

    expect(wayFeed(Livewire::test(ListCaptureSessions::class)->html())['items'][0]['name'])->toBe('Board call');
});

it('draws the ring and the line of a call on its way, with the numbers its time is worked out of', function () {
    $call = wayTranscript(Fx::session($this->owner, $this->device, ['title' => 'Being written out', 'status' => SessionStatus::Processing, 'duration_ms' => 300_000, 'language' => 'en']),
        TranscriptStatus::Processing, ['meta' => ['progress' => ['chunks_done' => 1, 'chunks_total' => 2]]]);

    $html = Livewire::test(ListCaptureSessions::class)->html();
    expect($html)->toContain('data-on-the-way-took="[]"');
    $row = wayRows($html)[(string) $call->id];
    expect($row)->toContain('is-way')->toContain('aria-valuenow="50"')->toContain('Transcribing… part 2 of 2')->toContain('data-ready-in');
    preg_match('/data-on-the-way="([^"]*)"/', $row, $m);
    expect(json_decode(html_entity_decode($m[1]), true))->toMatchArray(['step' => 'words', 'done' => 0.5, 'left' => null, 'ran' => 30, 'sound' => 5, 'plain' => true]);
});

it('says an empty circle where the server does not know how far it is', function () {
    $call = wayTranscript(Fx::session($this->owner, $this->device, ['title' => 'In one piece', 'status' => SessionStatus::Processing]), TranscriptStatus::Processing);

    expect(wayRows(Livewire::test(ListCaptureSessions::class)->html())[(string) $call->id])->toContain('v2-ring is-none')->toContain('Transcribing…')->not->toContain('role="progressbar"');
});

it('says what failed in human words, with one Try again that starts it again', function () {
    $failed = wayTranscript(Fx::session($this->owner, $this->device, ['title' => 'Call that failed', 'status' => SessionStatus::Failed]), TranscriptStatus::Failed, ['error_code' => 'provider_timeout']);
    Fx::readyRecording($failed, 'audio of the failed call');

    $page = Livewire::test(ListCaptureSessions::class);
    $row = wayRows($page->html())[(string) $failed->id];
    expect($row)->toContain('Transcription failed')->not->toContain('Failed · Retry')->and(substr_count($row, '>Try again<'))->toBe(1);
    // In Needs you too: no second button beside it.
    $needs = Livewire::withQueryParams(['tab' => 'needs_you'])->test(ListCaptureSessions::class);
    $needs->assertTableActionHidden('retryFailed', $failed)->assertTableActionVisible('deleteFailed', $failed);

    Queue::fake();
    $page->call('transcribeAgain', (string) $failed->id);
    Queue::assertPushed(TranscribeFinalJob::class, 1);
    expect($failed->finalTranscript()->first()->status)->toBe(TranscriptStatus::Pending);
});

it('offers no Try again where it cannot help, and the plan\'s limit is no fault', function (string $code, string $words, bool $danger) {
    $failed = wayTranscript(Fx::session($this->owner, $this->device, ['title' => 'Call that failed', 'status' => SessionStatus::Failed]), TranscriptStatus::Failed, ['error_code' => $code]);
    Fx::readyRecording($failed, 'audio of the failed call');

    $page = Livewire::test(ListCaptureSessions::class);
    $row = wayRows($page->html())[(string) $failed->id];
    expect(html_entity_decode($row, ENT_QUOTES))->toContain($words)->not->toContain('>Try again<')->and(str_contains($row, 'is-danger'))->toBe($danger);
    Queue::fake();
    $page->call('transcribeAgain', (string) $failed->id);
    Queue::assertNothingPushed();
})->with([
    'the month is used up' => ['budget_exceeded', 'This month\'s transcription limit was reached.', false],
    'no key' => ['needs_transcription_key', 'Transcription failed', true],
    'nothing heard' => ['no_audio', 'No audio', true],
]);

it('says the month\'s limit only in its month, and offers Try again once it can help', function () {
    Carbon::setTestNow(Carbon::parse('2027-01-31 18:30:00', 'UTC'));
    app(SettingsRepository::class)->set('display.timezone', 'Asia/Karachi');
    $failed = wayTranscript(Fx::session($this->owner, $this->device, ['title' => 'Over the limit', 'status' => SessionStatus::Failed]), TranscriptStatus::Failed, ['error_code' => 'budget_exceeded']);
    Fx::readyRecording($failed, 'audio of the call');
    $row = fn (): string => html_entity_decode(wayRows(Livewire::test(ListCaptureSessions::class)->html())[(string) $failed->id], ENT_QUOTES);
    expect($row())->toContain('This month\'s transcription limit was reached.')->not->toContain('data-try-again');

    // 1 February in the console's own time zone, where the month's minutes are counted: nothing was tried since.
    Carbon::setTestNow(Carbon::parse('2027-01-31 19:30:00', 'UTC'));
    expect($row())->not->toContain('This month')->toContain('No transcript yet')->toContain('data-try-again')->not->toContain('is-danger');
    app()->setLocale('ur');
    expect($row())->toContain('ابھی ٹرانسکرپٹ نہیں')->not->toContain('No transcript yet');
    app()->setLocale('en');
    Queue::fake();
    Livewire::test(ListCaptureSessions::class)->call('transcribeAgain', (string) $failed->id);
    Queue::assertPushed(TranscribeFinalJob::class);
});

it('tries again only the person\'s own recording', function () {
    $other = Fx::user();
    $failed = wayTranscript(Fx::session($other, null, ['title' => 'Not mine', 'status' => SessionStatus::Failed]), TranscriptStatus::Failed, ['error_code' => 'provider_timeout']);
    Fx::readyRecording($failed, 'audio');
    Queue::fake();
    Livewire::test(ListCaptureSessions::class)->call('transcribeAgain', (string) $failed->id);
    Queue::assertNothingPushed();
});

it('learns what a recording takes from the newest ones, in numbers only and once a day', function () {
    $made = fn (int $minutes, int $words, array $more = []) => wayTranscript(Fx::session($this->owner, $this->device, ['status' => SessionStatus::Completed, 'duration_ms' => $minutes * 60_000]),
        TranscriptStatus::Completed, $more + ['text' => 'Words', 'completed_at' => now()->subSeconds(1000 - $words)], 1000);
    $made(10, 120);
    $made(40, 400);
    $made(20, 200, ['edited_at' => now()]);
    $made(5, 0);
    Fx::transcript(Fx::session(Fx::user(), null, ['status' => SessionStatus::Completed, 'duration_ms' => 600_000]), 'Somebody else');

    $took = OnTheWay::took($this->owner->current_workspace_id, $this->owner->id);
    expect($took)->toBe([['sound' => 40.0, 'words' => 400.0, 'views' => 0.0], ['sound' => 10.0, 'words' => 120.0, 'views' => 0.0]]);

    DB::enableQueryLog();
    expect(OnTheWay::took($this->owner->current_workspace_id, $this->owner->id))->toBe($took);
    expect(collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'transcripts')))->toBeEmpty();
});

it('asks for the files on their way with the list\'s own quiet poll, and draws nothing while nothing changed', function () {
    $up = wayTranscript(wayUpload($this->owner, 'Interview.ogg', 10, ['status' => SessionStatus::Processing]), TranscriptStatus::Processing);
    $page = Livewire::test(ListCaptureSessions::class);
    expect($page->html())->toContain('data-v2-poll')->toContain('wire:poll.5s="v2Poll"')->and($page->get('v2Moving'))->toBe([(string) $up->id]);
    // Drawn again only when it moved.
    $page->call('v2Poll');
    expect($page->effects['html'] ?? null)->toBeNull();
    Carbon::setTestNow(now()->addSeconds(5));
    $up->finalTranscript()->first()->update(['meta' => ['progress' => ['chunks_done' => 1, 'chunks_total' => 2]]]);
    $page->call('v2Poll');
    expect($page->effects['html'] ?? null)->not->toBeNull();
});

it('offers an upload that stopped on the Upload page too, and keeps the classic page as it was', function () {
    $stopped = wayUpload($this->owner, 'Closed tab.ogg', 4);
    $html = (string) $this->get('/app/upload')->assertOk()->getContent();
    expect(wayFeed($html)['unfinished'][0]['id'])->toBe((string) $stopped->id)
        ->and($html)->toContain('elImporting(')->not->toContain('class="el-files"');

    app(InterfaceFlags::class)->setDesign($this->owner->fresh(), 'classic');
    $this->actingAs($this->owner->fresh(), 'web');
    expect((string) $this->get('/app/upload')->assertOk()->getContent())->toContain('class="el-files"')->not->toContain('elImporting(');
});

it('says on the recording\'s page what its row says, in one line of three steps', function () {
    $up = wayUpload($this->owner, 'WhatsApp Video 2027-01-01 at 09.14.22.mp4', 4);
    $html = Livewire::test(ViewCaptureSession::class, ['record' => $up->id])->html();
    expect($html)->toContain('data-recording-steps')->toContain('Uploading… 40%')->toContain('aria-valuenow="40"')->toContain('wire:poll.5s="refreshLiveStatus"')
        ->toContain('The transcript appears here when it is ready.')->toContain('wire:key="player-none"')->not->toContain('{!!')->not->toContain('Audio is not available')->not->toContain('This page updates by itself')->not->toContain('el-step-bar');
    expect(strip_tags($html))->toContain('Video · Web upload');

    $made = wayTranscript(wayUpload($this->owner, 'Interview.ogg', 10, ['status' => SessionStatus::Processing]), TranscriptStatus::Processing, ['meta' => ['progress' => ['chunks_done' => 1, 'chunks_total' => 3]]]);
    $html = Livewire::test(ViewCaptureSession::class, ['record' => $made->id])->html();
    expect($html)->toContain('data-step="upload" data-state="done"')->toContain('Transcribing… part 2 of 3')->toContain('data-step="improve" data-state="waiting"')->toContain('Notify me when ready');
    // Said once: no chip beside the title.
    expect(substr_count(strip_tags($html), 'Transcribing…'))->toBe(1);
});

it('says on the recording\'s page that an upload stopped, and where it goes on', function () {
    $up = wayUpload($this->owner, 'Closed tab.ogg', 4);
    DB::table('recordings')->where('capture_session_id', $up->id)->update(['updated_at' => now()->subMinutes(25)]);

    $html = Livewire::test(ViewCaptureSession::class, ['record' => $up->id])->html();
    expect($html)->toContain('Upload interrupted at 40%. Choose the same file again and it goes on from there.')->toMatch('/data-way-upload="[^"]+" data-quiet="1500"\s+data-stopped/')->toContain('href="'.url('/app/upload').'"');
    // A browser can't open the file again by itself: the button says what it asks for.
    expect($html)->toContain('data-way-again>Choose file</a>');
    // From right to left the number and its % stay together: without the translator's marks a browser draws "%40".
    app()->setLocale('ur');
    preg_match('~v2-steps-stopped.*?<span>(.*?)</span>~s', Livewire::test(ViewCaptureSession::class, ['record' => $up->id])->html(), $says);
    expect($says[1])->toContain("\u{2068}40%\u{2069}");
});

it('says on its page which tab has to stay open, and shows nothing that is not there yet', function () {
    $session = wayUpload($this->owner, 'Site visit.mp4', 4);
    $html = fn (): string => html_entity_decode(Livewire::test(ViewCaptureSession::class, ['record' => $session->id])->html(), ENT_QUOTES);
    // Leaving the page that sends a file stops it, so this page is always another tab than that one.
    expect($html())->toContain('It is still uploading in another tab. Keep that tab open.')->not->toContain('You can close this tab')
        ->not->toContain('Share links')->toContain('<p class="el-meta-line" x-show="d.segments.length">')->toMatch('~v2-steps-row.*?</ol>\s*(?:<!--.*?-->\s*)*<span class="v2-steps-when" data-ready-in>~s');

    wayTranscript($session, TranscriptStatus::Processing);
    $session->update(['status' => SessionStatus::Processing]);
    expect($html())->toContain('You can close this tab. The rest goes on by itself.')->not->toContain('another tab')->not->toContain('Share links');

    $session->finalTranscript()->first()->forceFill(['status' => TranscriptStatus::Completed, 'text' => 'Words', 'completed_at' => now()])->save();
    $session->update(['status' => SessionStatus::Completed]);
    expect($html())->not->toContain('You can close this tab')->toContain('Share links')->toContain('<p class="el-meta-line">');
});

it('keeps the steps\' place once the view is there, and asks for nothing more', function () {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $segments = array_map(fn (int $i): array => ['channel' => 1, 'speaker' => 'Me', 'start_ms' => $i * 1000, 'end_ms' => $i * 1000 + 900, 'text' => 'آپ کیسے ہیں'], range(0, 9));
    $session = wayTranscript(wayUpload($this->owner, 'Urdu call.ogg', 10, ['status' => SessionStatus::Completed, 'language' => 'ur']), TranscriptStatus::Completed, ['language' => 'ur', 'text' => 'x', 'segments' => $segments, 'completed_at' => now()]);
    $final = $session->finalTranscript()->first();
    $final->forceFill(['meta' => ['views' => ['status' => 'making', 'fingerprint' => TranscriptViews::fingerprint($final), 'started_at' => now()->toAtomString(), 'lines_done' => 6, 'lines_total' => 10]]])->save();

    $page = Livewire::test(ViewCaptureSession::class, ['record' => $session->id]);
    expect($page->html())->toContain('data-step="improve" data-state="active"')->toContain('Converting to Roman Urdu… 60%')->toContain('wire:poll.5s="refreshWork"')->not->toContain('el-improving-track');
    // In the Library it stands in the group until its view is there.
    expect(wayFeed(Livewire::test(ListCaptureSessions::class)->html())['items'][0])->toMatchArray(['step' => 'views', 'percent' => 60, 'done' => 0.6, 'line' => 'Converting to Roman Urdu… 60%']);

    $final->forceFill(['meta' => ['views' => ['status' => 'ready', 'fingerprint' => TranscriptViews::fingerprint($final), 'model' => 'x', 'made_at' => now()->toAtomString(), 'kept' => [],
        'roman' => array_fill_keys(array_map('strval', range(0, 9)), 'aap kaise hain'), 'urdu' => [], 'english' => []]]])->save();
    $page->call('refreshWork');
    expect($page->html())->toContain('data-step="improve" data-state="done"')->not->toContain('wire:poll');
});

it('sends files by the uploader of every design, and replaces none of its steps by a name of its own', function () {
    $uploader = (string) file_get_contents(resource_path('views/filament/library/uploader-script.blade.php'));
    $group = (string) file_get_contents(resource_path('views/filament/v2/importing-script.blade.php'));
    // The members of an object written twelve and sixteen columns in: "name:", "name(", "get name(", "async name(".
    $members = function (string $script, int $from): array {
        preg_match_all('/^ {12}(?:get |async )?([a-zA-Z]+)(?:\(|:)/m', substr($script, $from), $m);

        return array_values(array_unique($m[1]));
    };
    $steps = $members($uploader, (int) strpos($uploader, 'return (config) => ({'));
    $own = $members($group, (int) strpos($group, 'const own = {'));
    expect($steps)->toContain('open')->toContain('resume')->toContain('send')->toContain('finish')->toContain('retry')->toContain('cancel');
    // Each of these does the uploader's own step and notes what it learned; before open it looks whether the file is the
    // one it goes on with (on-the-way-core.cjs restOf), and sends nothing of any other.
    expect(array_values(array_intersect($own, $steps)))->toBe(['init', 'add', 'open', 'run', 'call', 'accept', 'failure']);
    foreach (['init', 'add', 'open', 'run', 'call', 'accept', 'failure'] as $step) {
        expect($group)->toContain("base.{$step}.call(this");
    }
});

it('has every word of it in Urdu', function () {
    app()->setLocale('en');
    $english = ImportingWords::all();
    app()->setLocale('ur');
    foreach (ImportingWords::all() as $key => $words) {
        expect($words)->not->toBe($english[$key], $key);
        preg_match_all('/:[a-z]+%?/', $english[$key], $gaps);
        foreach ($gaps[0] as $gap) {
            expect($words)->toContain($gap);
        }
    }
    foreach (['Transcribing… part :n of :total', 'from :name', 'Video', 'Transcription failed', 'Upload interrupted', 'The transcript appears here when it is ready.'] as $words) {
        expect(__($words))->not->toBe($words);
    }
});
