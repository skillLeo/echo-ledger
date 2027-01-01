<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Filament\Pages\WorkspaceSettings;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\UpgradeFlow;
use App\Models\AssistSession;
use App\Models\AssistUsage;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Assist\AssistPlans;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\Help\Guides;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/../Assist/Support/assist_helpers.php';

/*
 * The console for launch: Live Assist's time left where the plan is shown (PR-C02), and the console's words that were
 * still English in Urdu (QA-M13): Help's guide headings, the Workspace roles guide and the Library's plan notice.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
});

/** [$user]'s console in [$language] (Settings › Profile › Language, the new frame), signed in. */
function launchConsoleAs(object $test, User $user, string $language): User
{
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $prefs = is_array($user->console_preferences) ? $user->console_preferences : [];
    $prefs['shell'] = ['app_language' => $language];
    $user->forceFill(['console_preferences' => $prefs])->save();
    app('auth')->forgetGuards();
    SettingsContext::forget();
    $test->actingAs($user->fresh(), 'web');
    app()->setLocale($language);

    return $user->fresh();
}

/** The page's words without markup or the isolates Urdu puts around a value. */
function launchConsoleWords(string $html): string
{
    $text = html_entity_decode(strip_tags(preg_replace('#<(script|style)\b.*?</\1>#is', '', $html) ?? ''), ENT_QUOTES);

    return preg_replace('/\s+/u', ' ', str_replace(["\u{2068}", "\u{2069}"], '', $text)) ?? '';
}

/** The Plan & billing page's Call Assistant meter: what a screen reader hears, its name and its value, as shown. */
function launchAssistMeter(string $html): ?array
{
    $found = preg_match('#id="setting-plan\.usage\.live_assist"[^>]*aria-label="([^"]*)">\s*<div class="el-meter-top">\s*<span class="el-set-title">([^<]*)</span>.*?<bdi>([^<]*)</bdi>#su', $html, $m);

    return $found === 1 ? ['label' => html_entity_decode($m[1], ENT_QUOTES), 'title' => html_entity_decode($m[2], ENT_QUOTES), 'value' => html_entity_decode($m[3], ENT_QUOTES)] : null;
}

/** A finished live session (or Practice) of [$user] this month that ran [$minutes] and cost [$usd]. */
function launchAssistUsed(User $user, int $minutes, float $usd = 0.0, bool $practice = false): void
{
    $session = AssistSession::query()->create(['workspace_id' => $user->current_workspace_id, 'user_id' => $user->id, 'mode' => 'fast',
        'practice' => $practice, 'platform' => 'desktop', 'status' => 'ended', 'started_at' => now()->subMinutes($minutes + 1),
        'ended_at' => now()->subMinute(), 'seconds_used' => $minutes * 60]);
    if ($usd > 0) {
        AssistUsage::query()->create(['assist_session_id' => $session->id, 'user_id' => $user->id, 'workspace_id' => $user->current_workspace_id,
            'suggestion_id' => 'sug-'.$session->id, 'provider' => 'anthropic', 'model' => 'claude-haiku', 'mode' => 'fast', 'kind' => 'suggestion',
            'cost_usd' => $usd, 'occurred_at' => now()->subMinute()]);
    }
}

