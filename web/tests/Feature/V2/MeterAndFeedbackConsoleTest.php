<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Filament\Support\SettingsContext;
use App\Livewire\SendFeedback;
use App\Models\AppFeedback;
use App\Models\AssistSession;
use App\Models\AssistUsage;
use App\Models\Plan;
use App\Models\UsageLedgerEntry;
use App\Models\Workspace;
use App\Services\Accounts\SettingsRegistry;
use App\Services\Entitlements\Entitlements;
use App\Services\Feedback\AppFeedbacks;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * PR-H02 and PR-H09 in the console. The account menu has Send feedback (a small window: the kind as chips, the words,
 * Send) and WhatsApp support (the support number's wa.me link in a new tab; gone when the server has no number).
 * The month's use is shown once, under Settings › Account & plan › Plan & billing › This month (Profile has none): the
 * minutes with a thin bar and the day they start again, Call Assistant's time and, while its flag is on, Screen help's
 * looks left; Upgrade once, on the plan card above it. A plan without a limit has no bar. English and Urdu.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->owner = Fx::user(['name' => 'Saif Hassam', 'email' => 'saif@example.com']);
});

function meterConsole(string $language = 'en'): void
{
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    test()->owner->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
    SettingsContext::forget();
    test()->actingAs(test()->owner->fresh(), 'web');
}

/** The rail's account menu (as AccountMenuTest reads it). */
function meterMenuOf(string $html): string
{
    return preg_match('~<div class="v2-rail-avatar">.*?</form>~s', $html, $m) === 1 ? $m[0] : '';
}

/** Text without the isolates __() puts round replacements, entities decoded. */
function meterText(string $html): string
{
    return str_replace(["\u{2068}", "\u{2069}"], '', html_entity_decode($html, ENT_QUOTES));
}

/** The owner on Free with [$limit] minutes, [$used] of them used, and [$assistSeconds] of live Live Assist used. */
function meterOnFree(int $limit, int $used, int $assistSeconds): void
{
    $owner = test()->owner;
    Plan::query()->where('key', 'free')->update(['monthly_minutes' => $limit, 'assist_minutes' => 15]);
    Workspace::query()->whereKey($owner->current_workspace_id)->update(['plan_id' => Plan::query()->where('key', 'free')->value('id'), 'plan_expires_at' => null]);
    UsageLedgerEntry::query()->create(['workspace_id' => $owner->current_workspace_id, 'user_id' => $owner->id, 'source' => 'server', 'report_id' => 'meter-minutes',
        'use_case' => 'final_transcript', 'provider' => 'assemblyai', 'duration_ms' => $used * 60000, 'channels' => 1, 'billed_ms' => $used * 60000,
        'unit_price_usd' => 0, 'cost_usd' => 0, 'billable' => true, 'occurred_at' => now()]);
    AssistSession::query()->create(['workspace_id' => $owner->current_workspace_id, 'user_id' => $owner->id, 'mode' => 'fast', 'practice' => false,
        'platform' => 'android', 'status' => 'ended', 'started_at' => now()->subMinutes(5), 'ended_at' => now(), 'seconds_used' => $assistSeconds]);
}

it('puts Send feedback and WhatsApp support in the account menu, after Help', function () {
    meterConsole();
    $menu = meterMenuOf((string) $this->get('/app/sessions')->assertOk()->getContent());

    preg_match_all('~data-account-item="([a-z-]+)"~', $menu, $items);
    expect($items[1])->toBe(['photo', 'plan', 'settings', 'shortcuts', 'help', 'feedback', 'whatsapp', 'sign-out'])
        ->and($menu)->toContain("x-on:click=\"\$dispatch('open-modal', { id: 'el-send-feedback' })\"")
        ->toMatch('~<a\s+href="https://wa\.me/923101111571" target="_blank"[^>]*rel="noopener noreferrer"[^>]*data-account-item="whatsapp"~')
        ->toContain('Send feedback')->toContain('WhatsApp support');
});

