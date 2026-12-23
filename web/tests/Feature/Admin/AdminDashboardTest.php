<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Enums\SourceDevice;
use App\Filament\Support\Tokens;
use App\Filament\Widgets\SessionsChart;
use App\Filament\Widgets\SourceStatsOverview;
use App\Models\CaptureSession;
use App\Models\Plan;
use App\Models\Workspace;
use App\Services\SettingsRepository;
use App\Services\Workspaces\PlanLimits;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Carbon;
use Tests\Feature\Admin\Support\AdminTestHelpers;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(AdminTestHelpers::class);

beforeEach(function () {
    Filament::setCurrentPanel('app');
    Carbon::setTestNow(Carbon::parse('2026-10-24 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

/** Calls a protected widget method so the computed data can be asserted directly. */
function adminWidgetData(object $widget, string $method): mixed
{
    return (new ReflectionMethod($widget, $method))->invoke($widget);
}

/** @return array<string, Stat> */
function adminStatsByLabel(): array
{
    $widget = new SourceStatsOverview;
    $stats = [];
    foreach (adminWidgetData($widget, 'getStats') as $stat) {
        $stats[(string) $stat->getLabel()] = $stat;
    }

    return $stats;
}

it('renders the dashboard for a super admin with every widget placed', function () {
    $admin = $this->signInAsAdmin(['name' => 'Farah Khan']);

    $html = $this->get('/app')->assertOk()->getContent();

    // Widgets load lazily, so the page carries their component names; their content is asserted below.
    expect($html)->toContain('Dashboard')
        ->toContain('SourceStatsOverview')
        ->toContain('SessionsChart')
        ->toContain('Farah Khan');
    expect($admin->is_super_admin)->toBeTrue();
});

it('registers the stats and chart widgets on the dashboard, and no account card (Settings has it)', function () {
    $this->signInAsAdmin();

    $widgets = collect(Filament::getWidgets())->all();

    expect($widgets)->toContain(SourceStatsOverview::class)
        ->toContain(SessionsChart::class)
        ->not->toContain(AccountWidget::class);
});

it('does not poll the server from the dashboard', function () {
    $this->signInAsAdmin();

    $this->get('/app')->assertOk()->assertDontSee('wire:poll', false);
    expect((new ReflectionProperty(SourceStatsOverview::class, 'pollingInterval'))->getDefaultValue())->toBeNull()
        ->and((new ReflectionProperty(SessionsChart::class, 'pollingInterval'))->getDefaultValue())->toBeNull();
});

it('lists the app shell\'s places in the sidebar (since v1.6: the desktop app\'s frame)', function () {
    $this->signInAsAdmin();

    $html = $this->get('/app')->assertOk()->getContent();

    foreach (['Find a page', 'Home', 'Library', 'Projects', 'Activity', 'Shared', 'Upload', 'Help &amp; shortcuts', 'Settings', 'Collapse sidebar'] as $label) {
        expect($html)->toContain($label);
    }
    expect($html)->toContain('fi-global-search'); // the command palette (Ctrl / Cmd + K)
});

it('counts sessions per source device with an icon and a text label', function () {
    $admin = $this->signInAsAdmin();
    CaptureSession::factory()->count(3)->create(['user_id' => $admin->id, 'source_device' => SourceDevice::Phone]);
    CaptureSession::factory()->count(2)->create(['user_id' => $admin->id, 'source_device' => SourceDevice::Desktop]);
    CaptureSession::factory()->create(['user_id' => $admin->id, 'source_device' => SourceDevice::Web]);

    $stats = adminStatsByLabel();

    expect($stats['Phone']->getValue())->toBe(3)
        ->and($stats['Desktop']->getValue())->toBe(2)
        ->and($stats['Web']->getValue())->toBe(1)
        ->and($stats['Phone']->getDescription())->toBe('recordings')
        // One of a kind is one recording, in English and Urdu.
        ->and($stats['Web']->getDescription())->toBe('recording')
        ->and($stats['Phone']->getIcon())->toBe(SourceDevice::Phone->getIcon())
        ->and($stats['Desktop']->getIcon())->toBe(SourceDevice::Desktop->getIcon())
        ->and($stats['Web']->getIcon())->toBe(SourceDevice::Web->getIcon());
});

it('says recording for one and recordings for none or more, in Urdu too', function () {
    $admin = $this->signInAsAdmin();
    CaptureSession::factory()->count(2)->create(['user_id' => $admin->id, 'source_device' => SourceDevice::Phone]);
    CaptureSession::factory()->create(['user_id' => $admin->id, 'source_device' => SourceDevice::Web]);
    app()->setLocale('ur');

    $stats = [];
    foreach (adminWidgetData(new SourceStatsOverview, 'getStats') as $stat) {
        $stats[] = (string) $stat->getDescription();
    }

    // Phone 2, Desktop 0, Web 1, in SourceDevice's order.
    expect(array_slice($stats, 0, 3))->toBe(['ریکارڈنگز', 'ریکارڈنگز', 'ریکارڈنگ']);
});

it('only counts the signed-in admin\'s own sessions', function () {
    $admin = $this->signInAsAdmin();
    $other = $this->makeAdmin();
    CaptureSession::factory()->create(['user_id' => $admin->id, 'source_device' => SourceDevice::Phone]);
    CaptureSession::factory()->count(4)->create(['user_id' => $other->id, 'source_device' => SourceDevice::Phone]);

    expect(adminStatsByLabel()['Phone']->getValue())->toBe(1);
});

it('does not count deleted sessions', function () {
    $admin = $this->signInAsAdmin();
    CaptureSession::factory()->count(2)->create(['user_id' => $admin->id, 'source_device' => SourceDevice::Phone]);
    CaptureSession::factory()->create(['user_id' => $admin->id, 'source_device' => SourceDevice::Phone])->delete();

    expect(adminStatsByLabel()['Phone']->getValue())->toBe(2);
});

it('shows zero for every source when the library is empty', function () {
    $this->signInAsAdmin();

    $stats = adminStatsByLabel();

    expect($stats['Phone']->getValue())->toBe(0)
        ->and($stats['Desktop']->getValue())->toBe(0)
        ->and($stats['Web']->getValue())->toBe(0)
        ->and($stats['Transcribed (30 days)']->getValue())->toBe('0 min');
});

it('adds up transcribed minutes for completed sessions in the last 30 days only', function () {
    $admin = $this->signInAsAdmin();
    $recent = now()->subDays(2);
    CaptureSession::factory()->create(['user_id' => $admin->id, 'status' => SessionStatus::Completed, 'started_at' => $recent, 'duration_ms' => 10 * 60000]);
    CaptureSession::factory()->create(['user_id' => $admin->id, 'status' => SessionStatus::Completed, 'started_at' => $recent, 'duration_ms' => 5 * 60000]);
    // Excluded: still processing, failed, too old, someone else's.
    CaptureSession::factory()->create(['user_id' => $admin->id, 'status' => SessionStatus::Processing, 'started_at' => $recent, 'duration_ms' => 99 * 60000]);
    CaptureSession::factory()->create(['user_id' => $admin->id, 'status' => SessionStatus::Failed, 'started_at' => $recent, 'duration_ms' => 99 * 60000]);
    CaptureSession::factory()->create(['user_id' => $admin->id, 'status' => SessionStatus::Completed, 'started_at' => now()->subDays(45), 'duration_ms' => 99 * 60000]);
    CaptureSession::factory()->create(['status' => SessionStatus::Completed, 'started_at' => $recent, 'duration_ms' => 99 * 60000]);

    expect(adminStatsByLabel()['Transcribed (30 days)']->getValue())->toBe('15 min');
});

it('renders the stat cards in the dashboard HTML', function () {
    $admin = $this->signInAsAdmin();
    CaptureSession::factory()->count(7)->create(['user_id' => $admin->id, 'source_device' => SourceDevice::Desktop]);

    $this->panelComponent(SourceStatsOverview::class)
        ->assertSee('Desktop')
        ->assertSee('7')
        ->assertSee('Transcribed (30 days)');
});

it('plots sessions per day for the last 14 days with one series per source', function () {
    $admin = $this->signInAsAdmin();
    CaptureSession::factory()->create(['user_id' => $admin->id, 'source_device' => SourceDevice::Phone, 'started_at' => Carbon::parse('2026-10-24 09:00', 'UTC')]);
    CaptureSession::factory()->create(['user_id' => $admin->id, 'source_device' => SourceDevice::Phone, 'started_at' => Carbon::parse('2026-10-24 10:00', 'UTC')]);
    CaptureSession::factory()->create(['user_id' => $admin->id, 'source_device' => SourceDevice::Desktop, 'started_at' => Carbon::parse('2026-10-20 10:00', 'UTC')]);
    CaptureSession::factory()->create(['user_id' => $admin->id, 'source_device' => SourceDevice::Web, 'started_at' => Carbon::parse('2026-10-11 10:00', 'UTC')]);

    $data = adminWidgetData(new SessionsChart, 'getData');
    $series = collect($data['datasets'])->keyBy('label');

    expect($data['labels'])->toHaveCount(14)
        ->and($data['labels'][0])->toBe('Oct 11')
        ->and($data['labels'][13])->toBe('Oct 24')
        ->and($series->keys()->all())->toBe(['Phone', 'Desktop', 'Web'])
        ->and($series['Phone']['data'][13])->toBe(2)
        ->and($series['Desktop']['data'][9])->toBe(1)
        ->and($series['Web']['data'][0])->toBe(1)
        ->and(array_sum($series['Phone']['data']))->toBe(2)
        ->and(array_sum($series['Desktop']['data']))->toBe(1)
        ->and(array_sum($series['Web']['data']))->toBe(1);
});

it('leaves out sessions older than 14 days and other admins\' sessions from the chart', function () {
    $admin = $this->signInAsAdmin();
    $other = $this->makeAdmin();
    CaptureSession::factory()->create(['user_id' => $admin->id, 'source_device' => SourceDevice::Phone, 'started_at' => Carbon::parse('2026-10-09 10:00', 'UTC')]);
    CaptureSession::factory()->create(['user_id' => $other->id, 'source_device' => SourceDevice::Phone, 'started_at' => Carbon::parse('2026-10-24 10:00', 'UTC')]);

    $data = adminWidgetData(new SessionsChart, 'getData');

    foreach ($data['datasets'] as $dataset) {
        expect(array_sum($dataset['data']))->toBe(0);
    }
});

it('draws the chart in the brand\'s colours in the classic console too, with no indigo', function () {
    $this->signInAsAdmin();

    $colours = collect(adminWidgetData(new SessionsChart, 'getData')['datasets'])->mapWithKeys(fn (array $d): array => [$d['label'] => $d['backgroundColor']]);
    expect($colours->all())->toBe([
        'Phone' => Tokens::colour('success-default'), 'Desktop' => Tokens::colour('accent-default'), 'Web' => Tokens::colour('text-secondary'),
    ])->and($colours['Desktop'])->toBe('#0F6E6A')->and($colours->values()->map(fn (string $c): string => strtoupper($c))->all())->not->toContain('#3E63DD');
});

it('renders a bar chart canvas on the dashboard', function () {
    $this->signInAsAdmin();

    $this->panelComponent(SessionsChart::class)
        ->assertSee('Recordings · last 14 days')
        ->assertSeeHtml('<canvas');
    expect(adminWidgetData(new SessionsChart, 'getType'))->toBe('bar');
});

it('buckets the chart by the console time zone rather than UTC', function () {
    $admin = $this->signInAsAdmin();
    app(SettingsRepository::class)->set('display.timezone', 'Pacific/Kiritimati'); // UTC+14
    // 11:00 UTC on Oct 24 is 01:00 on Oct 25 in the console's zone, which is how the Sessions list shows it.
    CaptureSession::factory()->create(['user_id' => $admin->id, 'source_device' => SourceDevice::Phone, 'started_at' => Carbon::parse('2026-10-24 11:00', 'UTC')]);

    $data = adminWidgetData(new SessionsChart, 'getData');
    $phone = collect($data['datasets'])->firstWhere('label', 'Phone');

    expect($data['labels'][13])->toBe('Oct 25')
        ->and($phone['data'][13])->toBe(1);
});

// --- This month's minutes (A5.2; since BW-17 the plan's, never a cost) ----------------------------------------------

it('shows this month\'s minutes against the plan on the dashboard, and never what they cost', function () {
    $admin = $this->signInAsAdmin();
    $limit = app(PlanLimits::class)->limit((int) $admin->current_workspace_id, 'monthly_minutes', $admin->id);

    $stat = adminStatsByLabel()['This month'];

    expect($stat->getValue())->toBe('0 min')
        ->and($stat->getDescription())->toBe($limit === null ? 'No monthly limit' : 'of '.number_format((float) $limit, 0).' min')
        ->and($stat->getColor())->toBe('gray');
    $this->panelComponent(SourceStatsOverview::class)->assertSee('This month')->assertDontSee('$0.00');
});

it('tells a Free customer the plan\'s 120 minutes, not "No monthly limit"', function () {
    $free = Plan::query()->where('key', 'free')->firstOrFail();
    $free->forceFill(['monthly_minutes' => 120])->save();
    $person = Fx::user();
    Workspace::query()->whereKey($person->current_workspace_id)->update(['plan_id' => $free->id]);
    $this->actingAs($person, 'web');
    Filament::setCurrentPanel(Filament::getPanel('app'));

    $stat = adminStatsByLabel()['This month'];

    expect($stat->getValue())->toBe('0 min')->and($stat->getDescription())->toBe('of 120 min');
});

it('describes the plan\'s minutes and turns red once they are used up', function (float $used, ?int $limit, bool $reached, string $value, string $description, string $colour) {
    $stat = SourceStatsOverview::monthStat($used, $limit, $reached);

    expect($stat->getValue())->toBe($value)
        ->and($stat->getDescription())->toBe($description)
        ->and($stat->getColor())->toBe($colour);
})->with([
    'a plan with no limit' => [812.5, null, false, '813 min', 'No monthly limit', 'gray'],
    'a plan\'s minutes' => [100.0, 120, false, '100 min', 'of 120 min', 'gray'],
    'used up' => [3000.0, 3000, true, '3,000 min', 'of 3,000 min', 'danger'],
]);

// Since BW-17 the card counts the plan's minutes, so it draws a month, not money (Transcribed has the clock).
it('draws This month with a calendar, not banknotes', function () {
    expect(SourceStatsOverview::monthStat(0.0, 120, false)->getIcon())->toBe(Heroicon::OutlinedCalendarDays);
});

// W-204: "0.0 min · $0.00" wrapped after its "·" in a narrow card (Urdu, 720 px). Since BW-17 the card shows minutes
// only, so there is no "·" left to strand and no amount in dollars.
it('keeps This month free of a "·" and of dollars, so a narrow card never ends a line on the dot', function () {
    $stat = SourceStatsOverview::monthStat(0.0, 3000, false);

    expect((string) $stat->getValue())->not->toContain('·')->not->toContain('$')
        ->and((string) $stat->getDescription())->not->toContain('·')->not->toContain('$');
});
