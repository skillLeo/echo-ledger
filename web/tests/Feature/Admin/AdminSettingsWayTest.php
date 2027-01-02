<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Dashboard;
use App\Filament\Admin\Pages\Settings;
use App\Filament\Support\NoticeTargets;
use App\Mail\MailServerChangedMail;
use App\Models\StaffRole;
use App\Models\User;
use App\Services\Accounts\WebProof;
use App\Services\ActivityFeed;
use App\Services\CredentialVault;
use App\Services\MailSettings;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The ways to the settings of the admin panel: "Settings" at the bottom of its menu opens them, not the person's own (those
| are under the round picture), and whatever sends somebody to the mail settings opens them on their own tab.
*/

/** A member of staff whose role has only [$permissions], with two-step sign-in, as /admin needs. */
function settingsWayStaff(array $permissions): User
{
    $role = StaffRole::query()->create(['key' => 'way-'.bin2hex(random_bytes(3)), 'name' => 'Way '.bin2hex(random_bytes(3)), 'permissions' => $permissions, 'is_system' => false]);
    $staff = Fx::user();
    $staff->forceFill(['staff_role_id' => $role->id, 'app_authentication_secret' => Fx::STAFF_TOTP_SECRET])->save();

    return $staff->fresh();
}

/** @return array{href: string, here: bool} where "Settings" at the bottom of the menu of [$path] leads, and whether it is marked */
function settingsWayFooter(object $test, string $path): array
{
    $html = (string) $test->get($path)->assertOk()->getContent();
    preg_match('/<div class="el-sb-footer">.*?<a href="([^"]*)"([^>]*)>.*?<span class="el-sb-label">Settings<\/span>/s', $html, $link);
    expect($link)->not->toBe([], $path);
    $marked = str_contains($link[2], 'el-on');
    expect(str_contains($link[2], 'aria-current="page"'))->toBe($marked);

    return ['href' => html_entity_decode($link[1]), 'here' => $marked];
}

it('opens the settings of the admin panel from the bottom of its menu, for everybody who may open them', function (?array $permissions) {
    $this->actingAs($permissions === null ? Fx::superAdmin() : settingsWayStaff($permissions), 'web');
    $settings = Settings::getUrl(panel: 'admin');

    expect(settingsWayFooter($this, '/admin'))->toBe(['href' => $settings, 'here' => false])
        // While one is there, the entry in the list above is the one that is marked.
        ->and(settingsWayFooter($this, $settings))->toBe(['href' => $settings, 'here' => false]);
    expect(preg_match_all('/<a href="'.preg_quote($settings, '/').'"[^>]*aria-current="page"/', (string) $this->get($settings)->getContent()))->toBe(1);
})->with(['a super admin' => [null], 'staff who manage settings' => [['settings.manage']]]);

it('keeps the person\'s own settings there for staff who may not open those', function () {
    $this->actingAs(settingsWayStaff(['customers.view']), 'web');
    $own = (string) Filament::getPanel('app')->getProfileUrl();

    $this->get(Settings::getUrl(panel: 'admin'))->assertForbidden();
    expect(settingsWayFooter($this, '/admin'))->toBe(['href' => $own, 'here' => false]);
});

it('changes nothing in the app\'s own menu, for a super admin either', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    $own = (string) Filament::getPanel('app')->getProfileUrl();

    expect(settingsWayFooter($this, '/app/sessions'))->toBe(['href' => $own, 'here' => false]);
});

it('has the person\'s own settings under the round picture of the admin panel, by a name of their own', function (?array $permissions) {
    $this->actingAs($permissions === null ? Fx::superAdmin() : settingsWayStaff($permissions), 'web');
    $html = (string) $this->get('/admin')->assertOk()->getContent();
    preg_match_all('/<a[^>]*href="([^"]*)"[^>]*class="[^"]*fi-dropdown-list-item[^"]*"[^>]*>(?:(?!<\/a>).)*<span class="fi-dropdown-list-item-label">([^<]*)<\/span>/s', $html, $items);
    $menu = array_combine(array_map(trim(...), $items[2]), $items[1]);

    expect($menu)->toHaveKey('My settings')->not->toHaveKey('Account')->and($menu['My settings'])->toBe((string) Filament::getPanel('app')->getProfileUrl());
})->with(['a super admin' => [null], 'staff who see customers' => [['customers.view']]]);