it('leaves WhatsApp support out when the server has no number', function () {
    config(['support.whatsapp' => '']);
    meterConsole();
    $menu = meterMenuOf((string) $this->get('/app/sessions')->assertOk()->getContent());

    expect($menu)->toContain('data-account-item="feedback"')->not->toContain('data-account-item="whatsapp"')->not->toContain('wa.me');
});

it('names both in Urdu', function () {
    meterConsole('ur');
    $menu = meterText(meterMenuOf((string) $this->get('/app/sessions')->assertOk()->getContent()));

    expect($menu)->toContain(__('Send feedback', [], 'ur'))->toContain(__('WhatsApp support', [], 'ur'))
        ->and(__('Send feedback', [], 'ur'))->not->toBe('Send feedback')
        ->and(__('WhatsApp support', [], 'ur'))->not->toBe('WhatsApp support');
});

it('draws the feedback window once on the page, with the kinds as chips', function () {
    meterConsole();
    $html = (string) $this->get('/app/sessions')->assertOk()->getContent();

    expect(substr_count($html, 'data-send-feedback'))->toBe(1)
        ->and($html)->toContain('id="el-send-feedback"')
        ->toMatch('~role="radiogroup"[^>]*aria-label="Kind"~')
        ->toContain('>Idea<')->toContain('>Problem<')->toContain('>Other<');
});

it('sends feedback from the console as the signed-in person, from the web', function () {
    meterConsole();

    Livewire::test(SendFeedback::class)->set('kind', 'problem')->set('message', '  Uploads stop at 99%.  ')->call('send')
        ->assertHasNoErrors()->assertNotified(__('Thanks. We read every message.'))->assertSet('message', '')->assertSet('kind', 'idea')
        ->assertDispatched('close-modal', id: 'el-send-feedback');

    $row = AppFeedback::query()->sole();
    expect([$row->user_id, $row->platform, $row->kind, $row->message, $row->device_id])
        ->toBe([$this->owner->id, 'web', 'problem', 'Uploads stop at 99%.', null]);
});

it('ties Send to the feedback form, so a click sends: the footer is outside the form', function () {
    meterConsole();

    // Filament 4 writes the HTML form link from form-id; its form prop only names what shows the spinner.
    Livewire::test(SendFeedback::class)->assertSeeHtml('<form wire:submit="send" class="el-feedback-form" id="el-send-feedback-form"')
        ->assertSeeHtml('form="el-send-feedback-form"');
});

it('asks for the words, and only a known kind', function () {
    meterConsole();

    Livewire::test(SendFeedback::class)->set('message', '   ')->call('send')->assertHasErrors(['message']);
    Livewire::test(SendFeedback::class)->set('kind', 'praise')->set('message', 'Hi')->call('send')->assertHasErrors(['kind']);
    Livewire::test(SendFeedback::class)->set('message', str_repeat('a', 2001))->call('send')->assertHasErrors(['message']);
    expect(AppFeedback::query()->count())->toBe(0);
});

it('shares the 10 an hour with the apps and says when to try again', function () {
    meterConsole();
    foreach (range(1, 10) as $i) {
        app(AppFeedbacks::class)->record($this->owner, null, ['message' => "Note {$i}"]);
    }

    Livewire::test(SendFeedback::class)->set('message', 'One more')->call('send')->assertHasErrors(['message']);
    expect(AppFeedback::query()->count())->toBe(10);
});

it('starts the feedback window on Idea, as the apps do, and counts in the same words', function () {
    meterConsole();
    Livewire::test(SendFeedback::class)->assertSet('kind', 'idea');
    $html = (string) $this->get('/app/sessions')->assertOk()->getContent();
    preg_match('~<span class="el-feedback-count"[^>]*>~', $html, $count);

    expect(meterText($count[0] ?? ''))->toContain('data-words=":count of 2,000 characters"');
    meterConsole('ur');
    preg_match('~<span class="el-feedback-count"[^>]*>~', (string) $this->get('/app/sessions')->assertOk()->getContent(), $ur);
    expect(meterText($ur[0] ?? ''))->toContain('data-words="2,000 میں سے :count حروف"');
});

