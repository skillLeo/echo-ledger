<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Auth\EditProfile;
use App\Filament\Support\NavFrame;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\Shell;
use App\Models\Plan;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\SettingsRegistry;
use App\Services\Workspaces\Workspaces;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Settings in two levels on the web console (docs/PLAN_V2_1_POLISH.md UX-11 and DES-05, the desktop's
 * SettingsPagesV2 GroupParts): with the three-level frame the panel holds the search and the groups, and a group's page
 * holds each of its pages as a titled section (the page's title a level-2 heading, its own section titles level 3).
 * No inner list and no "‹ Settings". Every older page address still opens, at its section, and every search result
 * still lands on its row. The classic console keeps its list and its way back (ClassicGoldenTest too).
 */

require_once __DIR__.'/Support/parity_world.php';

beforeEach(function () {
    [$this->owner] = webParityWorld();
});

/** Signs the person in, in the new design (the three-level frame) or classic, with the console in [$language]. */
function twoLevelsAs(object $test, bool $v2 = true, string $language = 'en'): void
{
    webParityDesign($v2);
    $prefs = is_array($test->owner->console_preferences) ? $test->owner->console_preferences : [];
    $prefs['shell'] = ['app_language' => $language];
    $test->owner->forceFill(['console_preferences' => $prefs])->save();
    app('auth')->forgetGuards();
    SettingsContext::forget();
    $test->actingAs($test->owner->fresh(), 'web');
    app()->setLocale($language);
}

/** A page as drawn, its entities read and without the invisible direction marks around names. */
function twoLevelsHtml(object $test, string $url): string
{
    app('auth')->forgetGuards();
    SettingsContext::forget();
    $html = (string) $test->actingAs($test->owner->fresh(), 'web')->get($url)->assertOk()->getContent();

    return html_entity_decode(preg_replace('/[\x{2066}-\x{2069}]/u', '', $html) ?? $html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * The headings of the page's content (its <main>), in order, as [level, words].
 *
 * @return list<array{0: int, 1: string}>
 */
function twoLevelsHeadings(string $html): array
{
    $main = (string) preg_replace('~^.*?(<main class="el-settings-main".*?</main>).*$~s', '$1', $html);
    preg_match_all('~<h([1-6])\b[^>]*>(.*?)</h\1>~s', $main, $m, PREG_SET_ORDER);

    return array_map(fn (array $h): array => [(int) $h[1], trim((string) preg_replace('/\s+/u', ' ', strip_tags($h[2])))], $m);
}

/** @return list<string> the words of the headings of one level */
function twoLevelsLevel(string $html, int $level): array
{
    return array_values(array_map(fn (array $h): string => $h[1], array_filter(twoLevelsHeadings($html), fn (array $h): bool => $h[0] === $level)));
}

it('opens every group of the panel as one page that holds each of its pages as a section', function () {
    twoLevelsAs($this);
    $context = SettingsContext::current();
    // Live Assist's settings are a page of their own, and Setup & health's pages are its tabs (DES-07, below), after
    // Account & plan as on the desktop.
    expect(array_values(array_diff(array_column(NavFrame::settingsGroups(), 'key'), ['live'])))
        ->toBe(['transcription', 'privacy', 'storage', 'notifications', 'appearance', 'account', 'setup', 'shortcuts', 'about']);
    $groups = array_filter(NavFrame::settingsGroups(), fn (array $g): bool => ! in_array($g['key'], ['live', 'setup'], true));
    expect(array_column($groups, 'key'))->toBe(['transcription', 'privacy', 'storage', 'notifications', 'appearance', 'account', 'shortcuts', 'about']);
    foreach ($groups as $group) {
        $html = twoLevelsHtml($this, $group['url']);
        $pages = NavFrame::settingsGroupOf((string) preg_replace('~^.*/app/settings/([a-z-]+).*$~', '$1', $group['url']))['pages'] ?? [];
        expect($pages)->not->toBeEmpty($group['label'])
            ->and(twoLevelsLevel($html, 1))->toBe([$group['label']], $group['label']);
        foreach ($pages as $page) {
            expect(str_contains($html, 'id="settings-part-'.$page.'"'))->toBeTrue($group['label'].': '.$page);
            // Each page's own rows are there: its root row's first setting (or the page itself), where search lands.
            $first = collect(SettingsRegistry::entries())->first(fn (array $e): bool => ($e['page'] ?? null) === $page && $e['kind'] !== 'page' && $e['kind'] !== 'help'
                && $context->available($e) && ! str_starts_with((string) $e['id'], 'plan.') && ! in_array($e['kind'], ['link'], true));
            if ($page !== 'workspace' && is_array($first)) {
                expect(str_contains($html, 'id="setting-'.$first['id'].'"'))->toBeTrue($group['label'].': '.$first['id']);
            }
        }
        // No third level: no inner list of the group's pages and no way back to Settings; the panel is the way.
        expect($html)->not->toContain('data-inner-list')->not->toContain('v2-inner-item')->not->toContain('el-set-back')
            ->toMatch('~<nav class="el-settings-nav" aria-label="Settings" hidden>~');
    }
});

it('titles each page of a group of several as a level-2 heading, with its own sections at level 3', function () {
    twoLevelsAs($this);
    $html = twoLevelsHtml($this, '/app/settings/profile');
    expect(twoLevelsLevel($html, 1))->toBe(['Account & plan'])
        ->and(twoLevelsLevel($html, 2))->toBe(['Profile', 'Plan & billing', 'Sign-in & security'])
        ->and(twoLevelsLevel($html, 3))->toContain('Personal plan')->toContain('Included in your plan')->toContain('Passkeys')
        // The plans' cards are a level under their section's title.
        ->and(twoLevelsLevel($html, 4))->not->toBeEmpty();
    // The page's title is text only: a heading of its section, never a link or a button, no icon.
    expect($html)->toContain('<section class="el-set-part" id="settings-part-plan" data-settings-part="plan"  aria-labelledby="settings-part-plan-title" >')
        ->toContain('<h2 class="el-set-part-head" id="settings-part-plan-title" tabindex="-1">Plan & billing</h2>')
        ->toContain('<h3 class="el-set-head">Passkeys</h3>')
        ->and((string) preg_replace('~^.*?(<main class="el-settings-main".*?</main>).*$~s', '$1', $html))->not->toContain('<h2 class="el-set-head">');
    preg_match_all('~<h[23] class="el-set-(?:part-)?head"[^>]*>(.*?)</h[23]>~s', $html, $titles);
    foreach ($titles[1] as $title) {
        expect($title)->not->toContain('<a')->not->toContain('<button')->not->toContain('<svg');
    }
    // The workspace's members are a page of their own: one row, no title over it.
    expect($html)->toContain('id="settings-part-workspace"')->toMatch('~<a\s+id="setting-workspace" tabindex="-1" data-setting="workspace"\s+href="[^"]*/app/workspace"~')
        ->not->toContain('id="settings-part-workspace-title"');
});

it('doesn\'t title a group of one page, or the page named as its group, twice', function () {
    twoLevelsAs($this);
    $notifications = twoLevelsHtml($this, '/app/settings/notifications');
    expect(twoLevelsHeadings($notifications))->toBe([[1, 'Notifications'], [2, 'Notify me about'], [2, 'Email me about']])
        ->and($notifications)->not->toContain('class="el-set-part-head"');
    // Privacy & data: its own rows, untitled. Since STO-C Storage is a group of its own, titled once.
    $privacy = twoLevelsHtml($this, '/app/settings/privacy');
    expect(twoLevelsHeadings($privacy))->toBe([[1, 'Privacy & data']])
        ->and($privacy)->toContain('id="setting-privacy.consent"')->not->toContain('id="setting-storage.used"');
    $storage = twoLevelsHtml($this, '/app/settings/storage');
    expect(twoLevelsHeadings($storage))->toBe([[1, 'Storage'], [2, 'Extra storage'], [2, 'Free up space']])
        ->and($storage)->not->toContain('class="el-set-part-head"');
    // A group's own title in the panel's words: Keyboard shortcuts is Shortcuts, Help is About & help.
    expect(twoLevelsLevel(twoLevelsHtml($this, '/app/settings/shortcuts'), 1))->toBe(['Shortcuts'])
        ->and(twoLevelsLevel(twoLevelsHtml($this, '/app/settings/help'), 1))->toBe(['About & help']);
    // Devices is Setup & health's (a group whose pages are its tabs, DES-07): titled by the group over its tabs, its page
    // as it was, and no way back either; the panel marks Setup & health.
    $devices = twoLevelsHtml($this, '/app/settings/devices');
    expect(twoLevelsLevel($devices, 1))->toBe(['Setup & health'])->and($devices)->toContain('data-page-tab="devices"')
        ->not->toContain('el-set-back')->not->toContain('class="el-set-part"')
        ->toMatch('~is-on"\s+aria-current="page"\s+data-settings-group="setup"~');
});

it('opens an older page address on its group\'s page, at that page\'s section', function () {
    twoLevelsAs($this);
    foreach (['plan' => 'Account & plan', 'security' => 'Account & plan'] as $page => $group) {
        $html = twoLevelsHtml($this, '/app/settings/'.$page);
        expect(twoLevelsLevel($html, 1))->toBe([$group], $page)
            ->and($html)->toContain('data-open-part="'.$page.'"', 'id="settings-part-'.$page.'"')
            ->and($html)->toContain("document.querySelector('.el-settings[data-open-part]')");
    }
    // The group's first page opens at the top.
    expect(twoLevelsHtml($this, '/app/settings/profile'))->not->toContain('data-open-part=');
    // The panel shows the group of the page asked for.
    expect(twoLevelsHtml($this, '/app/settings/security'))->toMatch('~is-on"\s+aria-current="page"\s+data-settings-group="account"~');
});

it('lands every search result on its row, on its group\'s page', function () {
    twoLevelsAs($this);
    $context = SettingsContext::current();
    $pages = [];
    $checked = 0;
    foreach ($context->entries() as $entry) {
        if ($entry['kind'] === 'help' || ! $context->available($entry)) {
            continue;
        }
        // The rows of the groups' pages (Devices is Setup & health's own page, not a group's).
        $url = $context->url($entry);
        if (! preg_match('~/app/settings/([a-z-]+)\?highlight=([^&]+)$~', $url, $m) || NavFrame::settingsGroupOf($m[1]) === null) {
            continue;
        }
        $pages[$m[1]] ??= twoLevelsHtml($this, '/app/settings/'.$m[1]);
        expect(str_contains($pages[$m[1]], 'id="setting-'.rawurldecode($m[2]).'"'))->toBeTrue((string) $entry['id']);
        $checked++;
    }
    expect($checked)->toBeGreaterThan(30);
    // For example: Appearance's theme.
    expect(twoLevelsHtml($this, '/app/settings/appearance?highlight=appearance.theme'))->toContain('id="setting-appearance.theme"')
        ->toContain("classList.add('is-highlighted')");
    // A result found from the panel's search box opens Settings with its words, each result a link to its row.
    $results = twoLevelsHtml($this, '/app/settings?q=promo');
    expect($results)->toContain('data-mode="search"')->toContain('/app/settings/plan?highlight=plan.promo');
});

it('edits the profile in place on Account & plan: the name, the photo and the language', function () {
    twoLevelsAs($this);
    $html = twoLevelsHtml($this, '/app/settings/profile');
    expect($html)->toContain('data-setting="profile.name"')->toContain('data-setting="profile.email"')
        ->toContain('data-setting="profile.photo"')->toContain('data-setting="profile.language"')->toContain('data-photo-badge');
    // The language is in one place, Profile: Appearance has no row of its own for it.
    expect(substr_count($html, "setPreference('app_language'"))->toBe(1)
        ->and(twoLevelsHtml($this, '/app/settings/appearance'))->not->toContain("setPreference('app_language'")
        ->not->toContain('appearance.app_language')->not->toContain('data-setting="profile.language"');
    Livewire::test(EditProfile::class, ['subpage' => 'profile'])
        ->fillForm(['name' => 'Bilal A. Qureshi'])->call('save')->assertHasNoFormErrors();
    expect($this->owner->fresh()->name)->toBe('Bilal A. Qureshi');
    Livewire::test(EditProfile::class, ['subpage' => 'plan'])->call('setPreference', 'app_language', 'ur');
    expect(Shell::preferences($this->owner->fresh())['app_language'])->toBe('ur');
});

it('words the Profile section in Urdu: the name, the email, the role and Save changes', function () {
    twoLevelsAs($this, true, 'ur');
    $html = twoLevelsHtml($this, '/app/settings/profile');
    $profile = (string) preg_replace('~^.*?(<section class="el-set-part" id="settings-part-profile".*?)<section class="el-set-part" id="settings-part-plan".*$~s', '$1', $html);
    expect($profile)->toMatch('~fi-fo-field-label-content">\s*نام\s*</span>~u')->toMatch('~fi-fo-field-label-content">\s*ای میل\s*</span>~u')
        ->toContain('تبدیلیاں محفوظ کریں')->toContain('Personal، مالک')
        ->not->toMatch('~>\s*(Name|Email|Save changes)\s*<~')->not->toContain('Owner');
    $form = Livewire::test(EditProfile::class, ['subpage' => 'profile'])->instance();
    expect($form->form->getComponent('name')?->getLabel())->toBe('نام')
        ->and($form->form->getComponent('email')?->getLabel())->toBe('ای میل');
    // In English, as before.
    twoLevelsAs($this);
    $form = Livewire::test(EditProfile::class, ['subpage' => 'profile'])->instance();
    expect($form->form->getComponent('name')?->getLabel())->toBe('Name')
        ->and($form->form->getComponent('email')?->getLabel())->toBe('Email');
});

it('names its page on each Reset of a group of several, and resets only that page', function () {
    freeOnOwnKey();
    Workspace::query()->whereKey($this->owner->current_workspace_id)->update(['plan_id' => Plan::query()->where('key', 'free')->value('id'), 'plan_expires_at' => null]);
    twoLevelsAs($this);
    $html = twoLevelsHtml($this, '/app/settings/language');
    expect(twoLevelsLevel($html, 1))->toBe(['Transcription & language'])
        ->and(twoLevelsLevel($html, 2))->toBe(['Language', 'Transcription key'])
        ->and($html)->toContain('wire:click="mountAction(\'resetPage\', { page: \'language\' })">Reset Language to defaults</button>')
        ->not->toContain('>Reset to defaults</button>');
    // A group of one page keeps "Reset to defaults".
    expect(twoLevelsHtml($this, '/app/settings/appearance'))->toContain('wire:click="mountAction(\'resetPage\')">Reset to defaults</button>');

    Shell::remember($this->owner->fresh(), 'language', 'ur');
    Shell::remember($this->owner->fresh(), 'density', 'compact');
    // From the group's other page: the section names its page; a page of another group is never reset from here.
    Livewire::test(EditProfile::class, ['subpage' => 'transcription-key'])
        ->callAction(TestAction::make('resetPage')->arguments(['page' => 'appearance']))
        ->callAction(TestAction::make('resetPage')->arguments(['page' => 'language']))->assertNotified('Language reset to defaults');
    $prefs = Shell::preferences($this->owner->fresh());
    expect($prefs['language'])->toBe('')->and($prefs['density'])->toBe('compact');
});

it('reads the group\'s page in Urdu: its title, each page\'s and the sections\' a level under', function () {
    twoLevelsAs($this, true, 'ur');
    $html = twoLevelsHtml($this, '/app/settings/plan');
    expect(twoLevelsLevel($html, 1))->toBe(['اکاؤنٹ اور پلان'])
        ->and(twoLevelsLevel($html, 2))->toBe(['پروفائل', 'پلان اور بلنگ', 'سائن اِن اور سکیورٹی'])
        ->and(twoLevelsLevel($html, 3))->toContain('پاس کیز')
        ->and($html)->toContain('data-open-part="plan"')->not->toContain('el-set-back')->not->toContain('data-inner-list');
    $storage = twoLevelsHtml($this, '/app/settings/storage');
    expect(twoLevelsHeadings($storage))->toBe([[1, 'اسٹوریج'], [2, 'اضافی اسٹوریج'], [2, 'جگہ خالی کریں']]);
});

it('gives a member or a viewer Account & plan without the workspace\'s row or plans to buy, and resets no other group\'s page from it', function (string $role) {
    $workspace = Workspace::query()->findOrFail($this->owner->current_workspace_id);
    $mate = User::query()->where('email', 'sana@qureshi-textiles.example')->firstOrFail();
    if ($role === 'viewer') {
        app(Workspaces::class)->setRole($workspace, $mate, WorkspaceRole::Viewer);
    }
    $mate->forceFill(['current_workspace_id' => $workspace->id])->save();
    // Signed in as the teammate, in the owner's workspace.
    $this->owner = $mate->fresh();
    twoLevelsAs($this);
    $html = twoLevelsHtml($this, '/app/settings/profile');
    expect(twoLevelsLevel($html, 1))->toBe(['Account & plan'])
        ->and(twoLevelsLevel($html, 2))->toBe(['Profile', 'Plan & billing', 'Sign-in & security'])
        ->and($html)->not->toContain('id="settings-part-workspace"')->not->toContain('data-setting="workspace"')->not->toContain('data-plan-card=');
    // A Reset sent by hand for a page of another group (Appearance) from this page changes nothing there.
    Shell::remember($this->owner, 'density', 'compact');
    Shell::remember($this->owner->fresh(), 'clock', '24h');
    Livewire::test(EditProfile::class, ['subpage' => 'profile'])->callAction(TestAction::make('resetPage')->arguments(['page' => 'appearance']));
    $prefs = Shell::preferences($this->owner->fresh());
    expect($prefs['density'])->toBe('compact')->and($prefs['clock'])->toBe('24h');
})->with(['member', 'viewer']);

it('reads the payment history\'s plan names in one query, however many requests it lists', function () {
    twoLevelsAs($this);
    $request = fn (string $plan) => UpgradeRequest::query()->create(['user_id' => $this->owner->id, 'workspace_id' => $this->owner->current_workspace_id,
        'plan' => $plan, 'status' => UpgradeRequest::DECLINED]);
    $planQueries = function (): int {
        SettingsContext::forget();
        $page = Livewire::test(EditProfile::class, ['subpage' => 'plan'])->instance();
        SettingsContext::forget();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $history = $page->pageData('plan')['history'];
        $count = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_starts_with(plainSql($q['query']), 'select name') && str_contains(plainSql($q['query']), 'from plans where key'))->count();
        DB::disableQueryLog();
        expect($history)->not->toBeEmpty();

        return $count;
    };
    $request('pro');
    $one = $planQueries();
    foreach (['business', 'pro', 'business'] as $plan) {
        $request($plan);
    }
    // One for the history's names (and the latest request's card its own), not one a row.
    expect($planQueries())->toBe($one);
});

it('keeps the classic console\'s Settings as it was: its list, its way back and its own page titles', function () {
    twoLevelsAs($this, false);
    $html = twoLevelsHtml($this, '/app/settings/plan');
    expect($html)->toContain('class="el-set-back el-set-only-narrow"')->not->toContain('el-set-part')->not->toContain('data-open-part')
        ->not->toContain('is-framed')->toContain('<nav class="el-settings-nav" aria-label="Settings">')
        ->and(twoLevelsLevel($html, 1))->toBe(['Plan & usage'])
        ->and(twoLevelsLevel($html, 2))->toContain('Personal plan');
});
