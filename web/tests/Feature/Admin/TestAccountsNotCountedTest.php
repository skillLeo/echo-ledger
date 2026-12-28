<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Admin\Pages\AppVersions;
use App\Filament\Admin\Pages\Dashboard;
use App\Filament\Admin\Pages\MissedRecordings;
use App\Filament\Admin\Pages\Plans;
use App\Filament\Admin\Pages\PromoCodesPage;
use App\Filament\Admin\Pages\ReportedAnswers;
use App\Filament\Admin\Pages\ServerUsage;
use App\Filament\Admin\Pages\Settings;
use App\Filament\Admin\Pages\ShareChecks;
use App\Filament\Admin\Pages\StorageAddonsPage;
use App\Filament\Admin\Pages\StorageReports;
use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Filament\Admin\Resources\Customers\Pages\ListCustomers;
use App\Filament\Admin\Resources\Customers\Pages\ViewCustomer;
use App\Models\AiFeedback;
use App\Models\AssistPrep;
use App\Models\AssistSession;
use App\Models\AssistSuggestion;
use App\Models\AssistUsage;
use App\Models\AuditEvent;
use App\Models\Device;
use App\Models\MadadCall;
use App\Models\MissedRecording;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\PromoCodeUse;
use App\Models\Screen;
use App\Models\ShareCheckResult;
use App\Models\StorageAddon;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Models\UserAddon;
use App\Models\Workspace;
use App\Services\Assist\AssistMonitor;
use App\Services\Assist\AssistStats;
use App\Services\Assist\Http\SuggestionEngine;
use App\Services\Madad\TryNumbers;
use App\Services\Screens\ScreenUsage;
use App\Services\Storage\StorageReport;
use App\Services\Usage\UsageBreakdown;
use App\Services\Workspaces\CurrentWorkspace;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once dirname(__DIR__).'/Madad/Support/madad_routes.php';
require_once dirname(__DIR__).'/Madad/Support/call_tickets.php';

uses(ApiClient::class);

