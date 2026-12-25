<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Enums\WorkspaceRole;
use App\Filament\Pages\Madad\OnTheScreen;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\Transcript;
use App\Models\User;
use App\Services\Madad\CallLines;
use App\Services\Madad\ComparedAfterCall;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| After a captioned call: each line as it stood on the screen beside the transcript (MA-12c), for the person whose recording
| it is and for nobody else. ScreenBesideBestTest checks what counts as a difference.
*/

require_once __DIR__.'/Support/madad_routes.php';

beforeEach(function (): void {
    config(['madad.open' => true]);
    madadFlag('md_window', true);
    $this->device = Fx::device();
    $this->person = $this->device->user;
    $this->call = besideCall($this->device);
    Filament::setCurrentPanel('app');
    $this->address = "/app/recordings/{$this->call->id}/captions";
});

/** One line as it stood on the screen. */
function besideLine(int $n, string $side, string $text, array $more = []): array
{
    return [...['id' => "{$side}-{$n}", 'side' => $side, 'n' => $n, 'rev' => 1, 'state' => 'clear', 'start_ms' => $n * 5000, 'end_ms' => $n * 5000 + 3000,
        'lang' => 'en', 'ears' => 2, 'heard' => ['text' => $text], 'shown' => ['text' => $text, 'from' => 'ear1'], 'facts' => []], ...$more];
}

/** A recording with three lines of captions, of which the transcript has two otherwise; [$rows] in place of the transcript, [$lines] of the captions. */
function besideCall(Device $device, ?array $rows = null, ?array $lines = null): CaptureSession
{
    $call = Fx::session($device->user, $device, ['workspace_id' => $device->workspace_id, 'title' => 'Budget call']);
    Fx::transcript($call, 'Captions.', TranscriptKind::Live);
    app(CallLines::class)->keep($call, (string) json_encode(['contract' => '1.3.0', 'lines' => $lines ?? [
        besideLine(1, 'them', 'Good morning MARKERSAME'),
        besideLine(2, 'them', 'The price is 15,000 riyals', ['translation' => ['lang' => 'ar', 'text' => 'السعر 15,000 ريال', 'state' => 'settled']]),
        besideLine(3, 'me', 'My team likes it'),
    ]]));
    Fx::transcript($call)->forceFill(['segments' => $rows ?? [
        ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 5200, 'end_ms' => 13100, 'text' => 'Good morning MARKERSAME. The price is 50,000 riyals.', 'words' => []],
        ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 15100, 'end_ms' => 18000, 'text' => 'My team loves it.', 'words' => []],
    ]])->save();

    return $call->refresh();
}

/** The words of a page without its tags and the invisible marks around a number, one space between them. */
function besideWords(string $html): string
{
    return trim((string) preg_replace(['/[\x{2066}-\x{2069}]/u', '/\s+/u'], ['', ' '], html_entity_decode(strip_tags((string) preg_replace('#<(style|script)\b.*?</\1>#s', '', $html)), ENT_QUOTES)));
}

it('says how many lines differ and shows only those, with every one behind one press', function (): void {
    $this->actingAs($this->person, 'web');
    $page = Livewire::test(OnTheScreen::class, ['recording' => $this->call->id])->assertOk();
    $words = besideWords($page->html());

    expect($words)->toContain('Different lines: 2 of 3')
        ->toContain('In 1 of them a number, a date, a name or a “not” is different, and the captions had shown it as sure.')
        ->toContain('The price is Different: 15,000 riyals')->toContain('The price is Different: 50,000 riyals')->toContain('السعر 15,000 ريال')
        ->toContain('My team Different: likes it')->toContain('Check this one: a number, a date, a name or a “not”.')
        ->not->toContain('MARKERSAME')
        ->and(substr_count($page->html(), 'data-note="fact"'))->toBe(1)
        // A press on the time opens the recording at that place.
        ->and(html_entity_decode($page->html()))->toMatch('#href="[^"]*/'.$this->call->id.'\?t=10000"[^>]*aria-label="Play from here, 0:10"#');

    $page->call('show', true);
    expect(besideWords($page->html()))->toContain('Good morning MARKERSAME')->toContain('Different lines: 2 of 3');
    $page->call('show', false);
    expect(besideWords($page->html()))->not->toContain('MARKERSAME');
});