/** Call Assistant (live_assist) on for everyone, as for the people who have it. */
function meterAssistOn(): void
{
    app(InterfaceFlags::class)->set(InterfaceFlags::LIVE_ASSIST, true, 0, [], [], 'everyone');
}

/** Screen help (CA-C1) on for everyone: its looks show on the meter. */
function meterScreenHelpOn(): void
{
    app(InterfaceFlags::class)->set(InterfaceFlags::CA_SCREEN_HELP, true, 0, [], [], 'everyone');
}

/** The Account & plan page's titled part [$part] (profile, plan, security), as drawn. */
function meterPart(string $html, string $part): string
{
    return preg_match('~<section class="el-set-part" id="settings-part-'.$part.'".*?(?=<section class="el-set-part"|</main>)~s', $html, $m) === 1 ? $m[0] : '';
}

/**
 * Plan & billing's meter [$id] as drawn: what a screen reader hears, its name, its value, its line and how full its
 * bar is (null without a bar).
 *
 * @return array{label: string, title: string, value: string, line: string, bar: int|null}|null
 */
function meterRow(string $html, string $id): ?array
{
    $start = strpos($html, 'id="setting-'.$id.'"');
    if ($start === false) {
        return null;
    }
    $rest = substr($html, $start);
    $row = substr($rest, 0, min(array_filter([strpos($rest, '<div class="el-meter ', 1), strpos($rest, '</section>'), strlen($rest)], fn (int|false $at): bool => $at !== false)));
    preg_match('~aria-label="([^"]*)"~', $row, $label);
    preg_match('~<span class="el-set-title">(.*?)</span>~s', $row, $title);
    preg_match('~<bdi>(.*?)</bdi>~s', $row, $value);
    preg_match('~<p class="el-meter-line">(.*?)</p>~s', $row, $line);

    return ['label' => meterText($label[1] ?? ''), 'title' => meterText($title[1] ?? ''), 'value' => meterText($value[1] ?? ''),
        'line' => trim(meterText(strip_tags($line[1] ?? ''))),
        'bar' => preg_match('~<div class="el-meter-fill" style="width: (\d+)%"~', $row, $fill) === 1 ? (int) $fill[1] : null];
}

it('shows "This month" once on Account & plan: under Plan & billing, none in Profile, in English and Urdu', function (string $language) {
    meterOnFree(120, 68, 3 * 60);
    meterAssistOn();
    meterConsole($language);
    $html = (string) $this->get('/app/settings/profile')->assertOk()->getContent();
    $head = '<h3 class="el-set-head">'.e(__('This month', [], $language)).'</h3>';

    expect(substr_count($html, $head))->toBe(1)
        ->and(meterPart($html, 'plan'))->toContain($head)->toContain('id="setting-plan.usage.minutes"')->toContain('id="setting-plan.usage.live_assist"')
        ->and(meterPart($html, 'profile'))->not->toBe('')->not->toContain(e(__('This month', [], $language)))->not->toContain('el-meter')
        ->and($html)->not->toContain('data-setting="profile.meter"')->not->toContain('data-meter-upgrade');
})->with(['en', 'ur']);

it('shows Free\'s month under Plan & billing: the minutes with their bar and reset day, Call Assistant\'s time, and Upgrade once', function () {
    $this->travelTo(now()->setDate(2026, 12, 18)->setTime(10, 0));
    meterOnFree(120, 68, 3 * 60);
    meterAssistOn();
    meterConsole();
    $html = (string) $this->get('/app/settings/profile')->assertOk()->getContent();
    $plan = meterPart($html, 'plan');

    // Both rows count what is left (BW-59), in the same words (BW-68), each bar filling as it is used.
    expect(meterRow($plan, 'plan.usage.minutes'))->toBe(['label' => 'Transcription, 52 of 120 min left, resets 1 January', 'title' => 'Transcription',
        'value' => '52 of 120 min left', 'line' => 'Resets 1 Jan', 'bar' => 56])
        ->and(meterRow($plan, 'plan.usage.live_assist'))->toMatchArray(['title' => oldNameNow('Live Assist'), 'value' => '12 of 15 min left',
            'line' => 'Resets 1 Jan · Practice: 30 minutes left', 'bar' => 20])
        // The plan card's Upgrade, right above; the meter has none of its own.
        ->and(substr_count($html, '>Upgrade</a>'))->toBe(1)
        ->and($plan)->toMatch('~<a href="[^"]+" class="el-btn el-btn-primary el-btn-block" id="setting-plan.upgrade" data-setting="plan.upgrade">Upgrade</a>~');
});

