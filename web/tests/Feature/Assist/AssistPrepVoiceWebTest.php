<?php

declare(strict_types=1);

use App\Exceptions\ApiError;
use App\Filament\Pages\LiveAssist\AssistPrepPage;
use App\Filament\Support\SettingsContext;
use App\Http\Middleware\SecurityHeaders;
use App\Models\AssistPrep;
use App\Models\Device;
use App\Models\UsageLedgerEntry;
use App\Services\Assist\AssistPrepWork;
use App\Services\Assist\PrepLimits;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/Support/assist_helpers.php';
require_once __DIR__.'/Support/prep_helpers.php';

/*
 * Get ready's microphone on the web (PARITY row 89, behind ca_prep_v2 as on the desktop): a voice note for a box and a
 * quick question's spoken answer, recorded in the browser and heard by the server as the apps' are (its type from its
 * bytes, its length decoded there, the prep's and the month's voice notes, the minutes). The Get ready page alone may use
 * the microphone, of this site only; every other page keeps it off.
 */

beforeEach(function () {
    assistRelaySetUp();
    Filament::setCurrentPanel('app');
    Storage::fake('recordings');
});

/** [$device]'s person signed in, with ca_prep_v2 [$on] for them, and a prep of [$type] of theirs. */
function prepVoiceOf(Device $device, bool $on = true, string $type = 'interview'): AssistPrep
{
    $user = $device->user->fresh();
    app(InterfaceFlags::class)->set('ca_prep_v2', false, 0, [], $on ? [$user->id] : [], null);
    test()->actingAs($user, 'web');

    return AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $user->id, 'meeting_type' => $type,
        'title' => 'Sales role', 'hint_level' => 'full', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft']);
}

/** [$prep] with a ready result that asks one quick question. */
function prepVoiceAsks(AssistPrep $prep): AssistPrep
{
    app(AssistPrepWork::class)->addText($prep, 'cv', 'I sold textiles to 40 shops.');
    $prep->refresh()->forceFill(['prep_status' => 'ready', 'prep_items_version' => $prep->items_version,
        'prep_result' => [...prepInterviewResult(), 'missing_info' => [['question' => 'What is your notice period?']]]])->save();

    return $prep->refresh();
}

describe('the microphone, on this one page', function () {
    it('lets the Get ready page use the microphone of this site, and no other page', function () {
        fakePrepAi();
        $device = assistPerson('pro');
        $prep = prepVoiceOf($device);
        $policy = fn (string $url): string => (string) $this->get($url)->headers->get('Permissions-Policy');

        expect($policy(AssistPrepPage::getUrl(['prep' => $prep->id])))->toBe(SecurityHeaders::MICROPHONE_POLICY)
            ->and(SecurityHeaders::MICROPHONE_POLICY)->toContain('microphone=(self)')->toContain('camera=()')->toContain('display-capture=()')
            // The same route for someone else's prep (a 404), the preps around it and the rest of the console: off.
            ->and($policy('/app/live-assist/preps/01HZZZZZZZZZZZZZZZZZZZZZZZ'))->toBe(SecurityHeaders::PERMISSIONS_POLICY)
            ->and($policy('/app/live-assist/preps'))->toBe(SecurityHeaders::PERMISSIONS_POLICY)
            ->and($policy('/app/live-assist/sessions'))->toBe(SecurityHeaders::PERMISSIONS_POLICY)
            ->and($policy('/app'))->toBe(SecurityHeaders::PERMISSIONS_POLICY)
            ->and($policy('/app/login'))->toBe(SecurityHeaders::PERMISSIONS_POLICY)
            ->and($policy('/'))->toBe(SecurityHeaders::PERMISSIONS_POLICY);
    });

    it('names exactly the two pages that record, by their whole names', function () {
        $named = collect(Route::getRoutes()->getRoutes())->filter(function (Illuminate\Routing\Route $route): bool {
            $request = Request::create('/'.ltrim($route->uri(), '/'));
            $request->setRouteResolver(fn () => $route);

            return SecurityHeaders::recordsHere($request);
        })->map(fn (Illuminate\Routing\Route $route): ?string => $route->getName())->values()->all();

        expect($named)->toBe([AssistPrepPage::getRouteName(Filament::getPanel('app'))])
            // The other one is "Say it" on a page after a call, which is there only when Madad is open (PageVoiceTest).
            ->and(SecurityHeaders::MICROPHONE_ROUTES)->toBe(['filament.app.pages.live-assist.prep', 'public.madad.agreement.voice']);
        // A request that isn't routed (yet) never gets it.
        expect(SecurityHeaders::recordsHere(Request::create('/app/live-assist/preps/x')))->toBeFalse();
    });
});