it('says so when both are the same, and when no number is among what differs', function (): void {
    $this->actingAs($this->person, 'web');
    $of = fn (array $heard): string => besideWords(Livewire::test(OnTheScreen::class, ['recording' => besideCall($this->device, array_map(fn (array $row): array => ['channel' => $row[0], 'speaker' => $row[0] === 1 ? 'Me' : 'Client',
        'start_ms' => $row[1], 'end_ms' => $row[1] + 3000, 'text' => $row[2], 'words' => []], $heard))->id])->html());

    expect($of([[2, 5000, 'good morning markersame'], [2, 10000, 'the price is fifteen thousand riyals'], [1, 15000, 'my team likes it']]))
        ->toContain('The captions and the transcript say the same.')->not->toContain('Play the line to be sure')
        ->and($of([[2, 5000, 'good morning markersame'], [2, 10000, 'the price is fifteen thousand riyals'], [1, 15000, 'my team loves it']]))
        ->toContain('Different lines: 1 of 3')->toContain('No number, date, name or “not” is different that the captions had shown as sure.');
});

it('speaks Urdu, and names people as their recording does', function (): void {
    $this->call->forceFill(['speaker_names' => ['Client' => 'James']])->save();
    $this->actingAs($this->person, 'web');
    app()->setLocale('ur');
    $words = besideWords(Livewire::test(OnTheScreen::class, ['recording' => $this->call->id])->html());

    expect($words)->toContain('مختلف لائنیں: 3 میں سے 2')->toContain('اسکرین پر')->toContain('ٹرانسکرپٹ میں')->toContain('James')->toContain('آپ')
        ->not->toMatch('/Different|On the screen|In the transcript|Only different/');
});

it('reads each line in its own direction and language, whatever the hidden word before a difference is', function (): void {
    $this->actingAs($this->person, 'web');
    $page = function (string $locale): string {
        app()->setLocale($locale);
        $call = besideCall($this->device, [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 60_000, 'end_ms' => 62_000, 'text' => 'Only heard later', 'words' => []]], [
            besideLine(1, 'me', 'سنضيف الصور الجديدة', ['lang' => 'ar-SA', 'translation' => ['lang' => 'ur', 'text' => 'ہم نئی تصویریں لگا دیں گے۔', 'state' => 'settled']]),
            besideLine(2, 'me', 'ہم کل بات کریں گے۔', ['lang' => 'ur', 'translation' => ['lang' => 'en', 'text' => 'We talk tomorrow.', 'state' => 'settled']]),
        ]);

        // Without the comments that Livewire puts around each condition.
        return (string) preg_replace(['/<!--.*?-->/s', '/\s+/'], ['', ' '], Livewire::test(OnTheScreen::class, ['recording' => $call->id])->html());
    };

    // Every line here differs as a whole, so the word for a screen reader comes first in each of them.
    foreach (['en' => 'Different:', 'ur' => 'مختلف:'] as $locale => $hidden) {
        expect($page($locale))
            ->toMatch('#<p class="el-b-text" dir="rtl" lang="ar"><mark><span class="sr-only" lang="'.$locale.'">'.$hidden.' </span>سنضيف#u')
            ->toMatch('#<p class="el-b-text" dir="rtl" lang="ur"><mark>.{0,80}ہم کل#u')
            ->toMatch('#<p class="el-b-text" dir="ltr" lang="en"><mark>.{0,80}Only heard later#u')
            ->toMatch('#<p class="el-b-small" dir="rtl" lang="ur">ہم نئی#u')
            ->toMatch('#<p class="el-b-small" dir="ltr" lang="en">We talk#u');
    }
});