describe('Live Assist time left (PR-C02)', function () {
    beforeEach(function () {
        // In the middle of a month, so the minutes before now (launchAssistUsed()) count in the same month.
        $this->travelTo(Carbon::parse('2026-12-15 08:00:00', 'UTC'));
    });

    it('shows Free\'s live minutes left and Practice\'s under Plan & usage and on the Overview, as they are used', function () {
        $user = launchConsoleAs($this, assistPerson('free')->user, 'en');

        $plan = launchConsoleWords((string) $this->get(EditProfile::settingsUrl('plan'))->assertOk()->getContent());
        expect($plan)->toContain(oldNameNow('Live Assist 15 of 15 min left'))->toContain('Practice: 30 minutes left')->not->toContain(otherNameNow());
        $html = (string) $this->get(EditProfile::settingsUrl('plan'))->getContent();
        expect($html)->toContain('id="setting-plan.usage.live_assist"');

        launchAssistUsed($user, 5);
        launchAssistUsed($user, 12, practice: true);
        SettingsContext::forget();
        $plan = launchConsoleWords((string) $this->get(EditProfile::settingsUrl('plan'))->assertOk()->getContent());
        expect($plan)->toContain('10 of 15 min left')->toContain('Practice: 18 minutes left');

        $overview = launchConsoleWords((string) $this->get('/app/settings')->assertOk()->getContent());
        expect($overview)->toContain('10 of 15 min left');
    });

    it('counts Pro\'s time in minutes, as Transcription does, and no time left once the month\'s AI budget is spent, with captions still working', function () {
        $user = launchConsoleAs($this, assistPerson('pro')->user, 'en');
        launchAssistUsed($user, 50);

        $html = launchConsoleWords((string) $this->get(EditProfile::settingsUrl('plan'))->assertOk()->getContent());
        expect($html)->toContain('250 of 300 min left')->not->toContain('of 5 hours left');

        $budget = (float) AssistPlans::config('pro', Plan::query()->where('key', 'pro')->first())['cents'] / 100;
        launchAssistUsed($user, 1, usd: $budget);
        SettingsContext::forget();
        $html = launchConsoleWords((string) $this->get(EditProfile::settingsUrl('plan'))->assertOk()->getContent());
        expect($html)->toContain('0 of 300 min left')->toContain('Captions keep working.');
    });

    it('shows Practice only on a plan without live minutes, and nothing to a person without Live Assist', function () {
        config(['assist.plans.free.live_modes' => []]);
        launchConsoleAs($this, assistPerson('free')->user, 'en');
        $html = launchConsoleWords((string) $this->get(EditProfile::settingsUrl('plan'))->assertOk()->getContent());
        expect($html)->toContain('Practice: 30 minutes left')->toContain(oldNameNow('Live Assist in calls is not in your plan'));

        launchConsoleAs($this, assistPerson('pro', flag: false)->user, 'en');
        $html = (string) $this->get(EditProfile::settingsUrl('plan'))->assertOk()->getContent();
        expect($html)->not->toContain('setting-plan.usage.live_assist')->not->toContain('Practice:');
    });

    it('says the super admin has no time limit, as Call Assistant sessions does, not a number of hours', function () {
        $user = assistPerson('free')->user;
        $user->forceFill(['is_super_admin' => true])->save();
        app(InterfaceFlags::class)->set(InterfaceFlags::CA_NAMES, true, 0, [], [], 'everyone');
        launchConsoleAs($this, $user, 'en');

        // The meter itself: its name, its value and what a screen reader hears, not only words somewhere on the page.
        $html = (string) $this->get(EditProfile::settingsUrl('plan'))->assertOk()->getContent();
        expect(launchAssistMeter($html))->toBe(['label' => 'Call Assistant in calls, No time limit', 'title' => 'Call Assistant', 'value' => 'No time limit']);
        $plan = launchConsoleWords($html);
        expect($plan)->toContain('No time limit')->toContain('Practice: No time limit')->not->toContain('hours left')
            ->not->toMatch('/Practice: [\d,]+ (hours?|minutes?)/')->not->toMatch('/[\d,]+ (hours?|minutes?) of [\d,]+ (hours?|minutes?) left/');

        launchConsoleAs($this, $user, 'ur');
        $html = (string) $this->get(EditProfile::settingsUrl('plan'))->assertOk()->getContent();
        expect(launchAssistMeter($html))->toBe(['label' => "کالز میں کال اسسٹنٹ، \u{2068}وقت کی کوئی حد نہیں\u{2069}", 'title' => 'کال اسسٹنٹ', 'value' => 'وقت کی کوئی حد نہیں']);
        $plan = launchConsoleWords($html);
        expect($plan)->toContain('وقت کی کوئی حد نہیں')->toContain('مشق: وقت کی کوئی حد نہیں')->not->toContain('گھنٹے باقی')
            ->not->toMatch('/مشق: [\d,]+/u');
    });

    it('reads in Urdu', function () {
        launchConsoleAs($this, assistPerson('free')->user, 'ur');

        $html = launchConsoleWords((string) $this->get(EditProfile::settingsUrl('plan'))->assertOk()->getContent());
        expect($html)->toContain(oldNameNow('لائیو اسسٹ'))->toContain('15 میں سے 15 منٹ باقی')->toContain('مشق: 30 منٹ باقی')
            ->not->toContain('minutes left');
    });
});