describe('a voice note', function () {
    it('adds a voice note recorded here as a bubble, counts its minutes and one of the prep\'s, and keeps no audio', function () {
        fakePrepAi();
        $voice = fakePrepVoice();
        $device = assistPerson('pro');
        $prep = prepVoiceOf($device);
        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
            ->assertSeeHtml('window.elPrepVoiceScript')->assertSeeHtml('aria-label="Voice note"')->assertSeeHtml('voiceNotes.cv')
            ->set('voiceNotes.cv', prepAudio('voice-note.webm', 'opus bytes'))
            ->assertSet('voiceNotes.cv', null)->assertSee('Qureshi Textiles')->assertSee('1 of 10 voice notes');

        $item = $prep->items()->sole();
        expect($item->only(['section', 'kind', 'status', 'duration_ms', 'language']))
            ->toBe(['section' => 'cv', 'kind' => 'voice', 'status' => 'ready', 'duration_ms' => 60000, 'language' => 'roman_ur'])
            ->and($item->path)->toBeNull()
            ->and($prep->fresh()->voice_notes_added)->toBe(1)
            ->and(app(PrepLimits::class)->voiceNotesThisMonth($device->user_id))->toBe(1)
            ->and($voice->paths)->toHaveCount(1)->and(file_exists($voice->paths[0]))->toBeFalse('the audio is gone')
            ->and(Storage::disk('recordings')->allFiles())->toBe([]);
        $row = UsageLedgerEntry::query()->withoutGlobalScopes()->where('report_id', 'prep-voice/'.$item->id)->sole();
        expect($row->use_case)->toBe('voice_note')->and($row->billed_ms)->toBe(42000)->and($row->user_id)->toBe($device->user_id)->and($row->device_id)->toBeNull();

        // Its words can be fixed, as a typed message's.
        $page->assertSeeHtml("mountAction('editItem', { item: '{$item->id}' })");
    });

    it('says what the server found: not audio, too long, a box that isn\'t this prep\'s, a recording too large for the console', function () {
        fakePrepAi();
        fakePrepVoice();
        $device = assistPerson('pro');
        $prep = prepVoiceOf($device);
        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
            ->set('voiceNotes.cv', UploadedFile::fake()->createWithContent('voice-note.webm', 'not audio at all'))
            ->assertNotified('I couldn\'t hear this voice note. Try again.')
            ->set('voiceNotes.job', prepAudio('voice-note.webm', 'LONG'))->assertNotified('Voice notes can be up to 3:00.')
            ->set('voiceNotes.my_work', prepAudio())
            ->call('_uploadErrored', 'voiceNotes.cv', null, false)->assertNotified('Voice notes can be up to 3:00.');
        expect($prep->items()->count())->toBe(0)->and($prep->fresh()->voice_notes_added)->toBe(0);

        // The browser's length is never asked for: the server decodes it (the fake hears 60 s however it is named).
        $page->set('voiceNotes.cv', prepAudio('3-seconds.webm'));
        expect($prep->items()->sole()->duration_ms)->toBe(60000);
    });

    it('keeps to the plan: Free takes three voice notes a prep, and the microphone says so once they are used', function () {
        fakePrepAi();
        fakePrepVoice();
        $device = assistPerson('free');
        $prep = prepVoiceOf($device);
        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id]);
        foreach (['a', 'b', 'c'] as $n) {
            $page->set('voiceNotes.cv', prepAudio("{$n}.webm"));
        }
        $page->assertSee('3 of 3 voice notes')->assertSeeHtml('title="This prep takes 3 voice notes."')
            // Off before recording: Alpine's binding, which replaces the server's disabled, says so too.
            ->assertSeeHtml('x-bind:disabled="true || state !== \'idle\' || $store.elVoice.on"')
            // Sent anyway (an old page): refused with the plan's number, nothing heard.
            ->set('voiceNotes.cv', prepAudio('d.webm'))->assertNotified('This prep takes 3 voice notes.');
        expect($prep->items()->count())->toBe(3);
    });

    it('keeps the mic on while the prep takes more voice notes', function () {
        fakePrepAi();
        fakePrepVoice();
        $prep = prepVoiceOf(assistPerson('free'));
        Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
            ->assertSeeHtml('x-bind:disabled="false || state !== \'idle\' || $store.elVoice.on"')
            ->assertDontSeeHtml('title="This prep takes 3 voice notes."');
    });

    it('says a voice note recorded before the server stopped hearing them is lost, never drops it without a word', function () {
        fakePrepAi();
        $voice = fakePrepVoice();
        $prep = prepVoiceOf(assistPerson('pro'));
        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])->assertSeeHtml('elPrepVoice');
        $voice->works = false;
        $page->set('voiceNotes.cv', prepAudio())->assertNotified('Voice notes are not set up on the server yet.')
            ->assertNotNotified('Get ready isn’t set up on the server yet.')->assertDontSeeHtml('elPrepVoice');
        expect($prep->items()->count())->toBe(0)->and($voice->paths)->toBe([])
            ->and(__('Voice notes are not set up on the server yet.', locale: 'ur'))->toMatch('/\p{Arabic}/u');
    });

    it('takes a few a minute, as an upload does', function () {
        fakePrepAi();
        fakePrepVoice();
        config(['assist_prep.per_minute.upload' => 1]);
        $device = assistPerson('pro');
        $prep = prepVoiceOf($device);
        Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
            ->set('voiceNotes.cv', prepAudio('a.webm'))->set('voiceNotes.cv', prepAudio('b.webm'))
            ->assertNotified('Too many at once. Wait a minute, then try again.');
        expect($prep->items()->count())->toBe(1);
    });

    it('shows no microphone, and hears nothing, while ca_prep_v2 is off or the server can\'t hear voice notes', function () {
        fakePrepAi();
        $voice = fakePrepVoice();
        $device = assistPerson('pro');
        $prep = prepVoiceOf($device, false);
        Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
            ->assertDontSeeHtml('elPrepVoice')->assertDontSee('voice notes')
            ->set('voiceNotes.cv', prepAudio());
        expect($prep->items()->count())->toBe(0);

        $on = prepVoiceOf($device);
        $voice->works = false;
        Livewire::test(AssistPrepPage::class, ['prep' => $on->id])
            ->assertDontSeeHtml('elPrepVoice')->set('voiceNotes.cv', prepAudio());
        expect($on->items()->count())->toBe(0)->and($voice->paths)->toBe([]);
    });
});