/** The page once the two are compared: the first look may start that. */
function besideChecked(CaptureSession $call): Testable
{
    app(ComparedAfterCall::class)->of($call);

    return Livewire::test(OnTheScreen::class, ['recording' => $call->id])->assertOk();
}

/** @return list<array<string, mixed>> the places still asked about */
function besideOpen(CaptureSession $call): array
{
    return app(ComparedAfterCall::class)->of($call->refresh())['points'];
}

it('asks first which number is right, and one tap answers it without a change to the transcript', function (string $right, string $said): void {
    $this->actingAs($this->person, 'web');
    $before = $this->call->finalTranscript()->firstOrFail()->segments;
    $page = besideChecked($this->call);
    [$point] = besideOpen($this->call);
    $list = fn (): string => besideWords((string) str($page->html())->betweenFirst('data-check', '</section>'));

    expect($list())->toContain('Which one is right? 1 place to listen to again. Press the one that is right.')
        ->toContain('Them Amount On the screen 15,000 riyals In the transcript 50,000 riyals Neither')
        ->and($page->html())->toContain("answer('{$point['id']}', 'neither')");

    $page->call('answer', $point['id'], $right);
    expect($list())->toContain('Everything here is checked')->toContain($said.' Undo')->not->toContain('15,000')
        ->and(besideOpen($this->call))->toBe([])
        ->and($this->call->finalTranscript()->firstOrFail()->segments)->toEqual($before);

    $page->call('takeBack', $point['id']);
    expect($list())->toContain('Which one is right?')->not->toContain('Undo')->and(besideOpen($this->call))->toHaveCount(1);
})->with([['screen', 'The captions were right'], ['transcript', 'The transcript was right'], ['neither', 'Neither was right']]);

it('puts a value on the page\'s side, whatever its own direction, and keeps an Urdu heading off the line under it', function (): void {
    $this->actingAs($this->person, 'web');

    expect(besideChecked($this->call)->html())->toContain('.el-beside .el-b-choice b { font-size: 1.125rem; line-height: 1.6; font-weight: 600; overflow-wrap: anywhere; text-align: left; }')
        ->toContain('[dir="rtl"] .el-beside .el-b-choice b { text-align: right; }')
        ->toContain('.el-beside .el-b-check h2:lang(ur) { margin-bottom: var(--space-3); }');
});

it('leaves an answer where its question stood, so the next question does not move under the pointer', function (): void {
    $this->actingAs($this->person, 'web');
    $heard = fn (int $n, string $text): array => ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 5000 * $n, 'end_ms' => 5000 * $n + 3000, 'text' => $text, 'words' => []];
    $call = besideCall($this->device, [$heard(1, 'The price is 50,000 riyals'), $heard(4, 'You pay 30% first')], [besideLine(1, 'them', 'The price is 15,000 riyals'), besideLine(4, 'them', 'You pay 20% first')]);
    $page = besideChecked($call);
    $places = function () use ($page): array {
        preg_match_all('#data-place="([^"]+)".*?</li>#s', $page->html(), $found, PREG_SET_ORDER);

        return array_map(fn (array $one): string => $one[1].(str_contains($one[0], 'takeBack(') ? ' answered' : ' asked'), $found);
    };
    [$first, $second] = array_column(besideOpen($call), 'id');
    expect($places())->toBe(["{$first} asked", "{$second} asked"]);

    $page->call('answer', $first, 'screen');
    expect($places())->toBe(["{$first} answered", "{$second} asked"]);
    $page->call('answer', $second, 'neither')->call('takeBack', $first);
    expect($places())->toBe(["{$first} asked", "{$second} answered"])->and(array_column(besideOpen($call), 'id'))->toBe([$first]);

    // Opened again, only what is still asked stands there.
    expect(Livewire::test(OnTheScreen::class, ['recording' => $call->id])->html())->toContain('data-place="'.$first.'"')->not->toContain('data-place="'.$second.'"');
});