it('shows the month in Urdu, the reset day in Urdu words', function () {
    $this->travelTo(now()->setDate(2026, 12, 18)->setTime(10, 0));
    meterOnFree(120, 68, 3 * 60);
    meterAssistOn();
    meterConsole('ur');
    $plan = meterPart((string) $this->get('/app/settings/profile')->assertOk()->getContent(), 'plan');

    expect(meterRow($plan, 'plan.usage.minutes'))->toBe(['label' => 'ٹرانسکرپشن، 120 میں سے 52 منٹ باقی، 1 جنوری کو دوبارہ شروع ہوگا', 'title' => 'ٹرانسکرپشن',
        'value' => '120 میں سے 52 منٹ باقی', 'line' => '1 جنوری کو دوبارہ شروع ہوگا', 'bar' => 56])
        ->and(meterRow($plan, 'plan.usage.live_assist'))->toMatchArray(['title' => oldNameNow('لائیو اسسٹ'), 'value' => '15 میں سے 12 منٹ باقی', 'bar' => 20]);
});

it('has no bar for the minutes on a plan without a minutes limit, and no Upgrade in the meter', function () {
    $pro = Plan::query()->where('key', 'pro')->firstOrFail();
    $pro->forceFill(['monthly_minutes' => null])->save();
    Workspace::query()->whereKey($this->owner->current_workspace_id)->update(['plan_id' => $pro->id, 'plan_expires_at' => now()->addMonth()]);
    UsageLedgerEntry::query()->create(['workspace_id' => $this->owner->current_workspace_id, 'user_id' => $this->owner->id, 'source' => 'server', 'report_id' => 'meter-pro',
        'use_case' => 'final_transcript', 'provider' => 'assemblyai', 'duration_ms' => 340 * 60000, 'channels' => 1, 'billed_ms' => 340 * 60000,
        'unit_price_usd' => 0, 'cost_usd' => 0, 'billable' => true, 'occurred_at' => now()]);
    meterConsole();
    $html = (string) $this->get('/app/settings/profile')->assertOk()->getContent();

    expect(meterRow(meterPart($html, 'plan'), 'plan.usage.minutes'))->toMatchArray(['value' => '340 min', 'bar' => null])
        ->and($html)->not->toContain('data-meter-upgrade')->not->toContain('free minutes left');
});

it('leaves the month off Profile in both looks, and search finds it under Plan & billing', function () {
    meterOnFree(120, 68, 3 * 60);
    SettingsContext::forget();
    $this->actingAs($this->owner->fresh(), 'web');
    $classic = (string) $this->get('/app/settings/profile')->assertOk()->getContent();

    expect($classic)->not->toContain('data-setting="profile.meter"')->not->toContain('el-meter')
        ->and(SettingsRegistry::byId())->not->toHaveKey('profile.meter')
        ->and(SettingsRegistry::byId()['plan.usage.minutes']['keywords'])->toContain('free minutes')->toContain('this month')
        ->and(SettingsRegistry::byId()['plan.usage.screen_help']['requires'] ?? null)->toBe(['ca_screen_help' => true]);
    meterConsole();
    Livewire::test(EditProfile::class)->set('settingsQuery', 'free minutes')->assertSeeHtml('data-result="plan.usage.minutes"')->assertDontSeeHtml('data-result="profile.meter"');
});

