<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Pages\Live;
use App\Filament\Pages\LiveAssist\AssistPrepPage;
use App\Filament\Pages\LiveAssist\AssistPreps;
use App\Filament\Pages\LiveAssist\AssistReportPage;
use App\Filament\Pages\LiveAssist\AssistSessions;
use App\Filament\Pages\LiveAssist\AssistSettings;
use App\Http\Controllers\Api\Assist\AssistSessionController;
use App\Jobs\MakeAssistReportJob;
use App\Models\AssistLibraryFile;
use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\Device;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Assist\AssistRecords;
use App\Services\InterfaceFlags;
use App\Services\Workspaces\Workspaces;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';
require_once __DIR__.'/Support/prep_helpers.php';

uses(ApiClient::class);

/*
 * Live Assist in the console (v1.9 L8): Preps, Sessions and a session's report, only for a person the live_assist
 * flag is on for, each person's own only; the small read-only console reads them and changes nothing. Since V23-04 it
 * is "Call Assistant" for the people the ca_names flag is on for (AssistName), "Live Assist" for everyone else.
 */

beforeEach(function () {
    assistRelaySetUp();
    Filament::setCurrentPanel('app');
});

/** Signs in the console as [$device]'s person. */
function consoleAs(Device $device): User
{
    $user = $device->user->fresh();
    test()->actingAs($user, 'web');

    return $user;
}

/** An ended session of [$device]'s person with a ready report (made with the fake model). */
function reportedSession(Device $device, bool $practice = false): AssistSession
{
    fakeAssistReportAi();
    $session = AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
        'mode' => 'fast', 'practice' => $practice, 'platform' => 'android', 'status' => 'active', 'started_at' => now()->subMinutes(10), 'summary' => 'Running summary.']);
    AssistTurn::query()->create(['assist_session_id' => $session->id, 'client_ref' => 'pq-1', 'channel' => 'other', 'start_ms' => 0, 'end_ms' => 2000, 'text' => 'Why this job?', 'is_question' => true]);
    AssistTurn::query()->create(['assist_session_id' => $session->id, 'client_ref' => 'm-1', 'channel' => 'me', 'start_ms' => 2500, 'end_ms' => 9000, 'text' => 'Um I like Laravel.']);
    AssistSessionController::close($session, now());
    (new MakeAssistReportJob($session->id))->handle();

    return $session->fresh();
}

describe('who sees it', function () {
    it('is not there for a person the flag is off for: no pages, no sidebar item, in neither name', function () {
        consoleAs(assistPerson('pro', flag: false));

        $this->get(AssistSessions::getUrl())->assertForbidden();
        $this->get(AssistPreps::getUrl())->assertForbidden();
        expect((string) $this->get('/app')->getContent())->not->toContain('Call Assistant')->not->toContain('Live Assist');
        // Nor once the new name is on for everyone: ca_names names it, live_assist decides whether it is there.
        app(InterfaceFlags::class)->set(InterfaceFlags::CA_NAMES, true, 0, [], []);
        expect((string) $this->get('/app')->getContent())->not->toContain('Call Assistant')->not->toContain('Live Assist');
    });

    it('is in the sidebar and opens for a person the flag is on for, as Live Assist while ca_names is off for them', function () {
        // Off, as this test is about (also in the flags-on run, which turns it on for everyone).
        app(InterfaceFlags::class)->set(InterfaceFlags::CA_NAMES, false, 0, [], [], 'off');
        consoleAs(assistPerson('pro'));

        $html = (string) $this->get(AssistSessions::getUrl())->assertOk()->assertSee('Practice: 5 h left')->assertSee('Live Assist: 5 h left')->getContent();
        expect($html)->toContain('Live Assist sessions')->toContain(AssistPreps::getUrl())->not->toContain('Call Assistant');
        $this->get(AssistPreps::getUrl())->assertOk()->assertSee('No preps yet')->assertSee('Live Assist preps')->assertDontSee('Call Assistant');
    });

    it('says Call Assistant on each of its pages to the people ca_names is on for, and Live Assist nowhere', function () {
        $device = assistPerson('pro');
        $user = consoleAs($device);
        $other = assistPerson('pro');
        app(InterfaceFlags::class)->set(InterfaceFlags::CA_NAMES, false, 0, [], [$user->id]);
        $session = reportedSession($device);

        $pages = fn (): array => [
            AssistSessions::getUrl() => ['Call Assistant sessions', 'This month · Call Assistant: '],
            AssistPreps::getUrl() => ['Call Assistant preps'],
            AssistSettings::getUrl() => ['Call Assistant settings'],
            AssistReportPage::getUrl(['session' => $session->id]) => ['Call Assistant sessions'],
            '/app' => ['Call Assistant'],
        ];
        $check = function (array $pages): void {
            foreach ($pages as $url => $words) {
                $response = $this->get($url);
                expect($response->status())->toBe(200, $url);
                expect(html_entity_decode((string) $response->getContent(), ENT_QUOTES))->toContain(...$words)->not->toContain('Live Assist', $url);
            }
        };
        // The classic frame's sidebar and pages, then the new frame's Live page and panel.
        $check($pages());
        foreach (InterfaceFlags::UI_V2 as $flag) {
            app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
        }
        $check([...$pages(), Live::getUrl() => ['Call Assistant sessions', 'Call Assistant']]);

        // Someone else on the same server, not on the list, keeps the old name.
        consoleAs($other);
        $html = html_entity_decode((string) $this->get(AssistSessions::getUrl())->assertOk()->getContent(), ENT_QUOTES);
        expect($html)->toContain('Live Assist sessions')->toContain('Live Assist: 5 h left')->not->toContain('Call Assistant');
    });

    it('says Free\'s 15 live minutes beside Practice\'s 30, and a plan without live modes that calls are not in it', function () {
        consoleAs(assistPerson('free'));

        $this->get(AssistSessions::getUrl())->assertOk()->assertSee(oldNameNow('Live Assist: 15 min left'))->assertSee('Practice: 30 min left')
            ->assertDontSee(oldNameNow('Live Assist in calls is not in your plan'))->assertDontSee(otherNameNow());

        config(['assist.plans.free.live_modes' => []]);
        $this->get(AssistSessions::getUrl())->assertOk()->assertSee(oldNameNow('Live Assist in calls is not in your plan'))->assertSee('Practice: 30 min left');

        // The same words in the new name, once it is on for everyone.
        app(InterfaceFlags::class)->set(InterfaceFlags::CA_NAMES, true, 0, [], []);
        $this->get(AssistSessions::getUrl())->assertOk()->assertSee('Call Assistant in calls is not in your plan')->assertDontSee('Live Assist');
    });
});

