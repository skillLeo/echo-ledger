<?php

declare(strict_types=1);

use App\Enums\TranscriptStatus;
use App\Filament\Pages\Activity;
use App\Filament\Pages\Search;
use App\Filament\Pages\SharedWithMe;
use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Support\SettingsContext;
use App\Livewire\Shell\Sidebar;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\User;
use App\Services\ActivityFeed;
use App\Services\Projects\FilingRules;
use App\Services\Sharing\RequestLinks;
use App\Services\Sharing\Teammates;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * A project's page follows the Library live (docs: owner's report of 24 Dec 2026): what is imported, recorded,
 * filed by a rule, moved in or away, trashed or sent through a request link shows on the open page, with the
 * Library's own rows, its live status, the header's and the tabs' counts, the All projects cards and the sidebar,
 * through the one live source (App\Filament\Support\LiveList, filament.v2.live-watch). In the new design and classic.
 */

require_once __DIR__.'/Support/parity_world.php';

beforeEach(function () {
    [$this->owner] = webParityWorld();
    $this->project = Fx::client($this->owner, 'Omar Jamaica Client');
    $this->other = Fx::client($this->owner, 'Courier Co');
    foreach (['Kickoff call', 'Pricing call', 'Samples review'] as $i => $title) {
        Fx::session($this->owner, null, ['title' => $title, 'client_id' => $this->project->id, 'started_at' => Carbon::parse('2026-11-16 09:00')->addHours($i)]);
    }
});

/** The project's page as the person has it open, on [$tab], in the new design or classic. */
function liveProject(object $test, string $tab = 'recordings', bool $v2 = true): Testable
{
    webParityDesign($v2);
    app('auth')->forgetGuards();
    SettingsContext::forget();
    $test->actingAs($test->owner->fresh(), 'web');

    return Livewire::test(ViewClient::class, ['record' => $test->project->id])->call('setTab', $tab);
}

/** A recording of the owner's, made now (as an import, a call or another device would make it). */
function liveRecording(User $owner, string $title, ?Client $project, array $attributes = []): CaptureSession
{
    Carbon::setTestNow(now()->addSeconds(5));

    return Fx::session($owner, null, ['title' => $title, 'client_id' => $project?->id, 'started_at' => now()] + $attributes);
}

it('shows a recording filed into the open project at once, highlighted, with the header and the tab counted again', function (bool $v2) {
    $page = liveProject($this, 'recordings', $v2);
    expect($page->html())->not->toContain('Board meeting')->toContain('3 recordings')
        ->and($page->get('liveStamp'))->not->toBe('');

    $made = liveRecording($this->owner, 'Board meeting', $this->project);
    $html = $page->call('liveCheck')->assertDispatched(Sidebar::LIVE_EVENT)->html();

    expect($html)->toContain('Board meeting')->toContain('4 recordings')
        ->and($html)->toMatch('~<li[^>]*el-row-new[^>]*wire:key="client-recording-'.$made->id.'"[^>]*data-new~s')
        // Only the new row is highlighted; the three it already showed are not.
        ->and(substr_count($html, 'data-new'))->toBe(1);
})->with(['new design' => true, 'classic' => false]);

it('draws nothing again while nothing changed, and tells the sidebar nothing', function () {
    $page = liveProject($this);
    $stamp = $page->get('liveStamp');

    $page->call('liveCheck')->assertNotDispatched(Sidebar::LIVE_EVENT);

    expect($page->get('liveStamp'))->toBe($stamp);
});

it('takes a recording away at once when it is moved to another project or trashed', function () {
    $page = liveProject($this);
    $pricing = CaptureSession::query()->where('title', 'Pricing call')->firstOrFail();
    $kickoff = CaptureSession::query()->where('title', 'Kickoff call')->firstOrFail();

    Carbon::setTestNow(now()->addSeconds(5));
    $pricing->update(['client_id' => $this->other->id]);
    $html = $page->call('liveCheck')->html();
    expect($html)->not->toContain('Pricing call')->toContain('2 recordings');

    Carbon::setTestNow(now()->addSeconds(5));
    $kickoff->delete();
    expect($page->call('liveCheck')->html())->not->toContain('Kickoff call')->toContain('1 recording');
});