it('says Call Assistant and Screen help have no limit for the super admin, with no bar for either, in English and Urdu', function (string $language, array $assist, array $looks) {
    $this->owner->forceFill(['is_super_admin' => true])->save();
    meterScreenHelpOn();
    meterAssistOn();
    meterOnFree(120, 68, 3 * 3600 + 900);
    meterConsole($language);
    $plan = meterPart((string) $this->get('/app/settings/profile')->assertOk()->getContent(), 'plan');

    expect(meterRow($plan, 'plan.usage.live_assist'))->toMatchArray([...$assist, 'bar' => null])
        ->and(meterRow($plan, 'plan.usage.screen_help'))->toBe([...$looks, 'line' => '', 'bar' => null])
        // The minutes' bar only.
        ->and(meterRow($plan, 'plan.usage.minutes')['bar'] ?? null)->toBe(56);
})->with([
    'English' => ['en', ['value' => 'No time limit'], ['label' => 'Screen help, No limit', 'title' => 'Screen help', 'value' => 'No limit']],
    'Urdu' => ['ur', ['value' => 'وقت کی کوئی حد نہیں'], ['label' => 'اسکرین مدد، کوئی حد نہیں', 'title' => 'اسکرین مدد', 'value' => 'کوئی حد نہیں']],
]);

it('shows Screen help\'s looks left this month with a bar, from the same numbers as the apps, in English and Urdu', function (string $language, array $looks) {
    $this->travelTo(now()->setDate(2026, 12, 18)->setTime(10, 0));
    meterOnFree(120, 68, 3 * 60);
    $session = AssistSession::query()->where('user_id', $this->owner->id)->firstOrFail();
    foreach (['screen_look', 'screen_look', 'screen_text'] as $i => $trigger) {
        AssistUsage::query()->create(['assist_session_id' => $session->id, 'workspace_id' => $session->workspace_id, 'user_id' => $this->owner->id,
            'suggestion_id' => "meter-screen-{$i}", 'provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'mode' => 'fast', 'kind' => 'screen_help',
            'trigger' => $trigger, 'outcome' => 'done', 'cost_usd' => 0.004, 'occurred_at' => now()]);
    }
    meterScreenHelpOn();
    meterConsole($language);
    $plan = meterPart((string) $this->get('/app/settings/profile')->assertOk()->getContent(), 'plan');

    // Free's 5 looks, two pictures sent; the question without a picture is no look.
    expect(app(Entitlements::class)->meters($this->owner, $this->owner->current_workspace_id)['screen_looks'])->toMatchArray(['limit' => 5, 'used' => 2])
        ->and(meterRow($plan, 'plan.usage.screen_help'))->toBe([...$looks, 'line' => '', 'bar' => 40]);
})->with([
    'English' => ['en', ['label' => 'Screen help, 3 of 5 looks left', 'title' => 'Screen help', 'value' => '3 of 5 looks left']],
    'Urdu' => ['ur', ['label' => 'اسکرین مدد، 5 میں سے 3 بار باقی', 'title' => 'اسکرین مدد', 'value' => '5 میں سے 3 بار باقی']],
]);

it('says when Screen help\'s looks are used up, with a full bar and, on Free, Upgrade beside it', function () {
    $this->travelTo(now()->setDate(2026, 12, 18)->setTime(10, 0));
    meterOnFree(120, 68, 3 * 60);
    $session = AssistSession::query()->where('user_id', $this->owner->id)->firstOrFail();
    foreach (range(1, 5) as $i) {
        AssistUsage::query()->create(['assist_session_id' => $session->id, 'workspace_id' => $session->workspace_id, 'user_id' => $this->owner->id,
            'suggestion_id' => "meter-all-{$i}", 'provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'mode' => 'fast', 'kind' => 'screen_help',
            'trigger' => 'screen_look', 'outcome' => 'done', 'cost_usd' => 0.004, 'occurred_at' => now()]);
    }
    meterScreenHelpOn();
    meterConsole();
    $html = (string) $this->get('/app/settings/profile')->assertOk()->getContent();

    expect(meterRow(meterPart($html, 'plan'), 'plan.usage.screen_help'))->toMatchArray(['value' => '0 of 5 looks left', 'line' => 'Used up until 1 Jan. Upgrade', 'bar' => 100])
        ->and($html)->toMatch('~<div class="el-meter el-set-group is-danger"\s+id="setting-plan.usage.screen_help"~')
        ->and(meterText(__('Used up until :date.', ['date' => '1 جنوری'], 'ur')))->toBe('1 جنوری تک ختم۔');
});