it('says that a place has nothing on one side, and shows none of the list when nothing differs', function (): void {
    $this->actingAs($this->person, 'web');
    $lines = [besideLine(1, 'them', 'Good morning to you'), besideLine(2, 'them', 'The price is 15,000 riyals'), besideLine(3, 'me', 'My team likes it')];
    $heard = fn (array $texts): array => array_map(fn (string $text, int $n): array => ['channel' => $n === 2 ? 1 : 2, 'speaker' => $n === 2 ? 'Me' : 'Client', 'start_ms' => 5000 * ($n + 1), 'end_ms' => 5000 * ($n + 1) + 3000,
        'text' => $text, 'words' => []], $texts, array_keys($texts));

    expect(besideWords(besideChecked(besideCall($this->device, $heard(['Good morning to you', 'The price is 15,000 riyals', 'My team likes it at 5,000 riyals']), $lines))->html()))
        ->toContain('You Amount On the screen Nothing here In the transcript 5,000 riyals')
        ->and(besideChecked(besideCall($this->device, $heard(['Good morning to you', 'The price is fifteen thousand riyals', 'My team likes it']), $lines))->html())->not->toContain('data-check');
});

it('takes no answer from somebody who may only view, for a place that is gone, or with another word', function (): void {
    $this->actingAs($this->person, 'web');
    $page = besideChecked($this->call);
    [$point] = besideOpen($this->call);

    $page->call('answer', $point['id'], 'both')->assertNotFound();
    besideChecked($this->call)->call('takeBack', $point['id'])->assertNotFound();
    besideChecked($this->call)->call('answer', 'gone', 'screen')->assertNotified('This list was made anew meanwhile. Please look again.')->assertSet('answered', []);
    expect(besideOpen($this->call))->toHaveCount(1);

    $workspace = $this->person->currentWorkspace()->firstOrFail();
    app(Workspaces::class)->addMember($workspace, Fx::user(), WorkspaceRole::Owner);
    app(Workspaces::class)->setRole($workspace, $this->person, WorkspaceRole::Viewer);
    app()->forgetScopedInstances();
    $page = Livewire::test(OnTheScreen::class, ['recording' => $this->call->id])->assertOk()->call('answer', $point['id'], 'screen');
    $page->assertSet('answered', [])->assertNotified();
    expect(besideOpen($this->call))->toHaveCount(1);
});

it('keeps an answer on the page while it stands, also when somebody who may only view meanwhile takes it back', function (): void {
    $this->actingAs($this->person, 'web');
    $page = besideChecked($this->call);
    [$point] = besideOpen($this->call);
    $page->call('answer', $point['id'], 'screen');
    $workspace = $this->person->currentWorkspace()->firstOrFail();
    app(Workspaces::class)->addMember($workspace, Fx::user(), WorkspaceRole::Owner);
    app(Workspaces::class)->setRole($workspace, $this->person, WorkspaceRole::Viewer);
    app()->forgetScopedInstances();

    $page->call('takeBack', $point['id'])->assertNotified();
    expect(array_keys($page->get('answered')))->toBe([$point['id']])->and(besideOpen($this->call))->toBe([]);
});

it('lets an answer go when its place is gone, compared again meanwhile', function (): void {
    $this->actingAs($this->person, 'web');
    $page = besideChecked($this->call);
    [$point] = besideOpen($this->call);
    $page->call('answer', $point['id'], 'screen');
    $best = $this->call->finalTranscript()->firstOrFail();
    // Transcribed anew, and now it says what the captions said.
    $best->forceFill(['completed_at' => now()->subDay(),
        'segments' => array_map(static fn (array $one): array => ['text' => str_replace('50,000', '15,000', $one['text'])] + $one, $best->segments)])->save();
    expect(besideOpen($this->call))->toBe([]);
    app()->forgetScopedInstances();

    $page->call('takeBack', $point['id'])->assertNotified('This list was made anew meanwhile. Please look again.')->assertSet('answered', []);
});