describe('a spoken answer', function () {
    it('puts a quick question\'s spoken words after what was typed, to read first; nothing is added to the prep', function () {
        fakePrepAi();
        $voice = fakePrepVoice();
        $voice->heard = 'One month.';
        $device = assistPerson('pro');
        $prep = prepVoiceAsks(prepVoiceOf($device));
        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
            ->assertSeeHtml('aria-label="Answer by speaking: What is your notice period?"')->assertSeeHtml('spoken.0')
            ->set('quick.0', 'Notice:')->set('spoken.0', prepAudio('answer.webm'))
            ->assertSet('quick.0', 'Notice: One month.')->assertSet('spoken.0', null);
        expect($prep->items()->count())->toBe(1)->and($prep->fresh()->voice_notes_added)->toBe(0)
            ->and(app(PrepLimits::class)->voiceNotesThisMonth($device->user_id))->toBe(1);

        // Then Add puts it in the notes box, as a typed answer.
        $page->call('answerQuick', 0);
        expect($prep->items()->where('section', 'extra')->value('text'))->toBe("What is your notice period?\nNotice: One month.");
    });

    it('says a refused answer as an answer, and takes the microphones away when speaking is off now', function () {
        fakePrepAi();
        $voice = fakePrepVoice();
        $voice->heard = '';
        $device = assistPerson('pro');
        $prep = prepVoiceAsks(prepVoiceOf($device));
        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
            ->set('spoken.0', prepAudio())->assertNotified('I couldn\'t hear your answer. Try again.')
            ->set('spoken.0', prepAudio('long.webm', 'LONG'))->assertNotified('Answers can be up to 3:00.')
            ->set('spoken.3', prepAudio())->assertSet('quick', []);

        // The engine went away since the page opened.
        $voice->whileHearing = fn () => throw new ApiError(503, 'voice_not_set_up', 'Voice notes are not set up on the server yet.');
        $page->set('spoken.0', prepAudio())->assertNotified('Speaking isn\'t available right now. Type your answer.')
            ->assertSet('speakingOff', true)->assertDontSeeHtml('Answer by speaking');
        expect($page->get('quick'))->toBe([]);
    });

    it('says an answer recorded before the server stopped hearing speech is lost, as the desktop does', function () {
        fakePrepAi();
        $voice = fakePrepVoice();
        $prep = prepVoiceAsks(prepVoiceOf(assistPerson('pro')));
        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])->assertSeeHtml('Answer by speaking');
        $voice->works = false;
        $page->set('spoken.0', prepAudio())->assertNotified('Speaking isn\'t available right now. Type your answer.')
            ->assertSet('speakingOff', true)->assertDontSeeHtml('Answer by speaking');
        expect($page->get('quick'))->toBe([])->and($voice->paths)->toBe([]);
    });
});