it('names the assistant on the meter as the ca_names flag says for the person, in English and Urdu', function (string $language) {
    meterOnFree(120, 68, 3 * 60);
    meterAssistOn();
    meterConsole($language);
    $row = function (): array {
        SettingsContext::forget();

        return meterRow(meterPart((string) $this->get('/app/settings/profile')->assertOk()->getContent(), 'plan'), 'plan.usage.live_assist') ?? [];
    };

    // Off for them: the old name, the new one nowhere.
    app(InterfaceFlags::class)->set(InterfaceFlags::CA_NAMES, false, 0, [], [], 'off');
    $old = $row();
    expect($old['title'] ?? null)->toBe(meterText(__('Live Assist', [], $language)))
        ->and($old['label'] ?? '')->toStartWith(meterText(__('Live Assist in calls, :value', ['value' => ''], $language)))
        ->and(implode(' ', $old))->not->toContain('Call Assistant')->not->toContain('کال اسسٹنٹ');

    // On their list: the new name, the old one nowhere.
    app(InterfaceFlags::class)->set(InterfaceFlags::CA_NAMES, false, 0, [], [$this->owner->id]);
    $new = $row();
    expect($new['title'] ?? null)->toBe(meterText(__('Call Assistant', [], $language)))
        ->and($new['label'] ?? '')->toStartWith(meterText(__('Call Assistant in calls, :value', ['value' => ''], $language)))
        ->and(implode(' ', $new))->not->toContain('Live Assist')->not->toContain('لائیو اسسٹ');
})->with(['en', 'ur']);

it('leaves Screen help off the meter until its flag is on for the person', function () {
    // Off, as this test is about (also in the flags-on run, which turns it on for everyone).
    app(InterfaceFlags::class)->set(InterfaceFlags::CA_SCREEN_HELP, false, 0, [], [], 'off');
    $pro = Plan::query()->where('key', 'pro')->firstOrFail();
    Workspace::query()->whereKey($this->owner->current_workspace_id)->update(['plan_id' => $pro->id, 'plan_expires_at' => now()->addMonth()]);
    meterConsole();
    expect(meterRow(meterPart((string) $this->get('/app/settings/profile')->assertOk()->getContent(), 'plan'), 'plan.usage.screen_help'))->toBeNull();

    meterScreenHelpOn();
    SettingsContext::forget();
    // Pro's 60 looks, none used: an empty bar.
    expect(meterRow(meterPart((string) $this->get('/app/settings/profile')->assertOk()->getContent(), 'plan'), 'plan.usage.screen_help'))
        ->toMatchArray(['value' => '60 of 60 looks left', 'bar' => 0]);
});

it('says the profile card\'s minutes in the console\'s language, and on a wide screen leaves them to This month beside it', function (string $language, string $words) {
    meterOnFree(120, 68, 3 * 60);
    meterConsole($language);
    $html = (string) $this->get('/app/settings')->assertOk()->getContent();
    preg_match('~<div class="el-pcard" data-profile-card>.*?</a>~s', $html, $card);

    expect(meterText($card[0] ?? ''))->toContain('<span class="el-set-only-narrow">'.$words.'</span>')
        ->and($html)->toContain('<section class="el-set-section el-set-only-wide"');
})->with([['en', '68 of 120 min this month'], ['ur', 'اس مہینے 120 میں سے 68 منٹ']]);
