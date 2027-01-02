<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Settings;
use App\Filament\Support\Notice as Notification;
use App\Models\AuditEvent;
use App\Models\Setting;
use App\Models\StaffRole;
use App\Services\Accounts\WebProof;
use App\Services\SettingsRepository;
use App\Services\SettingsTransfer;
use App\Support\SoundInEurope;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The privacy page says that AssemblyAI processes calls in Europe. So Settings, Recording, "Data region" warns at once when
| somebody chooses another place, asks before it saves, and a red line stands on every page of Admin while page and setting
| do not agree (App\Support\SoundInEurope).
*/

const REGION_SAYS = 'Our privacy page says that AssemblyAI processes calls in Europe.';
const REGION_THEN = 'If you go on, that page is wrong until we change it.';
const REGION_ASKS = "Send customers' calls to the United States?";

beforeEach(function (): void {
    Filament::setCurrentPanel('admin');
    $this->actingAs(Fx::superAdmin(), 'web');
});

function regionStored(): mixed
{
    return app(SettingsRepository::class)->get('assemblyai.region');
}

/** The page as the red line opens it: on the tab that holds the field. */
function regionOpened(): Testable
{
    return Livewire::withQueryParams(['tab' => 'recording'])->test(Settings::class);
}

function regionPage(string $region = 'us', array $more = []): Testable
{
    return regionOpened()->fillForm(['assemblyai_region' => $region, ...$more]);
}

function regionCode(): string
{
    return app(Google2FA::class)->getCurrentOtp(Fx::STAFF_TOTP_SECRET);
}

describe('the privacy page', function (): void {
    it('names AssemblyAI with its servers in Europe, whatever is stored, and says nowhere "US or EU"', function (string $url): void {
        foreach (['eu', 'us'] as $region) {
            app(SettingsRepository::class)->set('assemblyai.region', $region);
            expect((string) $this->get($url)->assertOk()->getContent())->toContain('<tr><td>AssemblyAI (servers in Europe)</td>')
                ->not->toContain('US or EU')->not->toContain('as set)');
        }
    })->with(['/privacy', '/privacy?lang=ur', '/privacy?lang=ar']);

    it('promises what a new server does, and what Admin asks for', function (): void {
        // Another place on the page needs another default and other words in Admin: they change together, or this is red.
        expect(SoundInEurope::ON_PAGE)->toBe('AssemblyAI (servers in Europe)')->and(SoundInEurope::PAGE_SAYS)->toBe(REGION_SAYS)->and(SoundInEurope::THEN_WRONG)->toBe(REGION_THEN)
            ->and(SettingsRepository::DEFAULTS['assemblyai.region'])->toBe('eu')->and(SoundInEurope::isTrue())->toBeTrue();
    });
});

describe('the field', function (): void {
    it('warns as soon as another place is chosen, and not for Europe', function (): void {
        $page = regionOpened()->assertDontSee('data-region-warning', false)->assertDontSee(REGION_SAYS);

        // In the frame of the red line: its sign, the first sentence as its title, the second under it.
        expect($page->set('data.assemblyai_region', 'us')->html())->toMatch('/<div data-problem-line[^>]* data-region-warning[^>]* role="alert"[^>]*>.*?fi-callout-icon'
            .'.*?fi-callout-heading[^>]*>(?:<span class="fi-sr-only">[^<]*<\/span>)?\s*'.preg_quote(REGION_SAYS, '/').'\s*<.*?fi-callout-description[^>]*>\s*'.preg_quote(REGION_THEN, '/').'\s*</s');
        $page->set('data.assemblyai_region', 'eu')->assertDontSee('data-region-warning', false);
        expect(regionStored())->toBe('eu')->and(Setting::query()->count())->toBe(0);
    });

    it('asks before it saves, with the code in the same window, and saves everything after a yes', function (): void {
        $page = regionPage(more: ['retention_days' => 45])->call('save')->assertActionMounted('otherRegion')->assertMountedActionModalSee([REGION_ASKS, REGION_SAYS.' '.REGION_THEN, 'Yes, use the United States', 'Keep Europe']);
        expect(Setting::query()->count())->toBe(0);

        $page->callMountedAction()->assertHasActionErrors(['proof' => 'required']);
        $page->fillForm(['proof' => '000000'])->callMountedAction()->assertHasActionErrors(['proof']);
        expect(Setting::query()->count())->toBe(0);

        $page->fillForm(['proof' => regionCode()])->callMountedAction()->assertHasNoActionErrors()->assertActionNotMounted('otherRegion')->assertNotified('Settings saved');
        expect(regionStored())->toBe('us')->and(app(SettingsRepository::class)->retentionDays())->toBe(45)
            ->and(AuditEvent::query()->where('event', 'settings_changed')->sole()->meta['keys'])->toContain('assemblyai.region');
    });

    it('asks also when the code was given a moment ago', function (): void {
        WebProof::remember();
        $page = regionPage()->call('save')->assertActionMounted('otherRegion');
        expect(regionStored())->toBe('eu');

        $page->callMountedAction()->assertHasNoActionErrors();
        expect(regionStored())->toBe('us');
    });

    it('keeps Europe with the other answer, and what else was typed stays on the page', function (): void {
        $page = regionPage(more: ['retention_days' => 45])->call('save')->assertActionMounted('otherRegion');

        $page->callAction('keepEurope')->assertActionNotMounted('otherRegion')
            ->assertSet('data.assemblyai_region', 'eu')->assertSet('data.retention_days', 45)->assertDontSee('data-region-warning', false);
        expect(Setting::query()->count())->toBe(0);
    });

    it('takes no yes for granted: each change is asked for, and a request that leaves the question out changes no region', function (): void {
        WebProof::remember();
        regionPage()->call('save')->callMountedAction();
        regionPage('eu')->call('save')->assertActionNotMounted('otherRegion')->assertNotified('Settings saved');
        expect(regionStored())->toBe('eu');

        regionPage()->call('save')->assertActionMounted('otherRegion');
        // The window for the code, opened by hand in its place.
        regionPage()->set('mountedActions', [['name' => 'confirmItsYou', 'arguments' => [], 'context' => [], 'data' => []]])->call('callMountedAction');
        expect(regionStored())->toBe('eu');
    });

    it('does not ask again for a place that is stored already, and goes back to Europe without a question', function (): void {
        WebProof::remember();
        app(SettingsRepository::class)->set('assemblyai.region', 'us');

        regionOpened()->assertSee('data-region-warning', false)->fillForm(['retention_days' => 45])->call('save')->assertActionNotMounted('otherRegion');
        expect(app(SettingsRepository::class)->retentionDays())->toBe(45)->and(regionStored())->toBe('us');
        regionPage('eu')->call('save')->assertActionNotMounted('otherRegion');
        expect(regionStored())->toBe('eu');
    });

    it('keeps Europe on every other way to save too: nobody was asked there', function (): void {
        WebProof::remember();
        $page = regionPage(more: ['retention_days' => 45])->instance();

        (new ReflectionMethod($page, 'persist'))->invoke($page, app(SettingsRepository::class));
        expect(regionStored())->toBe('eu')->and(app(SettingsRepository::class)->retentionDays())->toBe(45);
    });

    it('refuses a place that is none', function (): void {
        WebProof::remember();
        regionPage('moon')->call('save')->assertHasFormErrors(['assemblyai_region']);
        expect(Setting::query()->count())->toBe(0);
    });
});