it('keeps an answer out of the hands of a teammate, also with the page still open', function (): void {
    $this->actingAs($this->person, 'web');
    $page = besideChecked($this->call);
    [$point] = besideOpen($this->call);
    $mate = Fx::user();
    app(Workspaces::class)->addMember($workspace = $this->person->currentWorkspace()->firstOrFail(), $mate, WorkspaceRole::Admin);
    app(Workspaces::class)->switchTo($mate, $workspace);
    $this->actingAs($mate->refresh(), 'web');

    $page->call('answer', $point['id'], 'screen')->assertNotFound();
    expect(besideOpen($this->call))->toHaveCount(1);
});

it('waits for the transcript, and draws a long call in steps', function (): void {
    $this->actingAs($this->person, 'web');
    $best = $this->call->finalTranscript()->firstOrFail();
    $best->forceFill(['status' => TranscriptStatus::Processing])->save();
    expect(besideWords(Livewire::test(OnTheScreen::class, ['recording' => $this->call->id])->html()))->toContain('The transcript is not ready yet.')->not->toContain('15,000');

    $rows = array_map(fn (int $n): array => ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 60_000 + $n * 20_000, 'end_ms' => 62_000 + $n * 20_000, 'text' => 'Never on the screen', 'words' => []], range(1, OnTheScreen::STEP + 30));
    $best->forceFill(['status' => TranscriptStatus::Completed, 'segments' => $rows])->save();
    $page = Livewire::test(OnTheScreen::class, ['recording' => $this->call->id]);
    expect(substr_count($page->html(), 'class="el-b-row"'))->toBe(OnTheScreen::STEP)->and($page->html())->toContain('Show more');
    $page->call('more');
    expect(substr_count($page->html(), 'class="el-b-row"'))->toBe(OnTheScreen::STEP + 33)->and($page->html())->not->toContain('Show more');
});

it('is there for its own person alone: for everybody else it is an unknown address', function (): void {
    $unknown = '/app/recordings/'.str()->ulid().'/captions';
    $this->get($this->address)->assertRedirect();

    $mate = Fx::user();
    $workspace = $this->person->currentWorkspace()->firstOrFail();
    app(Workspaces::class)->addMember($workspace, $mate, WorkspaceRole::Admin);
    app(Workspaces::class)->switchTo($mate, $workspace);
    $elsewhere = Fx::superAdmin();
    foreach ([$mate->refresh(), $elsewhere] as $person) {
        $this->actingAs($person, 'web');
        $this->get($unknown)->assertNotFound();
        $this->get($this->address)->assertNotFound()->assertDontSee('MARKERSAME')->assertDontSee('15,000');
        app('auth')->forgetGuards();
    }

    // Their own recording, read from another workspace of theirs.
    $team = app(Workspaces::class)->createFor($this->person, 'Second');
    app(Workspaces::class)->switchTo($this->person->refresh(), $team);
    $this->actingAs($this->person->refresh(), 'web');
    $this->get($this->address)->assertNotFound();
    app(Workspaces::class)->switchTo($this->person, $workspace);
    $this->actingAs($this->person->refresh(), 'web');
    $this->get($this->address)->assertOk();
});

