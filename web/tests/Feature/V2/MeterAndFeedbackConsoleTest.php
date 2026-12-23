<?php

declare(strict_types=1);

use App\Filament\Support\SettingsContext;
use App\Livewire\SendFeedback;
use App\Models\AppFeedback;
use App\Models\AssistSession;
use App\Models\AssistUsage;
use App\Models\Plan;
use App\Models\UsageLedgerEntry;
use App\Models\Workspace;
use App\Services\Accounts\SettingsRegistry;
use App\Services\Feedback\AppFeedbacks;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * PR-H02 and PR-H09 in the console. The account menu has Send feedback (a small window: the kind as chips, the words,
 * Send) and WhatsApp support (the support number's wa.me link in a new tab; gone when the server has no number).
 * Settings › Profile has the month's meter: "52 of 120 free minutes left this month" with a thin bar, "Live Assist:
 * 12 of 15 minutes left", the day both start again and, on Free, Upgrade. A plan without a limit has no bar and no
 * "left". English and Urdu.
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

it('shows the month\'s meter on Settings › Profile: minutes left of Free\'s, a thin bar, Live Assist, the reset day and Upgrade', function () {
    $this->travelTo(now()->setDate(2026, 12, 18)->setTime(10, 0));
    meterOnFree(120, 68, 3 * 60);
    meterConsole();
    $html = (string) $this->get('/app/settings/profile')->assertOk()->getContent();

    expect($html)->toContain('data-setting="profile.meter"');
    $text = meterText($html);
    expect($text)->toContain('52 of 120 free minutes left this month')
        ->toContain(oldNameNow('Live Assist: 12 of 15 minutes left'))->not->toContain(otherNameNow())
        ->and(preg_match('~<span class="el-meter-reset">(.*?)</span>~s', $html, $reset))->toBe(1)
        ->and(meterText($reset[1]))->toBe('Resets 1 Jan 2027')
        ->and($html)->toMatch('~<span class="el-meter-bar" role="progressbar"[^>]*aria-valuenow="68" aria-valuemin="0" aria-valuemax="120"~')
        ->toMatch('~<a href="[^"]+" class="el-btn el-btn-primary[^"]*" data-meter-upgrade>Upgrade</a>~');
});

it('shows the meter in Urdu', function () {
    $this->travelTo(now()->setDate(2026, 12, 18)->setTime(10, 0));
    meterOnFree(120, 68, 3 * 60);
    meterConsole('ur');
    $text = meterText((string) $this->get('/app/settings/profile')->assertOk()->getContent());

    expect($text)->toContain(meterText(__(':left of :limit free minutes left this month', ['left' => '52', 'limit' => '120'], 'ur')))
        ->toContain(meterText(__(oldNameNow('Live Assist: :left of :limit minutes left'), ['left' => '12', 'limit' => '15'], 'ur')))
        ->and(__(':left of :limit free minutes left this month', [], 'ur'))->not->toBe(':left of :limit free minutes left this month')
        ->and(__('Live Assist: :left of :limit minutes left', [], 'ur'))->not->toBe('Live Assist: :left of :limit minutes left');
});

it('has no bar and no "left" on a plan without a minutes limit, and no Upgrade off Free', function () {
    $pro = Plan::query()->where('key', 'pro')->firstOrFail();
    $pro->forceFill(['monthly_minutes' => null])->save();
    Workspace::query()->whereKey($this->owner->current_workspace_id)->update(['plan_id' => $pro->id, 'plan_expires_at' => now()->addMonth()]);
    UsageLedgerEntry::query()->create(['workspace_id' => $this->owner->current_workspace_id, 'user_id' => $this->owner->id, 'source' => 'server', 'report_id' => 'meter-pro',
        'use_case' => 'final_transcript', 'provider' => 'assemblyai', 'duration_ms' => 340 * 60000, 'channels' => 1, 'billed_ms' => 340 * 60000,
        'unit_price_usd' => 0, 'cost_usd' => 0, 'billable' => true, 'occurred_at' => now()]);
    meterConsole();
    $html = (string) $this->get('/app/settings/profile')->assertOk()->getContent();
    preg_match('~<section[^>]*data-setting="profile.meter".*?</section>~s', $html, $card);
    $meter = meterText($card[0] ?? '');

    expect($meter)->toContain('340 minutes used this month')->not->toContain('free minutes left')
        ->and($meter)->toContain(oldNameNow('Live Assist:'))
        // Live Assist's bar, and Screen help's once its flag is on for everyone (the flags-on run).
        ->and(substr_count($card[0] ?? '', 'role="progressbar"'))->toBe(1 + count(rowsNow(InterfaceFlags::CA_SCREEN_HELP, ['Screen help'])))
        ->and($card[0] ?? '')->not->toContain('data-meter-upgrade');
});

it('leaves the meter off the classic Settings › Profile, and search finds it only in the new look', function () {
    meterOnFree(120, 68, 3 * 60);
    SettingsContext::forget();
    $this->actingAs($this->owner->fresh(), 'web');
    $html = (string) $this->get('/app/settings/profile')->assertOk()->getContent();

    expect($html)->not->toContain('data-setting="profile.meter"')->not->toContain('free minutes left')
        ->and(SettingsRegistry::byId()['profile.meter']['requires'] ?? null)->toBe(['v2' => true]);
});

it('writes the reset day in Urdu words in Urdu', function () {
    $this->travelTo(now()->setDate(2026, 12, 18)->setTime(10, 0));
    meterOnFree(120, 68, 3 * 60);
    meterConsole('ur');
    $html = (string) $this->get('/app/settings/profile')->assertOk()->getContent();
    preg_match('~<span class="el-meter-reset">(.*?)</span>~s', $html, $reset);

    expect(meterText($reset[1] ?? ''))->toBe('1 جنوری 2027 کو دوبارہ شروع ہوگا');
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

/** Screen help (CA-C1) on for everyone: its looks show on the meter. */
function meterScreenHelpOn(): void
{
    app(InterfaceFlags::class)->set(InterfaceFlags::CA_SCREEN_HELP, true, 0, [], [], 'everyone');
}

it('says Live Assist has no time limit for the super admin, with no bar for it, in English and Urdu', function (string $language) {
    $this->owner->forceFill(['is_super_admin' => true])->save();
    meterScreenHelpOn();
    meterOnFree(120, 68, 3 * 3600 + 900);
    meterConsole($language);
    $html = (string) $this->get('/app/settings/profile')->assertOk()->getContent();
    preg_match('~<section[^>]*data-setting="profile.meter".*?</section>~s', $html, $card);
    $meter = meterText($card[0] ?? '');

    expect($meter)->toContain(meterText(__(oldNameNow('Live Assist: No time limit'), [], $language)))
        ->not->toContain(meterText(__(oldNameNow('Live Assist: :left of :limit minutes left'), ['left' => '180', 'limit' => '180'], $language)))
        // Nor for Screen help's looks (CA-A10).
        ->toContain(meterText(__('Screen help: No limit', [], $language)))
        // The minutes' bar only: none for Live Assist or Screen help.
        ->and(substr_count($card[0] ?? '', 'role="progressbar"'))->toBe(1);
})->with(['en', 'ur']);

it('shows Screen help\'s looks left this month with a bar, from the same numbers as the apps, in English and Urdu', function (string $language) {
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
    $html = (string) $this->get('/app/settings/profile')->assertOk()->getContent();
    preg_match('~<section[^>]*data-setting="profile.meter".*?</section>~s', $html, $card);

    // Free's 5 looks, two pictures sent; the question without a picture is no look.
    expect(meterText($card[0] ?? ''))->toContain(meterText(__('Screen help: :left of :limit looks left', ['left' => '3', 'limit' => '5'], $language)))
        ->and($card[0] ?? '')->toMatch('~<span class="el-meter-bar" role="progressbar" aria-label="'.preg_quote(e(__('Screen help this month', [], $language)), '~').'" aria-valuenow="2" aria-valuemin="0" aria-valuemax="5"~')
        ->and(__('Screen help: :left of :limit looks left', [], 'ur'))->not->toBe('Screen help: :left of :limit looks left')
        ->and(__('Screen help this month', [], 'ur'))->not->toBe('Screen help this month')
        ->and(__('Screen help: No limit', [], 'ur'))->not->toBe('Screen help: No limit');
})->with(['en', 'ur']);

it('names the assistant on the meter as the ca_names flag says for the person, in English and Urdu', function (string $language) {
    meterOnFree(120, 68, 3 * 60);
    meterConsole($language);
    $card = function (): string {
        SettingsContext::forget();
        preg_match('~<section[^>]*data-setting="profile.meter".*?</section>~s', (string) $this->get('/app/settings/profile')->assertOk()->getContent(), $card);

        return $card[0] ?? '';
    };
    $words = fn (string $key): string => meterText(__($key, ['left' => '12', 'limit' => '15'], $language));

    // Off for them: the old name, the new one nowhere (Free's 15 minutes, 3 used).
    app(InterfaceFlags::class)->set(InterfaceFlags::CA_NAMES, false, 0, [], [], 'off');
    $old = $card();
    expect(meterText($old))->toContain($words('Live Assist: :left of :limit minutes left'))
        ->not->toContain('Call Assistant')->not->toContain('کال اسسٹنٹ')
        ->and($old)->toContain('aria-label="'.e(__('Live Assist this month', [], $language)).'"');

    // On their list: the new name, the old one nowhere.
    app(InterfaceFlags::class)->set(InterfaceFlags::CA_NAMES, false, 0, [], [$this->owner->id]);
    $new = $card();
    expect(meterText($new))->toContain($words('Call Assistant: :left of :limit minutes left'))
        ->not->toContain('Live Assist')->not->toContain('لائیو اسسٹ')
        ->and($new)->toContain('aria-label="'.e(__('Call Assistant this month', [], $language)).'"');
})->with(['en', 'ur']);

it('leaves Screen help off the meter until its flag is on for the person', function () {
    // Off, as this test is about (also in the flags-on run, which turns it on for everyone).
    app(InterfaceFlags::class)->set(InterfaceFlags::CA_SCREEN_HELP, false, 0, [], [], 'off');
    $pro = Plan::query()->where('key', 'pro')->firstOrFail();
    Workspace::query()->whereKey($this->owner->current_workspace_id)->update(['plan_id' => $pro->id, 'plan_expires_at' => now()->addMonth()]);
    meterConsole();
    $html = (string) $this->get('/app/settings/profile')->assertOk()->getContent();
    preg_match('~<section[^>]*data-setting="profile.meter".*?</section>~s', $html, $card);
    expect(meterText($card[0] ?? ''))->toContain(oldNameNow('Live Assist:'))->not->toContain('Screen help');

    meterScreenHelpOn();
    SettingsContext::forget();
    $html = (string) $this->get('/app/settings/profile')->assertOk()->getContent();
    preg_match('~<section[^>]*data-setting="profile.meter".*?</section>~s', $html, $card);
    // Pro's minutes, Live Assist and now Screen help, each with its bar.
    expect(meterText($card[0] ?? ''))->toContain('Screen help: 60 of 60 looks left')
        ->and(substr_count($card[0] ?? '', 'role="progressbar"'))->toBe(3);
});
