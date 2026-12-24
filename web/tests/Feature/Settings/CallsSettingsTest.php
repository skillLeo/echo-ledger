<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Filament\Support\NavFrame;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\Shell;
use App\Models\CallDeclinedOffer;
use App\Models\CallRule;
use App\Models\User;
use App\Services\Accounts\SettingsIndex;
use App\Services\Accounts\SettingsRegistry;
use App\Services\CallRules;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Settings › Calls & meetings in the console (PARITY §2): the account's part of the apps' page, kept by the server for
 * every device (CallRules, contract 2.0.0-w) while call rules are on: After each call, When to ask, Don't keep short
 * calls, and the rules for an app or a contact, in the apps' words. A contact's Don't record asks first and says what
 * it does honestly (decision 25).
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->person = Fx::user(['name' => 'Sana Malik']);
    $this->actingAs($this->person, 'web');
});

function callsOn(User $user): void
{
    app(InterfaceFlags::class)->set(InterfaceFlags::CALL_RULES, false, 0, [], [$user->id]);
    SettingsContext::forget();
}

function callsPage(): Testable
{
    SettingsContext::forget();

    return Livewire::test(EditProfile::class, ['subpage' => 'calls']);
}

function callsSettings(User $user): array
{
    return app(CallRules::class)->settings($user->fresh());
}