describe('preps', function () {
    it('makes, schedules, edits, cancels and deletes a prep, with the person\'s own project and its documents only', function () {
        $device = assistPerson('pro');
        $user = consoleAs($device);
        $project = Fx::client($user, 'Acme');
        $jd = ClientFile::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $user->id, 'client_id' => $project->id,
            'name' => 'JD.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10, 'status' => 'ready', 'text' => str_repeat('a', 400)]);
        $theirs = Fx::client(Fx::user(), 'THEIR-PROJECT');

        Livewire::test(AssistPreps::class)
            ->assertActionVisible('create')
            ->callAction('create', ['meeting_type' => 'interview', 'title' => 'Interview at Acme', 'counterpart' => 'Sara', 'client_id' => $project->id,
                'file_ids' => [$jd->id], 'goals' => 'Get the offer', 'mode' => 'balanced', 'hint_level' => 'outline', 'language_help' => 'roman_urdu',
                'scheduled_at' => '2026-12-01 10:00:00'])
            ->assertHasNoActionErrors()->assertNotified('Prep saved');
        $prep = AssistPrep::query()->withoutGlobalScopes()->sole();
        expect($prep)->toMatchArray(['meeting_type' => 'interview', 'title' => 'Interview at Acme', 'client_id' => $project->id, 'status' => 'scheduled',
            'language_help' => 'roman_urdu', 'user_id' => $user->id, 'workspace_id' => $device->workspace_id])
            ->and($prep->documents->pluck('id')->all())->toBe([$jd->id])
            ->and((int) $prep->documents->first()->pivot->tokens)->toBe(100);
        // The same prep the apps read.
        $this->api(Fx::token($device))->getJson("/api/assist/preps/{$prep->id}")->assertJsonPath('documents.0.file_id', $jd->id)->assertJsonPath('status', 'scheduled');
        consoleAs($device);

        // Someone else's project, sent anyway: refused, nothing changes.
        Livewire::test(AssistPreps::class)->callAction(TestAction::make('edit')->table($prep), ['client_id' => $theirs->id])->assertHasActionErrors(['client_id']);
        expect($prep->fresh()->client_id)->toBe($project->id);
        // Without a time it is a draft again; a field left empty is cleared. The mode is the prep page's Quality: an edit
        // here keeps it, whatever the hidden field says.
        Livewire::test(AssistPreps::class)->callAction(TestAction::make('edit')->table($prep), ['client_id' => null, 'file_ids' => [], 'title' => '',
            'mode' => 'fast', 'hint_level' => 'keywords', 'scheduled_at' => null])->assertHasNoActionErrors();
        expect($prep->fresh())->toMatchArray(['client_id' => null, 'status' => 'draft', 'mode' => 'balanced'])->and($prep->fresh()->title)->toBeNull()
            ->and($prep->fresh()->documents)->toHaveCount(0)->and($prep->fresh()->goals)->toBe('Get the offer');

        $prep->refresh()->forceFill(['status' => 'scheduled', 'scheduled_at' => now()->addDay()])->save();
        Livewire::test(AssistPreps::class)->callAction(TestAction::make('cancel')->table($prep));
        expect($prep->fresh()->status)->toBe('cancelled');
        Livewire::test(AssistPreps::class)->set('tableFilters.shown.value', 'all')->callAction(TestAction::make('delete')->table($prep));
        expect(AssistPrep::query()->withoutGlobalScopes()->withTrashed()->find($prep->id))->trashed()->toBeTrue()
            ->and(AssistPrep::query()->withoutGlobalScopes()->withTrashed()->find($prep->id)->goals)->toBeNull();
    });

    it('lists only the person\'s own preps and offers only their own projects', function () {
        $device = assistPerson('pro');
        $user = consoleAs($device);
        $teammate = Fx::user();
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($device->workspace_id), $teammate);
        $theirs = Client::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $teammate->id, 'name' => 'TEAMMATE-PROJECT', 'color' => '#8B5CF6']);
        AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $teammate->id, 'meeting_type' => 'boss',
            'title' => 'TEAMMATE-PREP', 'hint_level' => 'full', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft']);
        Fx::client($user, 'MY-PROJECT');

        $page = Livewire::test(AssistPreps::class)->assertDontSee('TEAMMATE-PREP')->assertCanNotSeeTableRecords(AssistPrep::query()->withoutGlobalScopes()->get());
        // The project list holds the person's own projects only; a teammate's id, sent anyway, is not kept.
        $page->mountAction('create');
        $options = $page->instance()->getSchema($page->instance()->getMountedActionSchemaName())->getFlatFields()['client_id']->getOptions();
        expect(array_values($options))->toBe(['MY-PROJECT']);
        $page->call('unmountAction');
        Livewire::test(AssistPreps::class)->callAction('create', ['meeting_type' => 'boss', 'client_id' => $theirs->id])->assertHasActionErrors(['client_id']);
        expect(AssistPrep::query()->withoutGlobalScopes()->where('user_id', $user->id)->count())->toBe(0);
    });

    it('lets the small read-only console read preps and change nothing', function () {
        $owner = assistPerson('pro');
        $viewer = Fx::user();
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($owner->workspace_id), $viewer, WorkspaceRole::Viewer);
        app(Workspaces::class)->switchTo($viewer, Workspace::query()->findOrFail($owner->workspace_id));
        app(InterfaceFlags::class)->set('live_assist', false, 0, [], [$owner->user_id, $viewer->id]);
        AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $owner->workspace_id, 'user_id' => $viewer->id, 'meeting_type' => 'boss',
            'title' => 'My own prep', 'hint_level' => 'full', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft']);
        $this->actingAs($viewer->fresh(), 'web');

        Livewire::test(AssistPreps::class)->assertSee('My own prep')->assertActionHidden('create')
            ->assertActionHidden(TestAction::make('delete')->table(AssistPrep::query()->withoutGlobalScopes()->sole()));
    });
});