it('shows one moved in from another project, filed by a rule, or arriving from a request link', function () {
    $page = liveProject($this);

    $moved = liveRecording($this->owner, 'Courier pickup', $this->other);
    $moved->update(['client_id' => $this->project->id]);
    expect($page->call('liveCheck')->html())->toContain('Courier pickup');

    app(FilingRules::class)->add($this->project, 'title', 'jamaica');
    $filed = liveRecording($this->owner, 'Jamaica follow-up', null);
    expect(app(FilingRules::class)->apply($filed))->toBeTrue()
        ->and($page->call('liveCheck')->html())->toContain('Jamaica follow-up');

    $link = app(RequestLinks::class)->create((int) $this->owner->current_workspace_id, $this->owner->id, $this->project, 'Send me the voice note', null, 5, 50)['link'];
    Carbon::setTestNow(now()->addSeconds(5));
    app(RequestLinks::class)->start($link, ['name' => 'Omar voice note.m4a', 'size' => 4096, 'sha256' => str_repeat('a', 64), 'type' => 'audio/mp4']);
    expect($page->call('liveCheck')->html())->toContain('Omar voice note');
});

it('follows a row\'s status as the Library does, checking as often as the Library while one is moving', function () {
    $page = liveProject($this);
    expect($page->html())->toContain('data-live-watch="10s"')->not->toContain('wire:poll');

    $call = liveRecording($this->owner, 'Live status call', $this->project);
    $transcript = Fx::transcript($call);
    $transcript->forceFill(['status' => TranscriptStatus::Processing])->save();
    $moving = $page->call('liveCheck')->html();
    expect($moving)->toContain('Live status call')->toContain('data-live-watch="5s"')->not->toContain('wire:poll');

    Carbon::setTestNow(now()->addSeconds(5));
    $transcript->forceFill(['status' => TranscriptStatus::Completed])->save();
    expect($page->call('liveCheck')->html())->toContain('data-live-watch="10s"');
});

it('reads no transcript\'s lines on a quiet check, only the rows\' status columns', function () {
    $page = liveProject($this);
    $call = liveRecording($this->owner, 'Long call', $this->project);
    Fx::transcript($call)->forceFill(['status' => TranscriptStatus::Processing])->save();
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    $page->call('liveCheck');

    // The queries read from transcripts themselves (their first table), never a transcript's whole text or lines.
    $transcripts = array_values(array_filter($sql, fn (string $q): bool => preg_match('/^\s*select\b.*?\bfrom\s+[`"]?(\w+)/is', $q, $m) === 1 && $m[1] === 'transcripts'));
    expect($transcripts)->not->toBe([])
        ->and(array_values(array_filter($transcripts, fn (string $q): bool => preg_match('/select \*|[`"]transcripts[`"]\.\*|[`"](segments|text)[`"]/i', $q) === 1)))->toBe([]);
});

it('draws the Library\'s own row for a recording, the same in the project as in the Library', function () {
    $page = liveProject($this);
    $session = CaptureSession::query()->where('title', 'Samples review')->firstOrFail();
    $library = Livewire::test(ListCaptureSessions::class)->html();
    $row = fn (string $html): string => preg_match('~<div class="v2-lib-row" data-recording="'.$session->id.'".*?<span class="v2-row-value">.*?</span>\s*</div>~s', $html, $m) === 1 ? $m[0] : '';

    expect($row($page->html()))->not->toBe('')->toBe($row($library));
});

it('shows a file added to the project on its Files tab at once', function () {
    $page = liveProject($this, 'files');
    Carbon::setTestNow(now()->addSeconds(5));
    ClientFile::query()->create(['client_id' => $this->project->id, 'workspace_id' => $this->project->workspace_id, 'user_id' => $this->owner->id,
        'name' => 'Rate card.pdf', 'mime' => 'application/pdf', 'size_bytes' => 2048, 'status' => 'ready']);

    expect($page->call('liveCheck')->html())->toContain('Rate card.pdf')->toContain('data-new');
});