describe('Urdu leftovers (QA-M13)', function () {
    it('gives every section of the guide an Urdu heading in Help, without version notes, and keeps English as written', function () {
        $guides = app(Guides::class)->all();
        app()->setLocale('ur');
        foreach ($guides as $section) {
            $heading = Guides::heading($section);
            expect($heading)->not->toBe($section['title'], "No Urdu heading for “{$section['title']}” in lang/ur/help_context.php")
                ->and($heading)->not->toContain('since');
        }
        app()->setLocale('en');
        foreach ($guides as $section) {
            expect(Guides::heading($section))->toBe($section['title']);
        }

        $user = launchConsoleAs($this, Fx::user(), 'ur');
        $ur = launchConsoleWords((string) $this->get('/app/help')->assertOk()->getContent());
        expect($ur)->toContain('Windows ایپ انسٹال کریں')->toContain('کال کے بعد')->toContain('کچھ غلط ہے؟')
            ->not->toContain('Install the Windows app')->not->toContain('(since v1.6)');
        $open = launchConsoleWords((string) $this->get('/app/help?guide=after-a-call')->assertOk()->getContent());
        expect($open)->toContain('گائیڈ ابھی صرف انگریزی میں ہے۔');

        launchConsoleAs($this, $user, 'en');
        $en = launchConsoleWords((string) $this->get('/app/help?guide=after-a-call')->assertOk()->getContent());
        expect($en)->toContain('Install the Windows app')->toContain('Plans and your own transcription key (since v1.6)')
            ->not->toContain('The guide is in English for now.');
    });

    it('shows the Workspace roles guide in Urdu, and in English as before', function () {
        $owner = Fx::user(['name' => 'Bilal Qureshi']);
        app(Workspaces::class)->addMember(Workspace::query()->findOrFail($owner->current_workspace_id), Fx::user());
        $url = WorkspaceSettings::getUrl(panel: 'app');

        launchConsoleAs($this, $owner, 'ur');
        $ur = launchConsoleWords((string) $this->get($url)->assertOk()->getContent());
        expect($ur)->toContain('ہر کردار کیا کر سکتا ہے')->toContain('ریکارڈ، اپ لوڈ، امپورٹ')->toContain('صرف کھول سکتا ہے')
            ->toContain('ممبرز اور ناظرین')->toContain('اجازت')
            ->not->toContain('What each role may do')->not->toContain('Record, upload, import')->not->toContain('open only');
        expect(str_replace(["\u{2068}", "\u{2069}"], '', (string) $this->get($url)->getContent()))->toContain('aria-label="ریکارڈ، اپ لوڈ، امپورٹ: ہاں"');

        launchConsoleAs($this, $owner, 'en');
        $en = (string) $this->get($url)->assertOk()->getContent();
        expect(launchConsoleWords($en))->toContain('What each role may do')->toContain('Record, upload, import')->toContain('members and viewers')
            ->and($en)->toContain('aria-label="Record, upload, import: yes"')->toContain('>May</th>');
    });

    it('words the Library\'s Add key notice in Urdu', function () {
        $user = launchConsoleAs($this, settingsFreeWithoutKey(), 'ur');
        $html = launchConsoleWords((string) $this->get('/app/sessions')->assertOk()->getContent());
        expect($html)->toContain('ٹرانسکرپٹ آپ کی اپنی Groq کلید سے بنتے ہیں۔')->toContain('کلید شامل کریں')
            ->not->toContain('Transcripts use your own Groq key.');

        launchConsoleAs($this, $user, 'en');
        expect(launchConsoleWords((string) $this->get('/app/sessions')->getContent()))->toContain('Transcripts use your own Groq key.')->toContain('Add key');
    });
});

/** A person on Free with no Groq key, on a Free that has no platform minutes (the Library asks for a key). */
function settingsFreeWithoutKey(): User
{
    $free = Plan::query()->where('key', 'free')->firstOrFail();
    $free->forceFill(['monthly_minutes' => 0, 'engines' => ['own_groq', 'on_device']])->save();
    $features = (array) $free->features;
    $features['platform_transcription'] = false;
    $free->forceFill(['features' => $features])->save();
    $user = Fx::user();
    Workspace::query()->whereKey($user->current_workspace_id)->update(['plan_id' => $free->id, 'plan_expires_at' => null]);

    return $user->fresh();
}

it('gives the refund rule and the policy on the Pay page, in English and Urdu (QA-H06)', function () {
    $owner = launchConsoleAs($this, Fx::user(), 'en');
    app(SettingsRepository::class)->setMany(['payment.bank' => 'Example Bank', 'payment.account_title' => 'EXAMPLE PRIVATE LIMITED',
        'payment.account_number' => '0123456789', 'payment.iban' => 'PK36SCBL0000001123456702']);
    $request = app(UpgradeRequests::class)->create($owner, (int) $owner->current_workspace_id, 'pro', null);
    SettingsContext::forget();

    $en = (string) $this->get(UpgradeFlow::payUrl($request))->assertOk()->getContent();
    expect(launchConsoleWords($en))->toContain('ask within 14 days of your first payment and we refund it in full.')->toContain('Read the refund policy')
        ->and($en)->toContain('href="'.route('site.refund').'"');

    launchConsoleAs($this, $owner, 'ur');
    expect(launchConsoleWords((string) $this->get(UpgradeFlow::payUrl($request))->assertOk()->getContent()))
        ->toContain('پہلی ادائیگی کے 14 دن کے اندر کہیں')->toContain('رقم کی واپسی کی پالیسی پڑھیں');
});