describe('sessions and reports', function () {
    it('lists the person\'s own sessions and opens a report: summary, Q&A, coaching, email', function () {
        $device = assistPerson('pro');
        consoleAs($device);
        $mine = reportedSession($device);
        $other = reportedSession(assistPerson('pro'));
        consoleAs($device);

        Livewire::test(AssistSessions::class)->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$other]);
        $this->get(AssistReportPage::getUrl(['session' => $mine->id]))->assertOk()
            ->assertSee(oldNameNow('Live Assist report'))->assertSee('They asked about your notice period and salary.')
            ->assertSee('Why this job?')->assertSee('Um I like Laravel.')->assertSee('Good')
            ->assertSee('Words per minute')->assertSee('Thank you for your time today.')->assertSee('Send my portfolio by Friday');
        // Anyone else's session is the same 404 as an unknown one.
        $this->get(AssistReportPage::getUrl(['session' => $other->id]))->assertNotFound();
        $this->get(AssistReportPage::getUrl(['session' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']))->assertNotFound();
    });

    it('says a report is being made, and that a running session has none yet', function () {
        $device = assistPerson('pro');
        consoleAs($device);
        $running = AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'mode' => 'fast', 'practice' => true,
            'platform' => 'android', 'status' => 'active', 'started_at' => now()]);
        $this->get(AssistReportPage::getUrl(['session' => $running->id]))->assertOk()->assertSee('This session is on now.');
        $running->forceFill(['status' => 'ended', 'ended_at' => now(), 'report_status' => 'queued'])->save();
        $this->get(AssistReportPage::getUrl(['session' => $running->id]))->assertOk()->assertSee('The report is being made.')->assertSee('wire:poll.5s', false);
    });

    it('downloads the report as Markdown and deletes the session with every word of it', function () {
        $device = assistPerson('pro');
        consoleAs($device);
        $session = reportedSession($device);
        consoleAs($device);

        $page = Livewire::test(AssistReportPage::class, ['session' => $session->id])->callAction('download');
        $markdown = $page->effects['download']['content'] ?? '';
        expect(base64_decode($markdown))->toContain('## Questions and answers')->toContain('| 1 | Why this job? | Um I like Laravel. |')->toContain('## Follow-up email');

        $page->callAction('delete')->assertRedirect(AssistSessions::getUrl());
        expect(AssistSession::query()->withoutGlobalScopes()->withTrashed()->find($session->id))->trashed()->toBeTrue()
            ->and(AssistTurn::query()->where('assist_session_id', $session->id)->count())->toBe(0)
            ->and(AssistSession::query()->withoutGlobalScopes()->withTrashed()->find($session->id)->report)->toBeNull();
    });
});