it('watches on focus, when the tab is shown again and when the Library changed, quietly', function () {
    $html = liveProject($this)->html();

    expect($html)->toContain('data-live-watch')->toContain('x-on:focus.window.debounce.300ms="$wire.liveCheck()"')
        ->toContain('x-on:visibilitychange.document.debounce.300ms')->toContain('x-on:el-library-changed.window.debounce.400ms="$wire.liveCheck()"')
        // Its timer asks nothing while the tab is hidden (a browser only slows wire:poll there), at the pace drawn last.
        ->toContain('if (document.hidden || Date.now() - this.last < (parseInt(this.$el.dataset.liveWatch, 10) || 10) * 1000) return;')
        ->toContain('destroy() { clearInterval(this.timer) }')->not->toContain('wire:poll');
});

it('counts the All projects cards again when a recording is filed elsewhere', function () {
    webParityDesign(true);
    $this->actingAs($this->owner->fresh(), 'web');
    $list = Livewire::test(ListClients::class);
    expect($list->html())->toContain('data-live-watch');
    $stamp = $list->get('liveStamp');

    liveRecording($this->owner, 'Fourth call', $this->project);

    expect($list->call('liveCheck')->assertDispatched(Sidebar::LIVE_EVENT)->get('liveStamp'))->not->toBe($stamp);
});

it('shows a recording from another device in the open Library without a reload', function () {
    webParityDesign(true);
    $this->actingAs($this->owner->fresh(), 'web');
    $library = Livewire::test(ListCaptureSessions::class);
    expect($library->html())->toContain('data-live-watch')->not->toContain('Recorded on the phone');

    liveRecording($this->owner, 'Recorded on the phone', null);

    expect($library->call('liveCheck')->html())->toContain('Recorded on the phone');
});

it('sends a row\'s quick filter to the Library, showing this project\'s recordings from that source', function () {
    $page = liveProject($this);

    $page->call('quickFilter', 'source', 'voice_note')->assertRedirectContains('f%5Bproject%5D%5Bvalues%5D%5B0%5D='.$this->project->id);
    liveProject($this)->call('quickFilter', 'project', 'x')->assertNoRedirect();
});

it('pins a row from the project as from the Library', function () {
    $session = CaptureSession::query()->where('title', 'Kickoff call')->firstOrFail();

    liveProject($this)->call('togglePin', (string) $session->id);

    expect($session->fresh()?->pinned)->toBeTrue();
});

it('lets the sidebar count again when a list page saw the Library change', function () {
    webParityDesign(true);
    $this->actingAs($this->owner->fresh(), 'web');

    Livewire::test(Sidebar::class)->dispatch(Sidebar::LIVE_EVENT)->assertOk();
});

it('shows a new notice on the open Activity page without a reload', function () {
    webParityDesign(true);
    $this->actingAs($this->owner->fresh(), 'web');
    $activity = Livewire::test(Activity::class);
    expect($activity->html())->toContain('data-live-watch')->not->toContain('Board meeting is ready');

    Carbon::setTestNow(now()->addSeconds(5));
    app(ActivityFeed::class)->post($this->owner, 'transcript_ready', 'Board meeting is ready', 'Open it to read it.', null, 'heroicon-o-check-circle');

    expect($activity->call('liveCheck')->html())->toContain('Board meeting is ready');
});

it('shows something a teammate sends on the open Shared with me page without a reload', function () {
    webParityDesign(true);
    $mate = User::query()->where('email', 'sana@qureshi-textiles.example')->firstOrFail();
    $this->actingAs($this->owner->fresh(), 'web');
    $shared = Livewire::test(SharedWithMe::class);
    expect($shared->html())->toContain('data-live-watch')->not->toContain('Swatch approvals');

    Carbon::setTestNow(now()->addSeconds(5));
    $sent = Fx::session($mate, null, ['title' => 'Swatch approvals', 'workspace_id' => $this->owner->current_workspace_id]);
    app(Teammates::class)->send($mate, $sent, [$this->owner->email], null);

    expect($shared->call('liveCheck')->html())->toContain('Swatch approvals');
});

it('keeps open search results in step with the Library: a title changed elsewhere shows', function () {
    webParityDesign(true);
    $this->actingAs($this->owner->fresh(), 'web');
    $search = Livewire::test(Search::class, ['query' => 'call']);
    expect($search->html())->toContain('data-live-watch')->toContain('Pricing call');

    Carbon::setTestNow(now()->addSeconds(5));
    CaptureSession::query()->where('title', 'Pricing call')->firstOrFail()->update(['title' => 'Pricing call with Omar']);

    expect($search->call('liveCheck')->html())->toContain('Pricing call with Omar');
});