it('draws a switched-off icon button dimmed, with no hand and no hover, as a switched-off text button', function () {
    $css = (string) file_get_contents(resource_path('css/filament/admin/theme.css'));
    expect($css)->toMatch('/\.el-icon-btn:disabled,\s*\.el-icon-btn:disabled:hover\s*\{[^}]*opacity:\s*0\.6;[^}]*cursor:\s*default;[^}]*background-color:\s*transparent;[^}]*color:\s*var\(--text-muted\)/');
});

it('keeps the recording time on one line at 390 px; the state\'s words give way first', function () {
    fakePrepAi();
    fakePrepVoice();
    $prep = prepVoiceOf(assistPerson('pro'));
    Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
        ->assertSeeHtml('class="el-prep-rec-words"')
        ->assertSeeHtml(".el-prep-rec-state > [role='timer'], .el-prep-level, .el-prep-rec-dot { flex: none; white-space: nowrap; }")
        ->assertSeeHtml('.el-prep-rec-words { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }');
});

it('says the microphone\'s words in Urdu, the desktop\'s', function () {
    fakePrepAi();
    fakePrepVoice();
    $device = assistPerson('pro');
    $prep = prepVoiceAsks(prepVoiceOf($device));
    $user = $device->user->fresh();
    $user->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    app('auth')->forgetGuards();
    SettingsContext::forget();
    $this->actingAs($user->fresh(), 'web');
    app()->setLocale('ur');

    $html = str_replace(["\u{2068}", "\u{2069}"], '', Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])->html());
    expect($html)->toContain('aria-label="'.e(__('Voice note')).'"')->toContain(e(__('Recording…')))->toContain(e(__('Stop')))
        ->toContain('10 میں سے 0 وائس نوٹ')->not->toContain('Recording a voice note')
        ->and(__('Stop'))->not->toBe('Stop')->and(__('Recording…'))->not->toBe('Recording…');
    app()->setLocale('en');
});