it('writes a hostile report as inert Markdown: no HTML, no link, no image, no cell of its own', function () {
    $evil = [
        'version' => 1, 'practice' => false, 'meeting_type' => 'interview', 'title' => '<script>alert(1)</script> # Title', 'started_at' => '2026-11-17T10:00:00+00:00', 'seconds' => 60,
        'summary' => "Line one <img src=x onerror=alert(1)>\n\n- not a list\n1. not a number\n> not a quote\n![t](https://track.example/p.png)",
        'qa' => [['index' => 1, 'question' => 'Click [here](javascript:alert(1))', 'answer' => 'ends with a backslash\\', 'hint' => ['text' => '`code` **bold** ~~gone~~ _i_'],
            'verdict' => 'weak', 'better_answer' => 'A | B']],
        'mistakes' => [['said' => '<b>x</b>', 'fact' => '&amp; &#60;']], 'promises' => ['+ plus'], 'action_items' => ['#hash'],
        'coaching' => ['grammar' => [['said' => '[a](b)', 'better' => '<i>', 'why' => 'x']]],
        'follow_up_email' => ['subject' => '![s](https://t.example/s.png)', 'body' => "Hi\n<a href=\"https://evil.example\">x</a>"], 'facts' => ['<iframe>'],
    ];
    $md = AssistRecords::markdown($evil, 'UTC');

    // No tag, no entity of its own, no link or image syntax that a Markdown reader would act on.
    expect($md)->not->toMatch('/<(?!\/)/')->not->toContain('<script')->not->toContain('<img')->not->toContain('<a ')->not->toContain('<iframe')
        ->not->toMatch('/(?<!\\\\)!(?<!\\\\)\[/')->not->toMatch('/(?<!\\\\)\]\(/')->not->toContain('&#60;')
        ->toContain('# &lt;script\>alert\(1\)&lt;/script\> \# Title')
        ->toContain('Click \[here\]\(javascript:alert\(1\)\)')
        ->toContain('&amp;amp; &amp;\#60;')
        ->toContain("\\- not a list\n\n1\\. not a number\n\n\\> not a quote");
    // The table row keeps its six cells: the trailing backslash and the | inside a cell are escaped.
    $row = collect(explode("\n", $md))->first(fn (string $l): bool => str_starts_with($l, '| 1 |'));
    expect(preg_match_all('/(?<!\\\\)\|/', str_replace('\\\\', '', $row)))->toBe(7)
        ->and($row)->toContain('ends with a backslash\\\\ |')->toContain('A \| B')->toContain('\`code\` \*\*bold\*\* \~\~gone\~\~ \_i\_');
    expect(AssistRecords::md('\\'))->toBe('\\\\')->and(AssistRecords::md('a & <b>'))->toBe('a &amp; &lt;b\>');
});