it('opens the mail settings on their own tab from wherever it sends somebody there', function () {
    $admin = Fx::superAdmin(['email' => 'boss@mailbox.internal']);
    $this->actingAs($admin, 'web');
    $tab = Settings::getUrl(['tab' => 'email'], panel: 'admin');
    expect($tab)->toEndWith('/admin/settings?tab=email');

    // The note while no mail is set up at all.
    expect((string) $this->get('/admin')->assertOk()->getContent())->toMatch('/data-mail-not-set-up.*?href="'.preg_quote(e($tab), '/').'"/s');

    // The mail and the item in the bell about a change of the mail server.
    Mail::fake();
    Filament::setCurrentPanel('admin');
    app(SettingsRepository::class)->setMany(['mail.host' => 'smtp.saved.test', 'mail.port' => 587]);
    WebProof::remember();
    Livewire::test(Settings::class)->fillForm(['mail_host' => 'smtp.new.test'])->call('save')->assertHasNoFormErrors();
    Mail::assertSent(MailServerChangedMail::class, fn (MailServerChangedMail $mail): bool => $mail->url === $tab);
    expect(NoticeTargets::forNotification($admin->notifications()->sole(), $admin))->toBe($tab);

    // The item that the site cannot send mail, and no longer once it is over.
    app(ActivityFeed::class)->serverProblem('No mail', 'Open Admin, Settings, Email.', ActivityFeed::MAIL_PROBLEM_KEY);
    $item = fn () => $admin->notifications()->where('dedupe_key', ActivityFeed::MAIL_PROBLEM_KEY)->sole();
    expect(NoticeTargets::forNotification($item(), $admin))->toEndWith('/admin/settings?tab=email');
    $this->get(NoticeTargets::forNotification($item(), $admin))->assertOk();
    app(ActivityFeed::class)->serverProblemResolved('Fixed', 'Mail goes again.', ActivityFeed::MAIL_PROBLEM_KEY);
    expect(NoticeTargets::forNotification($item(), $admin))->toBe(Dashboard::getUrl(panel: 'admin'));

    // Every other problem of the server opens the overview, as before, and nobody else is sent to Admin.
    app(ActivityFeed::class)->serverProblem('PHP', 'Something is missing.');
    $php = $admin->notifications()->where('dedupe_key', 'server_problem:php')->sole();
    expect(NoticeTargets::forNotification($php, $admin))->toBe(Dashboard::getUrl(panel: 'admin'));
    $admin->forceFill(['is_super_admin' => false])->save();
    expect(NoticeTargets::forNotification($php, $admin->fresh()))->toBeNull();
});

it('says of the mail password only that it is stored and since when, never its last signs', function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs(Fx::superAdmin(), 'web');
    app(CredentialVault::class)->put(...[...MailSettings::VAULT, 'a-long-password-7391']);
    app(CredentialVault::class)->put('assemblyai', 'api_key', 'a-long-key-5520');

    expect(app(CredentialVault::class)->describe(...MailSettings::VAULT))->toMatch('/^Stored · updated .+$/');
    $html = Livewire::test(Settings::class)->set('activeTab', 'email')->html();
    expect($html)->toContain('Now: Stored · updated ')->not->toContain('7391')->not->toContain('ends …');
    // A key is known by its last signs, as before.
    expect(app(CredentialVault::class)->describe('assemblyai', 'api_key'))->toContain('ends …5520')
        ->and(app(CredentialVault::class)->describe('mail', 'nothing'))->toBe('Not set');
});
