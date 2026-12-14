<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Filament\Support\NavFrame;
use App\Filament\Support\SettingsContext;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\UserAddon;
use App\Services\Accounts\SettingsIndex;
use App\Services\Accounts\SettingsRegistry;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\Feature\Storage\Support\StorageFixtures as St;

/*
 * Settings › Storage on the website, as WhatsApp's "Storage and data": its own row in the panel, right after Privacy &
 * data, with the drive icon and a live line (used of total, how long recordings are kept), amber from the warning level
 * and red when full. Its page, in order: the usage and what uses the space, the plan, extra storage, Free up space (a
 * preview first), the retention rows, and what the apps do when storage is full. English and Urdu.
 */

require_once __DIR__.'/Support/parity_world.php';

const STO_GB = 1024 ** 3;

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    webParityDesign(true);
    $this->person = Fx::user(['name' => 'Bilal Qureshi']);
});
afterEach(fn () => Fx::cleanupDisks());

/** The person on a plan of [$total] bytes (null: Unlimited) kept for [$days] days, with [$used] bytes counted. */
function storageWorld(object $test, ?int $total, int $used, ?int $days = 30, array $plan = []): Plan
{
    $made = St::plan($test->person, $total, ['retention_days' => $days, ...$plan]);
    DB::table('users')->where('id', $test->person->id)->update(['used_bytes' => $used]);

    return $made;
}

