<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Auth\EditProfile;
use App\Filament\Support\NavFrame;
use App\Filament\Support\SettingsContext;
use App\Mail\EmailCodeMail;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\User;
use App\Models\UserAddon;
use App\Models\Workspace;
use App\Services\Accounts\SettingsIndex;
use App\Services\Accounts\SettingsRegistry;
use App\Services\Accounts\WebProof;
use App\Services\SettingsRepository;
use App\Services\Storage\FreeUp;
use App\Services\Workspaces\Workspaces;
use App\Support\Formats;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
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

/** Someone else joined to the person's workspace as [$role], working in it. */
function storageTeammate(object $test, WorkspaceRole $role): User
{
    $mate = withoutWorkspace(Fx::user());
    app(Workspaces::class)->addMember(Workspace::query()->findOrFail($test->person->current_workspace_id), $mate, $role);

    return $mate->fresh();
}

/** What Free up space can take from the person: 40 MB of old audio, and a deleted recording of 30 MB in the Trash. @return array{0: CaptureSession, 1: CaptureSession} */
function storageOldAndDeleted(object $test): array
{
    storageWorld($test, 10 * STO_GB, STO_GB);
    $old = St::transcribed($test->person, 40 * St::MB, ['started_at' => now()->subDays(60)]);
    $deleted = St::recording($test->person, 30 * St::MB);
    $deleted->delete();

    return [$old, $deleted];
}

/** Whether [$old]'s audio went to the Trash, and whether [$deleted] is erased for good. @return array{0: bool, 1: bool} */
function storageFreed(CaptureSession $old, CaptureSession $deleted): array
{
    $set = fn (CaptureSession $session, string $column): bool => CaptureSession::withoutGlobalScopes()->whereKey($session->id)->value($column) !== null;

    return [$set($old, 'audio_deleted_at'), $set($deleted, 'media_erased_at')];
}