/*
 * MX-70: our own test account stands in no number about customers: people, workspaces, plans, usage and costs, on every admin
 * page and in every report. The flag is on its workspace (workspaces.is_test), never its address in the code. Its own page
 * still shows what it used, and what guards the bill or the disk still counts everybody (docs/ADMIN_GUIDE.md).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-03-24 12:00:00');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->person = function (string $name): Device {
        $user = Fx::user(['name' => $name, 'email' => strtolower($name).'@example.test']);

        return Fx::device($user, ['platform' => 'android', 'app_version' => $name === 'Tester' ? '1.0.1' : '2.0.0']);
    };
    $this->customer = ($this->person)('Customer');
    $this->tester = ($this->person)('Tester');
    $this->flag = fn (bool $on = true): int => Workspace::query()->whereKey($this->tester->workspace_id)->update(['is_test' => $on]);
    ($this->flag)();
    $this->both = fn (callable $make): array => array_map(fn (Device $d): mixed => unscoped(fn (): mixed => $make($d)), [$this->customer, $this->tester]);
    $this->range = [now()->startOfMonth(), now()->addDay()];
    $this->spend = fn (Device $d, array $more = []): UsageLedgerEntry => UsageLedgerEntry::query()->create(['workspace_id' => $d->workspace_id, 'user_id' => $d->user_id, 'source' => 'server', 'report_id' => (string) Str::uuid(),
        'use_case' => 'final_transcript', 'provider' => 'groq', 'duration_ms' => 600_000, 'channels' => 1, 'billed_ms' => 600_000, 'unit_price_usd' => 0.1, 'cost_usd' => 0.5,
        'billable' => true, 'occurred_at' => now()->subHour(), ...$more]);
});

it('leaves its workspace out of the overview, and tells of it on its own page', function () {
    $this->actingAs(Fx::superAdmin(), 'web');

    $this->get(Dashboard::getUrl(panel: 'admin'))->assertOk()->assertSee('customer@example.test')->assertDontSee('tester@example.test');
    $this->get(ViewCustomer::getUrl(['record' => $this->tester->user_id], panel: 'admin'))->assertOk()->assertSee('Test account, in no customer number');
    $this->get(ViewCustomer::getUrl(['record' => $this->customer->user_id], panel: 'admin'))->assertOk()->assertDontSee('Test account');
});

it('leaves it out of the customer list and its file, until staff ask for test accounts', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    [$customer, $tester] = [$this->customer->user, $this->tester->user];

    Livewire::test(ListCustomers::class)->assertCanSeeTableRecords([$customer])->assertCanNotSeeTableRecords([$tester])
        ->filterTable('test', 'only')->assertCanSeeTableRecords([$tester])->assertCanNotSeeTableRecords([$customer])
        ->filterTable('test', 'all')->assertCanSeeTableRecords([$customer, $tester]);
    expect(CustomerResource::customers()->pluck('email')->all())->toContain('customer@example.test')->not->toContain('tester@example.test');

    // Without a test account there is nothing to choose.
    ($this->flag)(false);
    Livewire::test(ListCustomers::class)->assertCanSeeTableRecords([$customer, $tester])->assertTableFilterHidden('test');
});

it('leaves its minutes, tokens and money out of the server\'s usage', function () {
    ($this->both)($this->spend);
    ($this->spend)($this->tester, ['use_case' => 'views', 'provider' => 'anthropic', 'billed_ms' => 0, 'duration_ms' => 0, 'input_tokens' => 1000, 'output_tokens' => 1000]);
    $usage = app(UsageBreakdown::class);
    $report = $usage->report(...$this->range);

    expect($report['totals'])->toMatchArray(['minutes' => 10.0, 'input_tokens' => 0])
        ->and(array_column($report['people'], 'email'))->toBe(['customer@example.test'])
        ->and(array_column($report['workspaces'], 'id'))->toBe([$this->customer->workspace_id])
        ->and(array_column($report['providers'], 'key'))->toBe(['groq'])
        ->and(array_sum(array_column($usage->daily(...$this->range), 'minutes')))->toBe(10.0)
        ->and(last($usage->trend())['minutes'])->toBe(10.0)
        ->and(json_encode($usage->csv(...$this->range)))->not->toContain('tester@example.test');

    // Asked for by name it is all there: on its own page, for its own person, and when staff pick its workspace.
    expect($usage->report(...[...$this->range, $this->tester->workspace_id])['totals']['minutes'])->toBe(10.0)
        ->and($usage->report(...[...$this->range, null, $this->tester->user_id])['totals']['minutes'])->toBe(10.0)
        ->and(array_sum(array_column($usage->daily(...[...$this->range, $this->tester->workspace_id]), 'minutes')))->toBe(10.0)
        ->and(last($usage->trend($this->tester->workspace_id))['minutes'])->toBe(10.0);

    $this->actingAs(Fx::superAdmin(), 'web');
    Livewire::test(ServerUsage::class)->assertSee('Test accounts are left out');
    ($this->flag)(false);
    expect($usage->report(...$this->range)['totals']['minutes'])->toBe(20.0);
    Livewire::test(ServerUsage::class)->assertDontSee('Test accounts are left out');
});

it('leaves its screens out of what a meeting hour takes', function () {
    ($this->both)(function (Device $d): void {
        $session = Fx::session($d->user, $d, ['workspace_id' => $d->workspace_id, 'duration_ms' => 3_600_000, 'started_at' => now()->subHour()]);
        Screen::query()->withoutGlobalScopes()->create(['workspace_id' => $d->workspace_id, 'capture_session_id' => $session->id, 'at_ms' => 0, 'width' => 1, 'height' => 1,
            'trigger' => 'change', 'sha256' => hash('sha256', $session->id), 'mime' => 'image/webp', 'bytes' => 100, 'stored_bytes' => 100]);
    });

    expect(app(ScreenUsage::class)->between(...$this->range)['screens'])->toBe(1)
        ->and(app(ScreenUsage::class)->between(...[...$this->range, $this->tester->workspace_id])['screens'])->toBe(1);
});

it('leaves it out of what the Call Assistant does now', function () {
    ($this->both)(function (Device $d): void {
        $ids = ['workspace_id' => $d->workspace_id, 'user_id' => $d->user_id];
        $session = AssistSession::query()->withoutGlobalScopes()->create([...$ids, 'mode' => 'fast', 'plan' => 'pro', 'practice' => true, 'platform' => 'desktop', 'status' => 'active',
            'started_at' => now()->subMinutes(2), 'seconds_used' => 120]);
        AssistUsage::query()->create([...$ids, 'assist_session_id' => $session->id, 'plan' => 'pro', 'suggestion_id' => $session->id.'-1', 'provider' => 'anthropic', 'mode' => 'fast',
            'occurred_at' => now()->subMinute(), 'model' => 'claude-haiku-5-5', 'kind' => 'answer', 'outcome' => 'done', 'input_tokens' => 10, 'cached_tokens' => 0, 'written_tokens' => 0,
            'output_tokens' => 0, 'cost_usd' => 0.25]);
    });

    $now = app(AssistMonitor::class)->now();
    expect($now['sessions'])->toMatchArray(['active' => 1, 'active_practice' => 1, 'started_hour' => 1, 'started_today' => 1])
        ->and($now['hour'])->toMatchArray(['suggestions' => 1, 'cost_usd' => 0.25]);
    ($this->flag)(false);
    $now = app(AssistMonitor::class)->now();
    expect($now['sessions'])->toMatchArray(['active' => 2, 'started_hour' => 2])->and($now['hour'])->toMatchArray(['suggestions' => 2, 'cost_usd' => 0.5]);
});

it('leaves it out of the Call Assistant\'s numbers', function () {
    ($this->both)(function (Device $d): void {
        $ids = ['workspace_id' => $d->workspace_id, 'user_id' => $d->user_id];
        $session = AssistSession::query()->withoutGlobalScopes()->create([...$ids, 'mode' => 'fast', 'plan' => 'pro', 'practice' => true, 'platform' => 'desktop', 'status' => 'ended',
            'started_at' => now()->subHours(2), 'ended_at' => now()->subHour(), 'seconds_used' => 3600]);
        AssistUsage::query()->create([...$ids, 'assist_session_id' => $session->id, 'plan' => 'pro', 'suggestion_id' => $session->id.'-1', 'provider' => 'anthropic', 'mode' => 'fast',
            'occurred_at' => now()->subHour(), 'model' => 'claude-haiku-5-5', 'kind' => 'answer', 'outcome' => 'done', 'input_tokens' => 10, 'cached_tokens' => 0, 'written_tokens' => 0,
            'output_tokens' => 0, 'cost_usd' => 0.25]);
        AssistSuggestion::query()->create(['assist_session_id' => $session->id, 'suggestion_id' => $session->id.'-2', 'mode' => 'fast', 'kind' => array_key_first(AssistStats::SHOWN_ROUTES), 'model' => SuggestionEngine::PREPARED, 'text' => 'Yes.', 'shown_at' => now()->subHour(), 'e2e_ms' => 100]);
        AssistPrep::query()->withoutGlobalScopes()->create([...$ids, 'meeting_type' => 'sales', 'title' => 'Prep', 'hint_level' => 'full', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft'])
            ->forceFill(['prep_status' => 'failed', 'prep_error' => 'timeout'])->save();
        ($this->spend)($d, ['use_case' => 'practice', 'provider' => 'soniox']);
    });
    $stats = fn (): array => app(AssistStats::class)->between(...$this->range);
    $one = $stats();

    expect($one['totals'])->toMatchArray(['calls' => 1, 'cost_usd' => 0.25, 'sessions' => 1, 'hours' => 1.0])
        ->and(collect($one['plans'])->firstWhere('plan', 'pro'))->toMatchArray(['calls' => 1, 'sessions' => 1]);
    // Every other figure of the page too: with the customer alone on the server the whole answer is the same.
    ($this->flag)(false);
    expect($stats())->not->toEqual($one);
    ($this->flag)();
    unscoped(function (): void {
        foreach ([AssistUsage::class, AssistPrep::class, UsageLedgerEntry::class] as $model) {
            $model::query()->withoutGlobalScopes()->where('user_id', $this->tester->user_id)->delete();
        }
        AssistSession::query()->withoutGlobalScopes()->where('user_id', $this->tester->user_id)->forceDelete();
    });
    expect($stats())->toEqual($one);
});

it('leaves it out of the storage report, but not out of the disk', function () {
    DB::table('users')->whereIn('id', [$this->customer->user_id, $this->tester->user_id])->update(['alert_level' => 'warning', 'used_bytes' => 100]);
    $this->actingAs(Fx::superAdmin(), 'web');

    expect(app(StorageReport::class)->levelCounts()['warning'])->toBe(1)->and(app(StorageReport::class)->disk()['accounts_bytes'])->toBe(200);
    Livewire::test(StorageReports::class)->assertCanSeeTableRecords([$this->customer->user])->assertCanNotSeeTableRecords([$this->tester->user]);
});

it('leaves it out of the plans\' workspaces, and still keeps a plan that only it uses', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    $plan = Plan::query()->where('key', 'business')->firstOrFail();
    Workspace::query()->whereIn('id', [$this->customer->workspace_id, $this->tester->workspace_id])->update(['plan_id' => $plan->id]);
    Livewire::test(Plans::class)->assertTableColumnStateSet('customers_count', 1, $plan)->assertTableActionHidden('delete', $plan);

    Workspace::query()->whereKey($this->customer->workspace_id)->update(['plan_id' => Plan::free()->id]);
    Livewire::test(Plans::class)->assertTableColumnStateSet('customers_count', 0, $plan)->assertTableActionHidden('delete', $plan);
});

it('leaves it out of how many share a plan, on Settings', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    $plan = Plan::query()->where('key', 'business')->firstOrFail();
    Workspace::query()->whereIn('id', [CurrentWorkspace::id(), $this->customer->workspace_id, $this->tester->workspace_id])->update(['plan_id' => $plan->id]);

    Livewire::test(Settings::class)->set('activeTab', 'storage')->assertSee('shared by 2 workspaces');
    ($this->flag)(false);
    Livewire::test(Settings::class)->set('activeTab', 'storage')->assertSee('shared by 3 workspaces');
});

it('leaves it out of what was sold and which codes were used', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    $pack = StorageAddon::query()->create(['name' => 'Pack', 'bytes' => 1024, 'price' => 100, 'currency' => 'PKR', 'active' => true]);
    $free = PromoCode::query()->create(['code' => 'OPENCODE', 'plan' => 'pro', 'percent' => 10, 'months' => 1, 'active' => true]);
    $few = PromoCode::query()->create(['code' => 'TWOTIMES', 'plan' => 'pro', 'percent' => 10, 'months' => 1, 'max_uses' => 2, 'active' => true]);
    ($this->both)(function (Device $d) use ($pack, $free, $few): void {
        UserAddon::query()->create(['user_id' => $d->user_id, 'storage_addon_id' => $pack->id, 'bytes' => 1024, 'period' => 'month', 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth()]);
        foreach ([$free, $few] as $code) {
            PromoCodeUse::query()->create(['promo_code_id' => $code->id, 'user_id' => $d->user_id, 'used_at' => now()]);
        }
    });

    Livewire::test(StorageAddonsPage::class)->assertTableColumnStateSet('sold_count', 1, $pack);
    // A code with a limit is used up by a test as well: the page says why.
    Livewire::test(PromoCodesPage::class)->assertTableColumnFormattedStateSet('uses_count', '1', $free)
        ->assertTableColumnFormattedStateSet('uses_count', '1 of 2, and 1 by a test account', $few)->assertTableColumnStateSet('active', 'Used up', $few);
});

it('leaves its devices, missed calls, share checks and thumbs out', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    ($this->both)(function (Device $d): void {
        MissedRecording::query()->create(['user_id' => $d->user_id, 'device_id' => $d->id, 'workspace_id' => $d->workspace_id, 'client_ref' => (string) Str::uuid(), 'platform' => 'android',
            'app_version' => '2.0.0', 'source_app' => 'whatsapp', 'call_started_at' => now()->subDay(), 'call_duration_s' => 60, 'reason' => 'permission']);
        ShareCheckResult::query()->create(['user_id' => $d->user_id, 'device_id' => $d->id, 'platform' => 'windows', 'os_build' => '10.0.26100', 'app_version' => '2.0.0', 'method' => 'wgc', 'result' => 'pass']);
        AiFeedback::query()->create(['user_id' => $d->user_id, 'surface' => 'ask', 'client' => 'android', 'rating' => 'up']);
    });

    expect(MissedRecordings::counts()->get()->pluck('user_id')->all())->toBe([$this->customer->user_id])
        ->and((int) ShareChecks::matrix()->get()->sum('passed'))->toBe(1);
    Livewire::test(ReportedAnswers::class)->assertSee('1 thumbs up');
    Livewire::test(AppVersions::class)->assertSee('1 signed in, the oldest 2.0.0.')->assertDontSee('1.0.1');
});

it('leaves its calls out of the weekly numbers of the calls, and books their money all the same', function () {
    assistRelaySetUp();
    madadOpen(base_path('routes/madad'));
    ($this->both)(function (Device $d): void {
        callChecksFor($d);
        $session = Fx::session($d->user, $d, ['workspace_id' => $d->workspace_id]);
        MadadCall::query()->create(['capture_session_id' => $session->id, 'workspace_id' => $d->workspace_id, 'user_id' => $d->user_id, 'tickets' => 1, 'held_cents' => 0, 'ticket_ends_at' => now()->addMinutes(10)]);
        $sent = callQuestion('POST', '/api/internal/madad/calls/numbers', (string) json_encode(['call' => $session->id, 'part' => 1, 'rows' => [['language' => 'ar-AE', 'engine' => 'mai-2.5', 'job' => 'ear2', 'asked' => 10,
            'right' => 8, 'wrong' => 1, 'tries' => 9, 'no_timeout' => 1, 'within_1200' => 5, 'within_2500' => 7, 'within_6000' => 8, 'sound_ms' => 60_000, 'cost_micro_usd' => 6_000]]]));
        expect($sent->status())->toBeLessThan(300, (string) $sent->getContent());
        TryNumbers::count($d->user_id, 1, true);
    });

    expect((int) DB::table('madad_numbers')->sum('asked'))->toBe(10)
        ->and((int) DB::table('madad_try_numbers')->sum('good'))->toBe(1)
        ->and(UsageLedgerEntry::query()->withoutGlobalScopes()->where('user_id', $this->tester->user_id)->where('cost_usd', '>', 0)->count())->toBe(1);
});

it('flags the test account by a command that names it only there', function () {
    ($this->flag)(false);
    $flags = fn (): array => Workspace::query()->where('is_test', true)->pluck('id')->all();

    $this->artisan('echoledger:test-account', ['email' => 'tester@example.test'])->expectsOutputToContain('Nothing changed')->assertSuccessful();
    expect($flags())->toBe([]);
    $this->artisan('echoledger:test-account', ['email' => ' Tester@Example.test ', '--apply' => true])->assertSuccessful();
    expect($flags())->toBe([$this->tester->workspace_id])
        ->and(AuditEvent::query()->where('event', 'test_account_changed')->count())->toBe(1);
    $this->artisan('echoledger:test-account', ['email' => 'nobody@example.test', '--apply' => true])->assertFailed();
    $this->artisan('echoledger:test-account', ['email' => 'tester@example.test', '--off' => true, '--apply' => true])->assertSuccessful();
    expect($flags())->toBe([]);
});

it('takes the flag along to a workspace the test account makes, and to nobody else', function () {
    $workspaces = app(Workspaces::class);
    $new = $workspaces->createFor($this->tester->user, 'Second');
    expect($new->fresh()->is_test)->toBeTrue()->and($workspaces->createFor($this->customer->user, 'Second')->fresh()->is_test)->toBeFalse()
        ->and($workspaces->createFor(User::factory()->create(), 'First')->fresh()->is_test)->toBeFalse();

    // A customer in a test workspace, also one who owns it beside their own, stays a customer.
    $workspaces->addMember($new, $this->customer->user, WorkspaceRole::Member);
    expect(CustomerResource::customers()->pluck('email')->all())->toContain('customer@example.test');
    DB::table('workspace_user')->where('workspace_id', $new->id)->where('user_id', $this->customer->user_id)->update(['role' => 'owner']);
    expect(CustomerResource::customers()->pluck('email')->all())->toContain('customer@example.test');
});

it('has no address of a test account in the code', function () {
    $found = [];
    foreach (['app', 'config', 'database', 'resources', 'routes'] as $folder) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($folder), FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && preg_match('/\.(php|json|js|md)$/', $file->getFilename()) === 1 && preg_match('/test-account@/i', (string) file_get_contents($file->getPathname())) === 1) {
                $found[] = $file->getPathname();
            }
        }
    }
    expect($found)->toBe([]);
});