function callsHtml(object $test, User $user): string
{
    SettingsContext::forget();

    return html_entity_decode((string) $test->actingAs($user->fresh(), 'web')->get(EditProfile::settingsUrl('calls'))->assertOk()->getContent(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

it('is there only while call rules are on for the person, with the apps\' four choices and their help lines', function () {
    $this->get(EditProfile::settingsUrl('calls'))->assertNotFound();
    expect((string) $this->get(EditProfile::settingsUrl())->getContent())->not->toContain('Calls &amp; meetings');

    callsOn($this->person);
    $html = callsHtml($this, $this->person);
    foreach (['calls.after', 'calls.ask_when', 'calls.short_calls', 'calls.rules', 'calls.offers_reset'] as $id) {
        expect($html)->toContain('id="setting-'.$id.'"');
    }
    expect($html)->toContain('Ask me')->toContain('A small card after each call.')
        ->toContain('Transcribe every call')->toContain('Save audio only')->toContain('No question. Transcribe later from the Library if you want.')
        ->toContain("Don't record calls")->toContain('Calls are not recorded. You can still record one from the pill or Record.')
        ->toContain('After the call (recommended)')->toContain('At the start of the call')
        ->toContain("Automatically recorded calls shorter than 30 seconds, and missed calls, aren't kept. This is your account's setting, the same on your computers and the website. The phone keeps its own setting for short calls.")
        // The phone keeps its own After each call and short calls: no line says every device.
        ->toContain("This is your account's setting, the same on your computers and the website. The phone keeps its own After each call setting.")
        ->toContain('For a contact or an app, on your computers and the website. The phone keeps its own After each call setting.')
        ->not->toContain('every device')
        ->toContain('No rules yet.')->not->toContain('this computer');
    // Ask me is the account's until it chooses, and When to ask shows under it.
    expect(preg_match_all('/role="radio" aria-checked="true"[^>]*data-call-choice="([a-z_]+)"/', $html, $m))->toBe(1)
        ->and($m[1])->toBe(['ask']);
});

it('saves After each call, When to ask and short calls for the account, one version each, as the apps read them', function () {
    callsOn($this->person);
    $page = callsPage();
    $version = callsSettings($this->person)['version'];

    $page->call('setCallChoice', 'always_audio')->assertReturned(true);
    expect(callsSettings($this->person))->toMatchArray(['after_call' => 'always_audio', 'version' => $version + 1]);
    // When to ask belongs to Ask me.
    expect(callsHtml($this, $this->person))->not->toContain('id="setting-calls.ask_when"');
    $page->call('setCallChoice', 'off')->assertReturned(true);
    expect(callsSettings($this->person)['after_call'])->toBe('dont_record');
    $page->call('setCallChoice', 'sometimes')->assertReturned(false);
    expect(callsSettings($this->person)['after_call'])->toBe('dont_record');

    $page->call('setCallChoice', 'ask')->call('setCallAskWhen', 'start')->assertReturned(true);
    expect(callsSettings($this->person)['ask_when'])->toBe('at_start');
    $page->call('setShortCalls', false)->assertReturned(true);
    expect(callsSettings($this->person)['short_calls'])->toBe('keep');

    // What a device is given.
    expect(app(CallRules::class)->payload($this->person->fresh()))->toMatchArray(['after_call' => 'ask', 'ask_when' => 'at_start', 'short_calls' => 'keep']);

    // Reset puts the apps' defaults back.
    callsPage()->callAction('resetPage');
    expect(callsSettings($this->person))->toMatchArray(['after_call' => 'ask', 'ask_when' => 'after_call', 'short_calls' => 'dont_keep']);
});

it('adds, changes and removes rules for an app and a contact; a contact\'s Don\'t record asks first and says what it does', function () {
    callsOn($this->person);
    $page = callsPage();
    $page->set('callRuleApp', 'zoom')->set('callRuleAppAction', 'always_transcribe')->call('addAppCallRule')->assertReturned(true);
    $zoom = CallRule::query()->where('user_id', $this->person->id)->where('kind', 'source')->sole();
    expect($zoom->source_app)->toBe('zoom')->and($zoom->action)->toBe('always_transcribe');
    // An app's Don't record needs no question.
    $page->call('setCallRuleAction', $zoom->id, 'dont_record')->assertReturned(true);
    expect($zoom->fresh()->action)->toBe('dont_record');

    $page->set('callRuleName', '  Ahmed   Khan ')->set('callRuleNameAction', 'always_audio')->call('addContactCallRule')->assertReturned(true)->assertSet('callRuleName', '');
    $ahmed = CallRule::query()->where('user_id', $this->person->id)->where('kind', 'contact')->sole();
    expect($ahmed->name)->toBe('Ahmed Khan')->and($ahmed->action)->toBe('always_audio');

    // Don't record for a contact: asked first, saved only on Don't record.
    $page->call('setCallRuleAction', $ahmed->id, 'dont_record')->assertReturned(false)->assertActionMounted('dontRecordContact');
    expect($ahmed->fresh()->action)->toBe('always_audio');
    $page->callMountedAction()->assertHasNoActionErrors();
    expect($ahmed->fresh()->action)->toBe('dont_record');

    $page->set('callRuleName', 'Bilal')->set('callRuleNameAction', 'dont_record')->call('addContactCallRule')->assertReturned(false)->assertActionMounted('dontRecordContact');
    expect(CallRule::query()->where('user_id', $this->person->id)->where('name', 'Bilal')->exists())->toBeFalse();
    $page->callMountedAction();
    expect(CallRule::query()->where('user_id', $this->person->id)->where('name', 'Bilal')->value('action'))->toBe('dont_record');

    // A rule from the phone for a contact group: listed, read only.
    app(CallRules::class)->save($this->person->fresh(), ['kind' => 'group', 'group' => 'favourites', 'action' => 'always_transcribe']);
    // A contact rule other than Don't record next to Zoom's Don't record: the computer app's order is said.
    app(CallRules::class)->save($this->person->fresh(), ['kind' => 'contact', 'name' => 'Sara', 'action' => 'always_transcribe']);
    $html = callsHtml($this, $this->person);
    expect($html)->toContain('Ahmed Khan')->toContain('Stops and deletes the recording as soon as Ahmed Khan is known')
        ->toContain('Favourites')->toContain('Transcribe every call · Set on the phone')->toContain('Zoom')
        ->toContain("In the computer app, Zoom's Don't record applies before the caller is known.")
        ->toContain('aria-label="Choice for Ahmed Khan"')->toContain('aria-label="Remove the rule for Ahmed Khan"');
    preg_match('~data-call-rule="[^"]+"[^>]*>(?:(?!data-call-rule=).)*Favourites.*?</div>~s', $html, $favourites);
    expect($favourites[0] ?? '')->not->toContain('<select');

    $page->call('removeCallRule', $ahmed->id)->assertReturned(true);
    expect(CallRule::query()->whereKey($ahmed->id)->exists())->toBeFalse();

    // Someone else's rule is not this person's to change.
    $other = Fx::user();
    [$theirs] = app(CallRules::class)->save($other, ['kind' => 'source', 'source_app' => 'slack', 'action' => 'ask']);
    $page->call('setCallRuleAction', $theirs->id, 'dont_record')->assertReturned(false);
    expect($theirs->fresh()->action)->toBe('ask');
});

it('offers every turned-down "Always …?" again, and says Done', function () {
    callsOn($this->person);
    app(CallRules::class)->decline($this->person, ['kind' => 'source', 'source_app' => 'zoom']);
    expect(CallDeclinedOffer::query()->where('user_id', $this->person->id)->count())->toBe(1);
    callsPage()->call('showCallOffersAgain')->assertReturned(true)->assertSet('callOffersDone', true)->assertSee('Done');
    expect(CallDeclinedOffer::query()->where('user_id', $this->person->id)->count())->toBe(0);
});

it('is found by Settings search with its value, and is the Recording group of the new frame', function () {
    callsOn($this->person);
    app(CallRules::class)->updateSettings($this->person, ['after_call' => 'always_audio']);
    $ids = fn (string $query): array => array_map(fn (array $hit): string => (string) $hit['entry']['id'], (new SettingsIndex(SettingsRegistry::entries()))->search($query)['settings']);
    expect($ids('after each call')[0] ?? null)->toBe('calls.after')->and($ids('call rules'))->toContain('calls.rules');
    $this->actingAs($this->person->fresh(), 'web');
    SettingsContext::forget();
    expect(SettingsContext::current()?->value(SettingsRegistry::byId()['calls.after']))->toBe('Save audio only');

    foreach (['ui_v2.shell', 'ui_v2.library'] as $flag) {
        app(InterfaceFlags::class)->set($flag, false, 0, [], [$this->person->id]);
    }
    $this->get(EditProfile::settingsUrl('calls'))->assertOk();
    $groups = collect(NavFrame::settingsGroups())->keyBy('key');
    expect($groups->keys()->first())->toBe('recording')
        ->and($groups['recording']['label'])->toBe('Recording')
        ->and(array_column($groups['recording']['pages'], 'label'))->toBe(['Calls & meetings']);
});

it('says it all in Urdu, with the apps\' own words', function () {
    callsOn($this->person);
    Shell::remember($this->person, 'app_language', 'ur');
    foreach (['ui_v2.shell', 'ui_v2.library'] as $flag) {
        app(InterfaceFlags::class)->set($flag, false, 0, [], [$this->person->id]);
    }
    $html = (string) preg_replace('/[\x{2066}-\x{2069}]/u', '', callsHtml($this, $this->person));
    expect($html)->toContain('ہر کال کے بعد')->toContain('مجھ سے پوچھیں')->toContain('ہر کال ٹرانسکرائب کریں')->toContain('کالز ریکارڈ نہ کریں')
        ->toContain('کب پوچھیں')->toContain('چھوٹی کالز نہ رکھیں')->toContain('کال کے قواعد')->toContain('قاعدہ شامل کریں')
        ->toContain('یہ پیشکشیں دوبارہ دکھائیں')
        ->toContain('جو کالز خودکار ریکارڈ ہوں اور 30 سیکنڈ سے چھوٹی ہوں، اور مسڈ کالز، نہیں رکھی جاتیں۔');
    // Every word the page shares with the computer app is the computer app's own Urdu.
    $desktop = json_decode((string) file_get_contents(base_path('../desktop/src/i18n/ur.json')), true);
    $web = json_decode((string) file_get_contents(lang_path('ur.json')), true);
    foreach (['After each call', 'Ask me', 'A small card after each call.', "Don't keep short calls", 'Call rules', 'Choice for :name',
        'Stops and deletes the recording as soon as :name is known', "Don't record calls with :name?", 'Set on the phone'] as $key) {
        expect($web[$key] ?? null)->toBe($desktop[$key] ?? 'missing', $key);
    }
});

it('saves nothing once call rules are off for the person, as the apps\' API, and Add rule follows what is typed', function () {
    callsOn($this->person);
    $page = callsPage();
    // Add rule is off while the name box is empty in the browser itself, never from the last round trip, so Enter right
    // after typing a name adds it (the name goes with the submit).
    $html = (string) $page->html();
    expect($html)->toContain('x-bind:disabled="! String($wire.callRuleName ?? \'\').trim()" data-call-rule-add')
        ->and((bool) preg_match('/<button[^>]*\sdisabled[\s>=][^>]*data-call-rule-add/', $html))->toBeFalse();
    $page->set('callRuleName', 'Omar Sheikh')->call('addContactCallRule')->assertReturned(true);
    $rules = fn (): int => CallRule::query()->where('user_id', $this->person->id)->count();
    expect($rules())->toBe(1);

    app(InterfaceFlags::class)->set(InterfaceFlags::CALL_RULES, false, 0, [], [], 'off');
    SettingsContext::forget();
    $page->call('setCallChoice', 'always_audio')->assertReturned(false)
        ->call('setShortCalls', false)->assertReturned(false)
        ->call('removeCallRule', (string) CallRule::query()->where('user_id', $this->person->id)->value('id'))->assertReturned(false)
        ->set('callRuleName', 'Bilal')->call('addContactCallRule')->assertReturned(false)
        ->call('showCallOffersAgain')->assertReturned(false);
    expect(callsSettings($this->person)['after_call'])->not->toBe('always_audio')
        ->and(callsSettings($this->person)['short_calls'])->not->toBe('keep')
        ->and($rules())->toBe(1);
});