/** The person's Storage page with old audio and Empty Trash chosen under Free up space. */
function storageEmptyTrashChosen(object $test): Testable
{
    $test->actingAs($test->person->fresh(), 'web');
    SettingsContext::forget();

    return Livewire::test(EditProfile::class, ['subpage' => 'storage'])
        ->set('freeUpOld', true)->set('freeUpDays', 30)->set('freeUpTrash', true);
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

it('says only what is used when the storage is Unlimited, and "kept forever" when recordings are never deleted', function () {
    storageWorld($this, null, (int) (1.2 * STO_GB));
    expect(storagePanelRow(storageHtml($this)))->toContain('<span class="v2-sb-note">1.2 GB used · kept 30 days</span>');

    // Never deleted (a plan that allows it, and the person chose it): "kept forever".
    storageWorld($this, null, 512 * St::MB, null, ['never_delete_allowed' => true]);
    $this->person->forceFill(['retention_days' => 0])->save();
    expect(storagePanelRow(storageHtml($this)))->toContain('<span class="v2-sb-note">512 MB used · kept forever</span>');

    // A year: the plan's default, with the console keeping recordings that long too (RET-01 holds it to both).
    app(SettingsRepository::class)->set('retention_days', 365);
    storageWorld($this, 2 * STO_GB, 0, 365);
    $this->person->forceFill(['retention_days' => null])->save();
    expect(storagePanelRow(storageHtml($this)))->toContain('<span class="v2-sb-note">0 MB of 2 GB used · kept 1 year</span>');
});

it('says one storage number across Settings: the panel\'s line, This month, Plan & billing and the Storage row', function () {
    // The counter (what uploads are checked against) of the plan and add-ons; the workspace's rows alone said less.
    storageWorld($this, 10 * STO_GB, (int) (1.2 * STO_GB));
    St::recording($this->person, 300 * St::MB);
    DB::table('users')->where('id', $this->person->id)->update(['used_bytes' => (int) (1.2 * STO_GB)]);
    UserAddon::query()->create(['user_id' => $this->person->id, 'bytes' => 5 * STO_GB, 'period' => 'month', 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth()]);

    $overview = storageHtml($this, '/app/settings');
    expect(storagePanelRow($overview))->toContain('1.2 GB of 15 GB used')
        ->and($overview)->toContain('aria-label="Storage, 1.2 GB of 15 GB used"')->not->toContain('300 MB of');
    expect(storageHtml($this, '/app/settings/plan'))->toContain('aria-label="Storage, 1.2 GB of 15 GB used"')->not->toContain('300 MB of');
    $context = new SettingsContext($this->person->fresh());
    expect($context->value(['id' => 'storage']))->toBe('1.2 GB of 15 GB');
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
    expect($m[1])->toBe(['usage', 'plan', 'extra', 'free-up', 'kept', 'trash', 'when-full']);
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

it('in Urdu writes an add-on\'s days in Urdu, as every other date in the Urdu console', function () {
    // While the add-on runs, before the 15 January on which it ends below.
    $this->travelTo(Carbon::parse('2026-12-20 12:00:00', 'UTC'));
    storageWorld($this, 10 * STO_GB, STO_GB);
    UserAddon::query()->create(['user_id' => $this->person->id, 'bytes' => 5 * STO_GB, 'period' => 'month', 'starts_at' => now()->subDay(), 'ends_at' => '2027-01-15 12:00:00']);
    $extra = (string) preg_replace('~^.*?(data-storage-section="extra".*?</section>).*$~s', '$1', storageHtml($this, '/app/settings/storage', 'ur'));

    expect($extra)->toContain('جنوری')->toContain('2027')->not->toContain('Jan');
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

it('writes sizes as the apps do: MB below 1 GB, GB from 1 GB, one decimal without a trailing .0, never KB, at least 0.1 MB', function (int|float $bytes, string $words) {
    expect(Formats::size($bytes))->toBe($words);
})->with([
    [0, '0 MB'], [512 * St::MB, '512 MB'], [31.5 * St::MB, '31.5 MB'], [140 * St::MB, '140 MB'], [(int) round(1.8 * STO_GB), '1.8 GB'],
    [2 * STO_GB, '2 GB'], [STO_GB, '1 GB'], [10 * STO_GB, '10 GB'], [(int) round(1023.96 * St::MB), '1 GB'],
    [(int) round(1023.9 * St::MB), '1023.9 MB'], [-5, '0 MB'], [1.25 * St::MB, '1.3 MB'], [1.24 * St::MB, '1.2 MB'],
    // Anything above 0 bytes is at least 0.1 MB (tests/Fixtures/sizes.json, every app the same).
    [472 * 1024, '0.5 MB'], [1, '0.1 MB'], [30 * 1024, '0.1 MB'],
]);

it('uses the apps\' sizes everywhere on the page: the row\'s line, the breakdown and the free-up preview', function () {
    storageWorld($this, 10 * STO_GB, 472 * 1024);
    St::transcribed($this->person, (int) (31.5 * St::MB), ['started_at' => now()->subDays(60)]);
    DB::table('users')->where('id', $this->person->id)->update(['used_bytes' => 472 * 1024]);
    $html = storageHtml($this);

    expect(storagePanelRow($html))->toContain('0.5 MB of 10 GB used')
        ->and($html)->toContain('<bdi>0.5 MB</bdi> of <bdi>10 GB</bdi> used')->toContain('<bdi>31.5 MB</bdi>')
        ->not->toMatch('~\d KB\b~');

    $this->actingAs($this->person->fresh(), 'web');
    SettingsContext::forget();
    Livewire::test(EditProfile::class, ['subpage' => 'storage'])->set('freeUpOld', true)->set('freeUpDays', 30)
        ->call('previewFreeUp')->assertSee('1 item · 31.5 MB')->assertSee('Free 31.5 MB')->assertDontSee('32 MB');
});

it('hides Free up space from a viewer, and refuses its preview and its Free without calling the free-up service', function () {
    storageWorld($this, 10 * STO_GB, STO_GB);
    $workspace = Workspace::query()->findOrFail($this->person->current_workspace_id);
    $viewer = storageTeammate($this, WorkspaceRole::Viewer);
    $old = St::transcribed($viewer, 40 * St::MB, ['started_at' => now()->subDays(60)]);
    $this->person = $viewer;

    // Not drawn and not found: the page keeps its other sections.
    expect(storageHtml($this))->not->toContain('data-storage-section="free-up"')->not->toContain('id="setting-storage.free_up"')
        ->toContain('data-storage-section="usage"')->toContain('data-storage-section="kept"');
    $hits = array_map(fn (array $hit): string => (string) $hit['entry']['id'], (new SettingsContext($viewer->fresh()))->index()->search('free up')['settings']);
    expect($hits)->not->toContain('storage.free_up');

    // Called anyway (an old page, a crafted request): a notice, and the service is never reached.
    app()->bind(FreeUp::class, fn () => throw new RuntimeException('the free-up service was called'));
    $this->actingAs($viewer->fresh(), 'web');
    SettingsContext::forget();
    $refused = "You are a viewer in {$workspace->name}: you can open what is shared with you, not make or change recordings and projects.";
    Livewire::test(EditProfile::class, ['subpage' => 'storage'])
        ->set('freeUpOld', true)->set('freeUpDays', 30)
        ->call('previewFreeUp')->assertNotified($refused)->assertSet('freeUpPreview', null);
    Livewire::test(EditProfile::class, ['subpage' => 'storage'])
        ->set('freeUpOld', true)->set('freeUpDays', 30)
        ->set('freeUpPreview', ['items' => ['old_audio' => ['count' => 1, 'bytes' => 40 * St::MB, 'frees_now' => false, 'permanent' => false]], 'total' => ['count' => 1, 'bytes' => 40 * St::MB]])
        ->call('applyFreeUp')->assertNotified($refused)->assertSet('freeUpPreview', null)->assertSet('freeUpDone', null);
    expect(CaptureSession::query()->find($old->id)->audio_deleted_at)->toBeNull();
});

it('still frees up space for a member who records in the workspace', function () {
    storageWorld($this, 10 * STO_GB, STO_GB);
    $member = storageTeammate($this, WorkspaceRole::Member);
    $old = St::transcribed($member, 40 * St::MB, ['started_at' => now()->subDays(60)]);
    $this->person = $member;
    expect(storageHtml($this))->toContain('data-storage-section="free-up"')
        ->and(array_map(fn (array $hit): string => (string) $hit['entry']['id'], (new SettingsContext($member->fresh()))->index()->search('free up')['settings']))->toContain('storage.free_up');

    $this->actingAs($member->fresh(), 'web');
    SettingsContext::forget();
    Livewire::test(EditProfile::class, ['subpage' => 'storage'])
        ->set('freeUpOld', true)->set('freeUpDays', 30)
        ->call('previewFreeUp')->assertSee('1 item · 40 MB')
        ->call('applyFreeUp')->assertSee('Audio moved to the Trash. 40 MB comes back when the Trash is emptied.');
    expect(CaptureSession::query()->find($old->id)->audio_deleted_at)->not->toBeNull();
});

/*
 * SW-24: Empty Trash erases for good, so Free up space asks "Confirm it's you" for it, as Empty trash does
 * (ConsoleFreshProofTest). Audio that only moves to the Trash asks for nothing.
 */
it('asks for the password before it empties the Trash for good, and does nothing at all until it has it', function () {
    [$old, $deleted] = storageOldAndDeleted($this);
    $page = storageEmptyTrashChosen($this)->call('previewFreeUp')->assertSee('Free 70 MB');

    // Free itself asks, not only the page's button: the window opens and nothing is freed yet.
    $page->call('applyFreeUp')->assertActionMounted('freeUp')
        ->assertMountedActionModalSee(['Empty trash?', "Everything in the Trash is deleted for good. This can't be undone. To go on, enter your password."]);
    expect(storageFreed($old, $deleted))->toBe([false, false]);

    $page->fillForm(['proof' => 'not-the-password'])->callMountedAction()->assertHasFormErrors(['proof'])->assertActionMounted('freeUp');
    expect(storageFreed($old, $deleted))->toBe([false, false])->and(WebProof::fresh())->toBeFalse();

    $page->fillForm(['proof' => 'password'])->callMountedAction()->assertHasNoErrors()->assertActionNotMounted('freeUp')
        ->assertSee('30 MB freed. 40 MB comes back when the Trash is emptied.');
    expect(storageFreed($old, $deleted))->toBe([true, true])->and(WebProof::fresh())->toBeTrue();
});

it('goes by what is chosen, not by what the page says the preview counted', function () {
    [$old, $deleted] = storageOldAndDeleted($this);

    storageEmptyTrashChosen($this)
        ->set('freeUpPreview', ['items' => ['empty_trash' => ['count' => 1, 'bytes' => 30 * St::MB, 'frees_now' => false, 'permanent' => false]], 'total' => ['count' => 1, 'bytes' => 30 * St::MB]])
        ->call('applyFreeUp')->assertActionMounted('freeUp');
    expect(storageFreed($old, $deleted))->toBe([false, false]);
});

it('opens the window from the Free button only with Empty Trash chosen, also with a recent proof', function () {
    [$old, $deleted] = storageOldAndDeleted($this);

    // One question, the page's own window; no second one from the browser.
    $page = storageEmptyTrashChosen($this)->call('previewFreeUp')
        ->assertSeeHtml("wire:click=\"mountAction('freeUp')\"")->assertDontSeeHtml('wire:click="applyFreeUp"')->assertDontSeeHtml('wire:confirm');
    WebProof::remember();
    $page->mountAction('freeUp')->assertActionMounted('freeUp')
        ->assertMountedActionModalSee("Everything in the Trash is deleted for good. This can't be undone.")->assertMountedActionModalDontSee('To go on, enter your password.')
        ->unmountAction();
    session()->forget(WebProof::SESSION);

    // Nothing is erased for good without it: no window and no proof, as before.
    $page->set('freeUpTrash', false)->call('previewFreeUp')
        ->assertSeeHtml('wire:click="applyFreeUp"')->assertDontSeeHtml("mountAction('freeUp')")
        ->call('applyFreeUp')->assertActionNotMounted('freeUp')
        ->assertSee('Audio moved to the Trash. 40 MB comes back when the Trash is emptied.');
    expect(storageFreed($old, $deleted))->toBe([true, false]);
});

it('emails a code to an account without a password as the window opens, never before, and frees with it', function () {
    Mail::fake();
    [$old, $deleted] = storageOldAndDeleted($this);
    $this->person->forceFill(['has_password' => false, 'google_id' => 'google-sub-41'])->save();

    // Nothing counted yet: no window, so no code.
    $page = storageEmptyTrashChosen($this)->mountAction('freeUp')->assertActionNotMounted('freeUp');
    $page->call('previewFreeUp');
    Mail::assertNotQueued(EmailCodeMail::class);

    $page->mountAction('freeUp')->assertActionMounted('freeUp')->assertMountedActionModalSee('To go on, enter the code we just emailed you.');
    Mail::assertQueued(EmailCodeMail::class, 1);
    expect(storageFreed($old, $deleted))->toBe([false, false]);

    $page->fillForm(['proof' => (string) Mail::queued(EmailCodeMail::class)->last()?->code])->callMountedAction()->assertHasNoErrors()
        ->assertSee('30 MB freed. 40 MB comes back when the Trash is emptied.');
    expect(storageFreed($old, $deleted))->toBe([true, true]);
});

it('refuses a viewer before the window opens and before a code is emailed, and also with a recent proof', function () {
    Mail::fake();
    storageWorld($this, 10 * STO_GB, STO_GB);
    $workspace = Workspace::query()->findOrFail($this->person->current_workspace_id);
    $viewer = storageTeammate($this, WorkspaceRole::Viewer);
    $viewer->forceFill(['has_password' => false])->save();
    $this->person = $viewer;
    app()->bind(FreeUp::class, fn () => throw new RuntimeException('the free-up service was called'));
    $refused = "You are a viewer in {$workspace->name}: you can open what is shared with you, not make or change recordings and projects.";
    $counted = ['items' => ['empty_trash' => ['count' => 1, 'bytes' => 30 * St::MB, 'frees_now' => true, 'permanent' => true]], 'total' => ['count' => 1, 'bytes' => 30 * St::MB]];

    storageEmptyTrashChosen($this)->set('freeUpPreview', $counted)
        ->call('applyFreeUp')->assertNotified($refused)->assertActionNotMounted('freeUp')->assertSet('freeUpPreview', null);
    storageEmptyTrashChosen($this)->set('freeUpPreview', $counted)
        ->mountAction('freeUp')->assertNotified($refused)->assertActionNotMounted('freeUp')->assertSet('freeUpPreview', null);
    Mail::assertNotQueued(EmailCodeMail::class);

    $page = storageEmptyTrashChosen($this)->set('freeUpPreview', $counted);
    WebProof::remember();
    $page->mountAction('freeUp')->callMountedAction()->assertNotified($refused)->assertActionNotMounted('freeUp')->assertSet('freeUpDone', null);
});

it('asks in Urdu too', function () {
    storageOldAndDeleted($this);
    app()->setLocale('ur');

    storageEmptyTrashChosen($this)->call('previewFreeUp')->mountAction('freeUp')
        ->assertMountedActionModalSee(['ردی خالی کریں؟', 'آپ کا پاس ورڈ',
            'ردی میں موجود سب کچھ ہمیشہ کے لیے مٹ جائے گا۔ اسے واپس نہیں لایا جا سکتا۔ آگے بڑھنے کے لیے اپنا پاس ورڈ لکھیں۔'])
        ->assertMountedActionModalDontSee(['Empty trash', 'Your password']);
});

it('names Trash with the server\'s own time, in days or hours with the right singular, never a fixed 48 hours', function (int $hours, string $words, string $urdu) {
    storageWorld($this, 10 * STO_GB, STO_GB);
    app(SettingsRepository::class)->set('trash.keep_hours', $hours);

    $html = storageHtml($this);
    $trash = (string) preg_replace('~^.*?(data-storage-section="trash".*?</section>).*$~s', '$1', $html);
    expect($trash)->toContain('<span class="el-set-title">Trash</span>')->toContain($words)
        ->toContain("Trash keeps them for {$words}, so you can still bring them back. After that they are erased for good.")
        ->and($html)->not->toContain('48 hours')->not->toContain('>Bin<')->not->toContain('Recently deleted for');
    expect(storageHtml($this, '/app/settings/storage', 'ur'))->toContain('<span class="el-set-title">ردی</span>')->toContain($urdu);
})->with([
    'the default week' => [168, '7 days', '7 دن'],
    'one day' => [24, '1 day', '1 دن'],
    'hours' => [36, '36 hours', '36 گھنٹے'],
    'one hour' => [1, '1 hour', '1 گھنٹہ'],
]);

it('says under Keep recordings for what is never deleted and that people are told 3 days before, in RET-01\'s words', function () {
    storageWorld($this, 10 * STO_GB, STO_GB);
    $kept = (string) preg_replace('~^.*?(data-storage-section="kept".*?</section>).*$~s', '$1', storageHtml($this));
    expect($kept)->toContain("wire:click=\"mountAction('keepRecordings')\"")->toContain("wire:click=\"mountAction('retentionScope')\"")
        ->toContain('Recordings you keep forever, projects kept forever, and recordings still uploading or transcribing are never deleted automatically. We tell you 3 days before anything moves to Trash.');
    $urdu = (string) preg_replace('~^.*?(data-storage-section="kept".*?</section>).*$~s', '$1', storageHtml($this, '/app/settings/storage', 'ur'));
    expect($urdu)->toContain('کچھ بھی ردی میں جانے سے 3 دن پہلے ہم آپ کو بتاتے ہیں۔');
});

it('keeps the row\'s "kept" in step with the person\'s own Keep recordings for', function () {
    storageWorld($this, 10 * STO_GB, STO_GB, 30);
    $this->person->forceFill(['retention_days' => 7])->save();

    expect(storagePanelRow(storageHtml($this)))->toContain('1 GB of 10 GB used · kept 7 days');

    // The plan deletes after 30 days by default, and lets them choose Never delete: "kept forever".
    storageWorld($this, 10 * STO_GB, STO_GB, 30, ['never_delete_allowed' => true]);
    $this->person->forceFill(['retention_days' => 0])->save();
    expect(storagePanelRow(storageHtml($this)))->toContain('1 GB of 10 GB used · kept forever')
        ->and(storagePanelRow(storageHtml($this, '/app/settings/storage', 'ur')))->toContain('ہمیشہ رکھی جاتی ہیں');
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