it('never leaves Europe by a settings file, and says so; back to Europe it does', function (string $stored, string $inFile, string $after, bool $said): void {
    WebProof::remember();
    app(SettingsRepository::class)->set('assemblyai.region', $stored);
    $file = UploadedFile::fake()->createWithContent('settings.json', (string) json_encode(['format' => SettingsTransfer::FORMAT, 'version' => 1,
        'settings' => ['retention_days' => 60, 'assemblyai.region' => $inFile]]));

    $told = Notification::make()->title('Settings imported')->success();

    Livewire::test(Settings::class)->callAction('importSettings', ['file' => $file])->assertSet('data.assemblyai_region', $after)
        ->assertNotified($said ? $told->body('The data region stays Europe: a file cannot change that. Choose it here, under Recording.') : $told);

    expect(regionStored())->toBe($after)->and(app(SettingsRepository::class)->retentionDays())->toBe(60);
})->with([
    'an old file from before Europe' => ['eu', 'us', 'eu', true],
    'back to Europe' => ['us', 'eu', 'eu', false],
    'no change' => ['us', 'us', 'us', false],
]);

describe('the red line', function (): void {
    it('stands on every page of Admin while the page says Europe and the setting does not, and leads to the field', function (): void {
        app(SettingsRepository::class)->set('assemblyai.region', 'us');
        $panel = Filament::getPanel('admin');
        $pages = array_map(fn (string $page): string => $page::getUrl(panel: 'admin'), array_filter($panel->getPages(), fn (string $page): bool => $page::canAccess()));
        expect(count($pages))->toBeGreaterThan(20);
        $without = array_filter($pages, fn (string $page): bool => substr_count((string) $this->get($page)->assertOk()->getContent(), 'data-region-problem') !== 1);

        expect(array_values($without))->toBe([]);
        $this->get('/admin')->assertSee('Our privacy page is wrong right now.')->assertSee('It says that AssemblyAI processes calls in Europe. The data region is set to the United States.')
            ->assertSee('Open the data region')->assertSee(e(Settings::getUrl(['tab' => 'recording'], panel: 'admin')), false)->assertSee('role="alert"', false)
            // The one design for every such problem.
            ->assertSeeInOrder(['data-region-problem', 'data-problem-line'], false);
    });

    it('is not there while sound goes to Europe, and goes away with the setting', function (): void {
        foreach ([null, 'eu', 'us', 'eu'] as $region) {
            $region === null ?: app(SettingsRepository::class)->set('assemblyai.region', $region);
            expect(str_contains((string) $this->get('/admin')->assertOk()->getContent(), 'data-region-problem'))->toBe($region === 'us');
        }
    });

    it('is for super admins only', function (): void {
        app(SettingsRepository::class)->set('assemblyai.region', 'us');
        $support = Fx::user();
        $support->forceFill(['staff_role_id' => StaffRole::query()->where('key', 'support')->value('id'), 'app_authentication_secret' => Fx::STAFF_TOTP_SECRET])->save();

        $this->actingAs($support->fresh(), 'web')->get('/admin')->assertOk()->assertDontSee('data-region-problem', false);
    });
});