describe('Get ready in the console (V23-30)', function () {
    beforeEach(fn () => Storage::fake('recordings'));

    /** A prep of [$device]'s person, made in the console's New prep, and the page it opens on. */
    function consolePrep(Device $device, string $type = 'interview'): AssistPrep
    {
        consoleAs($device);
        Livewire::test(AssistPreps::class)->callAction('create', ['meeting_type' => $type, 'title' => 'Sales role'])
            ->assertHasNoActionErrors()->assertRedirect(AssistPrepPage::getUrl(['prep' => AssistPrep::query()->withoutGlobalScopes()->latest('created_at')->value('id')]));

        return AssistPrep::query()->withoutGlobalScopes()->latest('created_at')->firstOrFail();
    }

    it('gets ready from the console: the two boxes, a typed message, a file, Get ready and what it understood, the same prep the apps read', function () {
        $ai = fakePrepAi();
        $device = assistPerson('pro');
        $prep = consolePrep($device);

        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
            ->assertSee('The job (optional)')->assertSee('About you')->assertSee('Add something first: type, paste or attach.')
            ->set('drafts.job', 'Sales Executive at Mehran Foods, Faisalabad. Field sales to shops.')->call('send', 'job')
            ->assertSet('drafts.job', '')
            ->set('uploads.cv', UploadedFile::fake()->createWithContent('cv.txt', 'Ayesha Khan. Sales executive, 2 years at Qureshi Textiles, Faisalabad. About 40 shops on one route.'))
            ->assertSee('Sales Executive at Mehran Foods')->assertSee('cv.txt')->assertSee('1 of 10 files');
        expect($prep->items()->get()->map(fn (AssistPrepItem $i): array => [$i->section, $i->kind, $i->status])->all())
            ->toBe([['job', 'text', 'ready'], ['cv', 'file', 'ready']])
            // Kept encrypted, as the apps' bubbles are.
            ->and((string) DB::table('assist_prep_items')->where('section', 'job')->value('text'))->not->toContain('Mehran');

        // Quality, the plan's tiers only (Pro: Light and Standard), each with the desktop's line; choosing one sets the
        // prep's mode as the desktop does. The name is kept with the prep.
        $page->assertSee('Quality')->assertSee('Fastest. Good for most calls.')->assertSee('Smarter on “why” and “how” questions.')
            ->assertSeeHtml('name="prep-quality" value="standard"')->assertDontSeeHtml('name="prep-quality" value="best"')->assertDontSee('Go deeper and Get ready use')
            ->set('tier', 'light');
        expect($prep->fresh()->mode)->toBe('fast');
        $page->set('myName', 'Ayesha')->set('tier', 'standard')->call('getReady')
            ->assertSee('Here’s what I understood')->assertSee("I'm Ayesha. I've sold textiles to about 40 shops for two years.")
            ->assertSee('Tell me about yourself.')->assertSee('A few quick questions')->assertSee('What is your notice period?')
            ->assertSee('Get ready again');
        expect($prep->fresh())->toMatchArray(['prep_status' => 'ready', 'prep_tier' => 'standard', 'my_name' => 'Ayesha', 'mode' => 'balanced'])
            ->and(collect($ai->calls)->where('call', 'build')->first()['model'])->toBe('claude-sonnet-5-5');
        // Quality set after Get ready ran on Standard is kept: the page opens again on it, as the desktop does.
        $page->set('tier', 'light');
        Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])->assertSet('tier', 'light');
        $page->set('tier', 'standard');
        Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])->assertSet('tier', 'standard');

        // The apps read the same prep: its bubbles and its preparation.
        $api = $this->api(Fx::token($device));
        $read = $api->getJson("/api/assist/preps/{$prep->id}")->assertOk()->json();
        expect(array_column($read['items'], 'section'))->toBe(['job', 'cv'])->and($read['prep']['status'])->toBe('ready')
            ->and($read['prep']['result']['intro'])->toBe("I'm Ayesha. I've sold textiles to about 40 shops for two years.");
        // And a message an app adds shows here, and asks for Get ready again.
        $api->postJson("/api/assist/preps/{$prep->id}/items", ['section' => 'extra', 'text' => 'My notice period is one month.'])->assertCreated();
        consoleAs($device);
        Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])->assertSee('Your notes')->assertSee('My notice period is one month.')
            ->assertSee('You changed something since. Press Get ready again to use it.');
    });

    it('fixes the preparation: an answer in the person\'s own words, a quick answer, and five corrections', function () {
        fakePrepAi();
        $device = assistPerson('pro');
        $prep = consolePrep($device);
        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
            ->set('drafts.cv', 'I sold textiles to 40 shops.')->call('send', 'cv')->call('getReady');

        $page->callAction(TestAction::make('editAnswer')->arguments(['index' => 1]), ['text' => 'Forty shops, every week.'])->assertHasNoActionErrors()
            ->assertSee('Forty shops, every week.')->assertSee('Your words');
        expect($prep->fresh()->prep_result['questions'][1])->toMatchArray(['answer' => 'Forty shops, every week.', 'own' => true]);

        $page->set('correction', 'My route had 45 shops.')->call('correct')->assertSet('correction', '')->assertSee('4 left');
        expect($prep->fresh()->corrections_used)->toBe(1)->and($prep->fresh()->prep_result['summary'])->toBe('Corrected: My route had 45 shops.');
        $prep->fresh()->forceFill(['corrections_used' => 5])->save();
        $page->set('correction', 'Again.')->call('correct')->assertNotified('Press Get ready again.');

        $page->set('quick.0', 'One month.')->call('answerQuick', 0);
        expect($prep->items()->where('section', 'extra')->value('text'))->toBe("What is your notice period?\nOne month.");
    });

    it('keeps to the plan: Free gets Light only, three files a prep and the server\'s numbers past them', function () {
        fakePrepAi();
        $device = assistPerson('free');
        $prep = consolePrep($device, 'existing_client');

        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
            ->assertSee('What did they ask for?')->assertSee('What have you done, and what’s left?')
            ->assertDontSeeHtml('name="prep-quality"');
        foreach (['a', 'b', 'c'] as $name) {
            $page->set('uploads.client_asked', UploadedFile::fake()->createWithContent("{$name}.txt", "Brief {$name}: login and payments."));
        }
        $page->assertSee('No more files: 3 of 3');
        // Sent anyway (an old page): refused with the plan's number, nothing added.
        $page->set('uploads.my_work', UploadedFile::fake()->createWithContent('d.txt', 'Login done.'))->assertNotified('Your plan takes 3 files in one prep.');
        expect($prep->items()->count())->toBe(3);

        // A tier above the plan, sent anyway, runs Light on Free.
        $page->set('tier', 'best')->call('getReady');
        expect($prep->fresh()->prep_tier)->toBe('light');
        // Another limit, worded from its code: a file type the prep doesn't read.
        $page->set('uploads.my_work', UploadedFile::fake()->createWithContent('song.mp3', 'ID3'))->assertNotified('Add a PDF, Word, text file or a photo.');
    });

    it('edits and deletes a message, and adds the saved CV to About you', function () {
        fakePrepAi();
        $device = assistPerson('pro');
        $prep = consolePrep($device);
        AssistLibraryFile::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'kind' => 'cv',
            'name' => 'Ayesha CV.pdf', 'mime' => 'application/pdf', 'size_bytes' => 1000, 'pages' => 1, 'text' => 'Ayesha Khan, sales.', 'status' => 'ready']);
        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])->set('drafts.job', 'Sales job')->call('send', 'job');
        $item = $prep->items()->sole();

        $page->callAction(TestAction::make('editItem')->arguments(['item' => $item->id]), ['text' => 'Sales job in Lahore'])->assertHasNoActionErrors();
        expect($item->fresh())->toMatchArray(['text' => 'Sales job in Lahore', 'edited' => true]);
        $page->callAction(TestAction::make('deleteItem')->arguments(['item' => $item->id]));
        expect($prep->items()->count())->toBe(0);

        $page->assertSee('Use my saved CV: Ayesha CV.pdf')->call('useSavedCv', AssistLibraryFile::query()->withoutGlobalScopes()->value('id'))
            ->assertDontSee('Use my saved CV');
        expect($prep->items()->sole()->only(['section', 'kind', 'text']))->toBe(['section' => 'cv', 'kind' => 'saved_cv', 'text' => 'Ayesha Khan, sales.']);
    });

    it('opens only the person\'s own prep; anyone else\'s is a 404, and their messages can\'t be touched', function () {
        $device = assistPerson('pro');
        $mine = consolePrep($device);
        $teammate = Fx::user();
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($device->workspace_id), $teammate);
        $theirs = AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $teammate->id, 'meeting_type' => 'boss',
            'title' => 'TEAMMATE-PREP', 'hint_level' => 'full', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft']);
        $theirItem = AssistPrepItem::query()->withoutGlobalScopes()->create(['assist_prep_id' => $theirs->id, 'workspace_id' => $device->workspace_id,
            'user_id' => $teammate->id, 'section' => 'client_asked', 'kind' => 'text', 'text' => 'THEIR-WORDS', 'status' => 'ready', 'tokens' => 3]);
        consoleAs($device);

        $this->get(AssistPrepPage::getUrl(['prep' => $mine->id]))->assertOk()->assertSee('About you');
        $this->get(AssistPrepPage::getUrl(['prep' => $theirs->id]))->assertNotFound();
        $this->get(AssistPrepPage::getUrl(['prep' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']))->assertNotFound();
        // Their message's id, sent to my page: not found there, so nothing happens to it.
        Livewire::test(AssistPrepPage::class, ['prep' => $mine->id])->callAction(TestAction::make('deleteItem')->arguments(['item' => $theirItem->id]))
            ->callAction(TestAction::make('editItem')->arguments(['item' => $theirItem->id]), ['text' => 'changed']);
        expect($theirItem->fresh()->text)->toBe('THEIR-WORDS');
        // The flag off: no page at all, not even for the person's own prep.
        $off = assistPerson('pro', flag: false);
        $own = AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $off->workspace_id, 'user_id' => $off->user_id, 'meeting_type' => 'boss',
            'hint_level' => 'full', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft']);
        consoleAs($off);
        $this->get(AssistPrepPage::getUrl(['prep' => $own->id]))->assertForbidden();
    });

    it('lets the small read-only console read a prep and change nothing', function () {
        $owner = assistPerson('pro');
        $viewer = Fx::user();
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($owner->workspace_id), $viewer, WorkspaceRole::Viewer);
        app(Workspaces::class)->switchTo($viewer, Workspace::query()->findOrFail($owner->workspace_id));
        app(InterfaceFlags::class)->set('live_assist', false, 0, [], [$owner->user_id, $viewer->id]);
        $prep = AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $owner->workspace_id, 'user_id' => $viewer->id, 'meeting_type' => 'interview',
            'title' => 'My own prep', 'hint_level' => 'full', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft']);
        $this->actingAs($viewer->fresh(), 'web');

        Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])->assertSee('My own prep')->assertDontSee('Get ready again')
            ->assertActionHidden('details')->assertActionHidden('delete')
            ->set('drafts.job', 'Sneaky')->call('send', 'job')->call('getReady');
        expect($prep->items()->count())->toBe(0)->and($prep->fresh()->prep_status)->toBe('none');
    });

    it('offers Use again for the next round once the call started, and opens the copy', function () {
        $device = assistPerson('pro');
        $prep = consolePrep($device);
        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])->set('drafts.cv', 'Two years of sales.')->call('send', 'cv')
            ->assertActionHidden('useAgain');
        $prep->fresh()->forceFill(['status' => 'done'])->save();

        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])->assertActionVisible('useAgain')->callAction('useAgain');
        $copy = AssistPrep::query()->withoutGlobalScopes()->whereKeyNot($prep->id)->sole();
        $page->assertRedirect(AssistPrepPage::getUrl(['prep' => $copy->id]));
        expect($copy->items()->pluck('text')->all())->toBe(['Two years of sales.'])->and($copy->status)->toBe('draft');
    });

    it('holds typed messages to a few a minute per person and a cap per prep, in plain words', function () {
        config(['assist_prep.per_minute.send' => 3, 'assist_prep.text_items' => 2]);
        $device = assistPerson('pro');
        $prep = consolePrep($device);
        $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id]);

        $page->set('drafts.job', 'One')->call('send', 'job')->set('drafts.job', 'Two')->call('send', 'job')
            ->set('drafts.job', 'Three')->call('send', 'job')->assertNotified('This prep takes 2 typed messages. Attach the rest as a file.')
            ->assertSet('drafts.job', 'Three');
        expect($prep->items()->count())->toBe(2);
        // The fourth try in the minute: too many, whatever the cap.
        $page->call('send', 'job')->assertNotified('Too many at once. Wait a minute, then try again.');
        expect($prep->items()->count())->toBe(2);
    });

    it('words a file the upload refused as the prep does, and lets an upload reach the prep\'s own limit', function () {
        $device = assistPerson('pro');
        $prep = consolePrep($device);
        $mb = (int) config('assist_prep.file_mb');

        // The console's upload rule takes a file as large as a prep's (PrepLimits), so the prep's own check words it.
        expect(collect(config('livewire.temporary_file_upload.rules'))->first(fn ($r) => is_string($r) && str_starts_with($r, 'max:')))
            ->toBe('max:'.max($mb, (int) config('assist_prep.photo_mb')) * 1024);
        Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
            ->call('_uploadErrored', 'uploads.cv', json_encode(['errors' => ['files.0' => ['The files.0 field must not be greater than 20480 kilobytes.']]]), false)
            ->assertNotified("This file is too large. The most is {$mb} MB.")->assertHasNoErrors();
    });

    it('opens a prep from the list on its Get ready page', function () {
        $device = assistPerson('pro');
        $prep = consolePrep($device);

        Livewire::test(AssistPreps::class)->assertActionHasUrl(TestAction::make('getReady')->table($prep), AssistPrepPage::getUrl(['prep' => $prep->id]));
    });
});