it('is not there while the door is shut, the window is off, nothing was kept or the recording is in Trash', function (): void {
    $this->actingAs($this->person, 'web');
    $open = Livewire::test(OnTheScreen::class, ['recording' => $this->call->id])->assertOk();
    config(['madad.open' => false]);
    $this->get($this->address)->assertNotFound();
    $open->call('show', true)->assertNotFound(); // also for a page that stood open
    config(['madad.open' => true]);
    madadFlag('md_window', false);
    $this->get($this->address)->assertNotFound();
    madadFlag('md_window', true);
    $this->get($this->address)->assertOk();

    $bare = Fx::session($this->person, $this->device, ['workspace_id' => $this->device->workspace_id]);
    Fx::transcript($bare, 'Captions.', TranscriptKind::Live);
    Fx::transcript($bare);
    $this->get("/app/recordings/{$bare->id}/captions")->assertNotFound();
    $this->call->delete();
    $this->get($this->address)->assertNotFound();
});

it('is never kept by the browser, and no word of the call goes into its title, its state or a log', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.json_encode($event->context);
    });
    $this->actingAs($this->person, 'web');
    $answer = $this->get($this->address)->assertOk()->assertSee('15,000');
    preg_match('#<title>(.*?)</title>#s', (string) $answer->getContent(), $title);
    preg_match_all('#wire:snapshot="([^"]*)"#', (string) $answer->getContent(), $state);

    expect($answer->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and(html_entity_decode(trim($title[1])))->toContain('Captions and transcript')->not->toContain('Budget call')
        ->and($state[1])->not->toBeEmpty()->and(implode('', $state[1]))->not->toContain('15,000')->not->toContain('likes')
        ->and(implode('', $logged))->not->toContain('15,000')->not->toContain('MARKERSAME');

    // Nor after an answer, which the page's state holds.
    $page = besideChecked($this->call);
    $page->call('answer', besideOpen($this->call)[0]['id'], 'screen');
    expect($page->get('answered'))->toHaveCount(1)
        ->and((string) json_encode($page->snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->not->toContain('15,000')->not->toContain('50,000')->not->toContain('riyals')
        ->and(implode('', $logged))->not->toContain('15,000')->not->toContain('50,000');
});

it('stands in the menu of its recording exactly when it opens', function (): void {
    $this->actingAs(User::query()->findOrFail($this->person->id), 'web');
    $menu = fn (CaptureSession $call) => Livewire::test(ViewCaptureSession::class, ['record' => $call->id]);
    $menu($this->call)->assertActionVisible('captions')->assertActionHasUrl('captions', OnTheScreen::getUrl(['recording' => $this->call->id]));

    $this->call->finalTranscript()->firstOrFail()->forceFill(['status' => TranscriptStatus::Failed])->save();
    $menu($this->call)->assertActionHidden('captions');
    $bare = Fx::session($this->person, $this->device, ['workspace_id' => $this->device->workspace_id]);
    Fx::transcript($bare);
    $menu($bare)->assertActionHidden('captions');

    // With the door shut the page of a recording asks nothing about it.
    config(['madad.open' => false]);
    DB::enableQueryLog();
    $menu($this->call)->assertActionHidden('captions');
    expect(json_encode(DB::getQueryLog()))->not->toContain('transcript_line_records');
});

it('changes nothing: the records and the transcript are as they were', function (): void {
    // One thing alone is kept by looking: the places to check, beside the words and without one of them. The recording itself
    // stays as it was, so the apps do not fetch it again.
    $kept = fn (array $words): array => [...$words, 'updated_at' => null, 'meta' => array_diff_key((array) json_decode($words['meta'] ?? '[]', true), ['to_confirm' => true])];
    $before = fn (): array => [DB::table('transcript_line_records')->get()->toArray(), DB::table('capture_sessions')->orderBy('id')->get()->toArray(),
        Transcript::query()->orderBy('id')->get()->map->getRawOriginal()->map($kept)->all()];
    $was = $before();
    $this->actingAs($this->person, 'web');
    Livewire::test(OnTheScreen::class, ['recording' => $this->call->id])->call('show', true)->call('more');
    expect($before())->toEqual($was)->and(File::get(app_path('Filament/Pages/Madad/OnTheScreen.php')))->not->toMatch('/->(save|update|create|delete)\(/');
});