/** Signs the person in with the console in [$language] and answers the page at [$url], entities read. */
function storageHtml(object $test, string $url = '/app/settings/storage', string $language = 'en'): string
{
    $user = $test->person->fresh();
    $prefs = is_array($user->console_preferences) ? $user->console_preferences : [];
    $prefs['shell'] = ['app_language' => $language];
    $user->forceFill(['console_preferences' => $prefs])->save();
    app('auth')->forgetGuards();
    SettingsContext::forget();
    app()->setLocale($language);
    $html = (string) $test->actingAs($user->fresh(), 'web')->get($url)->assertOk()->getContent();

    return html_entity_decode(preg_replace('/[\x{2066}-\x{2069}]/u', '', $html) ?? $html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/** The panel's Storage row as drawn. */
function storagePanelRow(string $html): string
{
    preg_match('~<a [^>]*data-settings-group="storage".*?</a>~s', $html, $m);

    return $m[0] ?? '';
}

/** The panel's groups in order. @return list<string> */
function storagePanelGroups(string $html): array
{
    preg_match_all('~data-settings-group="([a-z-]+)"~', $html, $m);

    return $m[1];
}

it('puts Storage in the panel right after Privacy & data, as its own group, and Privacy & data no longer holds it', function () {
    storageWorld($this, 10 * STO_GB, (int) (1.2 * STO_GB));
    $groups = storagePanelGroups(storageHtml($this, '/app/settings/privacy'));
    expect(array_slice($groups, array_search('privacy', $groups, true), 2))->toBe(['privacy', 'storage'])
        ->and(NavFrame::SETTINGS_GROUPS['privacy'][1])->toBe(['privacy'])
        ->and(NavFrame::SETTINGS_GROUPS['storage'])->toBe(['Storage', ['storage']]);

    // Privacy & data: its own rows only. Storage: its own page, titled once.
    $privacy = storageHtml($this, '/app/settings/privacy');
    expect($privacy)->toContain('id="setting-privacy.consent"')->not->toContain('id="settings-part-storage"')->not->toContain('id="setting-storage.used"');
    $storage = storageHtml($this, '/app/settings/storage');
    expect($storage)->toContain('<h1 class="el-set-h1">Storage</h1>')->not->toContain('data-open-part=')->not->toContain('id="settings-part-privacy"')
        ->toMatch('~is-on"\s+aria-current="page"\s+data-settings-group="storage"~');
});

it('draws the row with the drive icon and a live line: used of total and how long recordings are kept', function () {
    storageWorld($this, 10 * STO_GB, (int) (1.2 * STO_GB));
    $row = storagePanelRow(storageHtml($this, '/app/settings/privacy'));

    expect($row)->toContain('<svg class="v2-icon"')->toContain('M22 12H2')
        ->toContain('<span class="v2-sb-label">Storage</span>')
        ->toContain('<span class="v2-sb-note">1.2 GB of 10 GB used · kept 30 days</span>')
        ->not->toContain('is-warning')->not->toContain('is-danger')
        ->and(storagePanelRow(storageHtml($this, '/app/settings/privacy')))->not->toContain('v2-sb-note"></span>');
    // Only Storage has a line: the other groups are their names.
    expect(substr_count(storageHtml($this, '/app/settings/privacy'), 'class="v2-sb-note'))->toBe(1);
});

it('turns the line amber at the warning and urgent levels and red when full', function (float $usedGb, ?string $class) {
    storageWorld($this, 10 * STO_GB, (int) ($usedGb * STO_GB));
    $row = storagePanelRow(storageHtml($this));

    if ($class === null) {
        expect($row)->toContain('<span class="v2-sb-note">')->not->toContain('is-warning')->not->toContain('is-danger');
    } else {
        expect($row)->toContain('<span class="v2-sb-note '.$class.'">');
    }
})->with([
    'notice (80 %)' => [8.1, null],
    'warning (90 %)' => [9.1, 'is-warning'],
    'urgent (95 %)' => [9.6, 'is-warning'],
    'full' => [10.0, 'is-danger'],
    'over' => [12.0, 'is-danger'],
]);

it('says only what is used when the storage is Unlimited, and the site\'s words when recordings are kept for good', function () {
    storageWorld($this, null, (int) (1.2 * STO_GB));
    expect(storagePanelRow(storageHtml($this)))->toContain('<span class="v2-sb-note">1.2 GB used · kept 30 days</span>');

    storageWorld($this, null, 512 * St::MB, null);
    expect(storagePanelRow(storageHtml($this)))->toContain('<span class="v2-sb-note">512 MB used · kept until you delete them</span>');

    storageWorld($this, 2 * STO_GB, 0, 365);
    expect(storagePanelRow(storageHtml($this)))->toContain('<span class="v2-sb-note">0 MB of 2 GB used · kept 1 year</span>');
});

it('is found by "storage", "space", "اسٹوریج" and "جگہ"', function (string $query) {
    $ids = array_map(fn (array $hit): string => (string) $hit['entry']['id'], (new SettingsIndex(SettingsRegistry::entries()))->search($query)['settings']);
    expect($ids)->toContain('storage')
        ->and(SettingsRegistry::byId()['storage']['page'])->toBe('storage');

    storageWorld($this, 10 * STO_GB, STO_GB);
    $results = storageHtml($this, '/app/settings?q='.urlencode($query));
    expect($results)->toContain('data-result="storage"');
})->with(['storage', 'space', 'اسٹوریج', 'جگہ']);

it('lays its page out in order: usage, plan, extra storage, free up space, how long recordings are kept, the apps when full', function () {
    $plan = storageWorld($this, 10 * STO_GB, (int) (1.2 * STO_GB), 30, ['name' => 'Pro', 'full_device_days' => 7]);
    St::recording($this->person, 300 * St::MB);
    DB::table('users')->where('id', $this->person->id)->update(['used_bytes' => (int) (1.2 * STO_GB)]);
    $html = storageHtml($this);

    preg_match_all('~data-storage-section="([a-z-]+)"~', $html, $m);
    expect($m[1])->toBe(['usage', 'plan', 'extra', 'free-up', 'kept', 'when-full']);
    // (1) The bar and what uses the space.
    expect($html)->toContain('id="setting-storage.used"')->toContain('<bdi>1.2 GB</bdi> of <bdi>10 GB</bdi> used')->toContain('aria-label="Your storage: 1.2 GB of 10 GB used"')
        ->toContain('<span class="el-set-title">Audio</span>')->toContain('<span class="el-set-title">Screen moments</span>')
        ->toContain('<span class="el-set-title">Files</span>')->toContain('<span class="el-set-title">Trash</span>')
        ->toContain('300 MB');
    // (2) The plan, and Change plan to the plans.
    expect($html)->toContain('id="setting-storage.plan"')->toContain('Pro · <bdi>10 GB</bdi>')
        ->toMatch('~<a\s+href="[^"]*/app/settings/plan/upgrade"\s+class="el-set-row"\s*>(?:\s|<!--.*?-->)*<span class="el-set-text">\s*<span class="el-set-title">Change plan</span>~');
    // (3) Extra storage: Get more storage. (4) Free up space. (5) The retention rows as they were. (6) The safety net.
    expect($html)->toContain('id="setting-storage.extra"')->toContain('Get more storage')
        ->toContain('id="setting-storage.free_up"')->toContain('Check what can be freed')
        ->toContain('id="setting-storage.retention"')->toContain('id="setting-storage.bin"')
        ->toContain('id="setting-storage.when_full"')
        ->toContain("When storage is full, new recordings stay on your phone or computer for up to 7 days and upload once there's space.")
        ->and($plan->full_device_days)->toBe(7);
});

it('lists the running and upcoming add-ons under Extra storage', function () {
    storageWorld($this, 10 * STO_GB, STO_GB);
    UserAddon::query()->create(['user_id' => $this->person->id, 'bytes' => 5 * STO_GB, 'period' => 'month', 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth()]);
    UserAddon::query()->create(['user_id' => $this->person->id, 'bytes' => 5 * STO_GB, 'period' => 'month', 'starts_at' => now()->addMonth(), 'ends_at' => now()->addMonths(2)]);
    $html = storageHtml($this);

    $extra = (string) preg_replace('~^.*?(data-storage-section="extra".*?</section>).*$~s', '$1', $html);
    expect(substr_count($extra, '<bdi>+5 GB</bdi>'))->toBe(2)->and($extra)->toContain('Until ')->toContain('From ')->toContain('Get more storage');
});

it('says when the apps don\'t record at all while storage is full', function () {
    storageWorld($this, 10 * STO_GB, STO_GB, 30, ['full_device_days' => 0]);
    expect(storageHtml($this))->toContain("When storage is full, new calls aren't recorded until there's space.");
});

it('frees up space after a preview, with the same service as the apps', function () {
    storageWorld($this, 10 * STO_GB, STO_GB);
    $old = St::transcribed($this->person, 40 * St::MB, ['started_at' => now()->subDays(60)]);
    St::transcribed($this->person, 30 * St::MB, ['started_at' => now()->subDays(2)]);
    $this->actingAs($this->person->fresh(), 'web');
    SettingsContext::forget();

    $page = Livewire::test(EditProfile::class, ['subpage' => 'storage'])
        ->set('freeUpOld', true)->set('freeUpDays', 30)
        // Nothing is done before the preview: no Free button yet.
        ->assertDontSeeHtml('wire:click="applyFreeUp"')
        ->call('previewFreeUp')
        ->assertSeeHtml('data-free-up-item="old_audio"')->assertSee('1 item · 40 MB')
        ->assertSeeHtml('wire:click="applyFreeUp"');
    expect(CaptureSession::query()->find($old->id)->audio_deleted_at)->toBeNull();

    // Changing a choice drops the preview: what is freed is always what was shown.
    $page->set('freeUpDays', 7)->assertDontSeeHtml('wire:click="applyFreeUp"')
        ->set('freeUpDays', 30)->call('previewFreeUp')->call('applyFreeUp')
        ->assertSee('Audio moved to the Trash. 40 MB comes back when the Trash is emptied.');
    expect(CaptureSession::query()->find($old->id)->audio_deleted_at)->not->toBeNull();
});

it('reads right to left in Urdu: the row, its line, the page\'s sections and the safety net', function () {
    storageWorld($this, 10 * STO_GB, (int) (1.2 * STO_GB), 30, ['full_device_days' => 7]);
    $html = storageHtml($this, '/app/settings/storage', 'ur');

    expect($html)->toMatch('~<html[^>]*dir="rtl"~')
        ->and(storagePanelRow($html))->toContain('<span class="v2-sb-label">اسٹوریج</span>')
        ->toContain('<span class="v2-sb-note">10 GB میں سے 1.2 GB استعمال ہو چکی ہے · 30 دن رکھی جاتی ہیں</span>');
    expect($html)->toContain('<h1 class="el-set-h1">اسٹوریج</h1>')
        ->toContain('<span class="el-set-title">آڈیو</span>')->toContain('<span class="el-set-title">اسکرین کے لمحات</span>')
        ->toContain('<span class="el-set-title">فائلیں</span>')->toContain('<span class="el-set-title">ردی</span>')
        ->toContain('جگہ خالی کریں')->toContain('پلان تبدیل کریں')->toContain('اضافی اسٹوریج')
        ->toContain('اسٹوریج بھر جانے پر نئی ریکارڈنگز زیادہ سے زیادہ 7 دن آپ کے فون یا کمپیوٹر پر رہتی ہیں اور جگہ بنتے ہی اپ لوڈ ہو جاتی ہیں۔')
        ->not->toContain('Free up space')->not->toContain('Screen moments')->not->toContain('year 1');
});