describe('the report after the call (V23-30)', function () {
    it('shows a client call\'s follow-up message with Copy, Open WhatsApp and Open email', function () {
        $device = assistPerson('pro');
        $session = reportedSession($device);
        $ai = fakeAssistReportAi();
        $ai->data = [...$ai->write(['questions' => []])['data'], 'follow_up' => ['message' => "Hi Sara,\nThanks for the call today. I'll send the test link today.", 'shown' => [], 'agreed' => [], 'next_date' => '', 'needed' => []]];
        $session->prep()->associate(AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id,
            'meeting_type' => 'existing_client', 'counterpart' => 'Sara', 'title' => 'Weekly call', 'hint_level' => 'natural', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'done']))->save();
        AssistTurn::query()->create(['assist_session_id' => $session->id, 'client_ref' => 'm-2', 'channel' => 'me', 'start_ms' => 9500, 'end_ms' => 12000, 'text' => 'I will send the test link today.']);
        MakeAssistReportJob::stale($session); // asked for again, as after the relay's late words
        consoleAs($device);

        $message = "Hi Sara,\nThanks for the call today. I'll send the test link today.";
        $this->get(AssistReportPage::getUrl(['session' => $session->id]))->assertOk()
            ->assertSee('Follow-up message')->assertSee('Thanks for the call today.')
            ->assertSee('Copy')->assertSee('Open WhatsApp')->assertSee('Open email')
            ->assertSee('https://wa.me/?text='.rawurlencode($message), false)
            ->assertSee('mailto:?subject='.rawurlencode('Thank you').'&amp;body='.rawurlencode($message), false)
            // One draft to send: the longer email is not shown beside it.
            ->assertDontSee('Follow-up email');
    });

    it('shows an interview\'s questions to practise again and what came up from the prep, and uses the prep again for the next round', function () {
        fakePrepAi();
        $device = assistPerson('pro');
        $session = reportedSession($device);
        $prep = AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id,
            'meeting_type' => 'interview', 'title' => 'Sales role', 'hint_level' => 'natural', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'done']);
        $prep->forceFill(['prep_status' => 'ready', 'prep_result' => ['questions' => [['q' => 'Why do you want this job?', 'answer' => 'I like sales.'], ['q' => 'What is your notice period?', 'answer' => 'One month.']]]])->save();
        AssistPrepItem::query()->withoutGlobalScopes()->create(['assist_prep_id' => $prep->id, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id,
            'section' => 'cv', 'kind' => 'text', 'text' => 'Two years of sales.', 'status' => 'ready', 'tokens' => 4]);
        $session->prep()->associate($prep)->save();
        AssistTurn::query()->create(['assist_session_id' => $session->id, 'client_ref' => 'pq-2', 'channel' => 'other', 'start_ms' => 10000, 'end_ms' => 12000, 'text' => 'When can you start?', 'is_question' => true]);
        AssistTurn::query()->create(['assist_session_id' => $session->id, 'client_ref' => 'pq-3', 'channel' => 'other', 'start_ms' => 13000, 'end_ms' => 15000, 'text' => 'What is your notice period?', 'is_question' => true]);
        MakeAssistReportJob::stale($session); // asked for again, as after the relay's late words
        consoleAs($device);

        $this->get(AssistReportPage::getUrl(['session' => $session->id]))->assertOk()
            ->assertSee('Practice the 2 hardest questions again')->assertSee('When can you start?')
            ->assertSee('From your prep')->assertSee('1 of 2 questions came up')
            ->assertSee('Use again for the next round')->assertDontSee('Follow-up message');

        $page = Livewire::test(AssistReportPage::class, ['session' => $session->id])->callAction('useAgain');
        $copy = AssistPrep::query()->withoutGlobalScopes()->whereKeyNot($prep->id)->sole();
        $page->assertRedirect(AssistPrepPage::getUrl(['prep' => $copy->id]));
        expect($copy->items()->pluck('text')->all())->toBe(['Two years of sales.'])->and($copy->prep_status)->toBe('none');
    });
});
