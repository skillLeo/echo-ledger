<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\ServerUsage;
use App\Filament\Admin\Pages\Settings;
use App\Filament\Admin\Pages\StorageAlertsSettings;
use App\Filament\Admin\Pages\UpgradeRequestsPage;
use App\Filament\Admin\Resources\Customers\Pages\ViewCustomer;
use App\Models\Device;
use App\Models\Plan;
use App\Models\UpgradeRequest;
use App\Models\Workspace;
use App\Services\Accounts\WebProof;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\SettingsRepository;
use App\Services\Storage\StorageAlertSettings;
use App\Services\Usage\CompanyBalances;
use App\Services\Usage\CostAlerts;
use App\Services\Usage\UsageBreakdown;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The rest of what the admin panel asks "Confirm it's you" for (AdminProofTest has the first part): the prices and the
| budget alert on Server usage, an upgrade request declined or its receipt asked for again, one device of a customer
| revoked, the storage alerts, and Settings but for its wording. Without the code nothing is saved, noted or sent, also
| when the request goes straight to the page; once given, no page asks this browser again for 10 minutes.
*/

beforeEach(function () {
    Mail::fake();
    Filament::setCurrentPanel('admin');
    $this->actingAs(Fx::superAdmin(), 'web');
});

/** The admin's current authenticator code (it works once), or one that is wrong. */
function confirmCode(bool $right = true): string
{
    $code = app(Google2FA::class)->getCurrentOtp(Fx::STAFF_TOTP_SECRET);

    return $right ? $code : ($code === '000000' ? '111111' : '000000');
}

/**
 * Every row the changes here write: settings, requests, devices and their sign-ins, the activity log and the notices.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function storedRows(): array
{
    $rows = [];
    foreach (['settings', 'upgrade_requests', 'devices', 'personal_access_tokens', 'audit_events', 'notifications'] as $table) {
        $rows[$table] = DB::table($table)->get()->map(fn (object $row): array => (array) $row)->all();
    }

    return $rows;
}

/** Nothing was saved, noted or sent since [$rows] were read, and no code counts as given. */
function expectNothingChanged(array $rows): void
{
    expect(storedRows())->toBe($rows)->and(WebProof::fresh())->toBeFalse();
    Mail::assertNothingOutgoing();
}

// The changes made in a window of their own, by the window's name.
dataset('changes made in a window', ['prices', 'budgetAlert', 'moneyLeft', 'decline', 'askReceipt', 'revokeDevice']);

/**
 * One of these changes, for a new customer: its page, what the window is about, what staff type in it, and what is
 * stored once it is made. [$again]: another one, with other numbers.
 *
 * @return array{name: string, page: list<mixed>, arguments: array<string, string>, row: UpgradeRequest|null, typed: array<string, mixed>, now: Closure(): mixed, after: mixed}
 */
function windowChange(string $name, bool $again = false): array
{
    $customer = Fx::user();
    $device = Fx::device($customer);
    Fx::token($device);
    Workspace::query()->whereKey($customer->current_workspace_id)->update(['plan_id' => Plan::free()->id]);
    $request = app(UpgradeRequests::class)->create($customer, (int) $customer->current_workspace_id, 'pro', null);
    $prices = [];
    foreach (array_keys(UsageBreakdown::PROVIDERS) as $provider) {
        foreach (array_keys(UsageBreakdown::UNITS) as $unit) {
            $prices["{$provider}__{$unit}"] = 1;
        }
    }
    Mail::fake(); // what the request itself sent does not count

    return ['name' => $name, 'arguments' => [], 'row' => null, ...match ($name) {
        'prices' => ['page' => [ServerUsage::class], 'typed' => [...$prices, 'groq__final_hour' => $again ? 0.2 : 0.1],
            'now' => fn (): mixed => app(UsageBreakdown::class)->prices()['groq']['final_hour'], 'after' => $again ? 0.2 : 0.1],
        'budgetAlert' => ['page' => [ServerUsage::class], 'typed' => ['usd' => $again ? 300 : 200],
            'now' => fn (): mixed => app(CostAlerts::class)->budget(), 'after' => $again ? 300.0 : 200.0],
        'moneyLeft' => ['page' => [ServerUsage::class], 'typed' => ['company' => 'assemblyai', 'usd' => $again ? 300 : 200],
            'now' => fn (): mixed => app(CompanyBalances::class)->left('assemblyai')['read'] ?? null, 'after' => $again ? 300.0 : 200.0],
        'decline' => ['page' => [UpgradeRequestsPage::class], 'row' => $request, 'typed' => ['reply' => 'We found no payment for this code.'],
            'now' => fn (): mixed => $request->fresh()->status, 'after' => UpgradeRequest::DECLINED],
        'askReceipt' => ['page' => [UpgradeRequestsPage::class], 'row' => $request, 'typed' => ['note' => 'Please add the full receipt.'],
            'now' => fn (): mixed => $request->fresh()->proof_request_note, 'after' => 'Please add the full receipt.'],
        'revokeDevice' => ['page' => [ViewCustomer::class, ['record' => $customer->id]], 'arguments' => ['device' => $device->id], 'typed' => [],
            'now' => fn (): mixed => Device::query()->withoutGlobalScopes()->find($device->id)->status(), 'after' => Device::REVOKED],
    }];
}

/** One request as a browser sends it: [$typed] in the page's fields, then [$method]. */
function sendToPage(Testable $page, string $method, array $typed = []): Testable
{
    return $page->update([['method' => $method, 'params' => [], 'path' => '']], $typed);
}

/** Makes [$change] as staff do: its page opened, its window filled in and sent. */
function changeInWindow(array $change, array $proof = []): Testable
{
    $action = TestAction::make($change['name'])->arguments($change['arguments']);

    return Livewire::test(...$change['page'])
        ->callAction($change['row'] === null ? $action : $action->table($change['row']), [...$change['typed'], ...$proof]);
}

it('asks for the code before the change is made, then not again for 10 minutes', function (string $name) {
    $change = windowChange($name);
    $rows = storedRows();

    // No code, then a wrong one.
    foreach ([[], ['proof' => confirmCode(right: false)]] as $proof) {
        $page = changeInWindow($change, $proof);
        expectNothingChanged($rows);
        $page->assertHasActionErrors(['proof']);
    }

    changeInWindow($change, ['proof' => confirmCode()])->assertHasNoActionErrors();
    expect($change['now']())->toBe($change['after']);

    // The next one within the 10 minutes needs no code; after them it asks again.
    $next = windowChange($name, again: true);
    changeInWindow($next)->assertHasNoActionErrors();
    expect($next['now']())->toBe($next['after']);
    $this->travel(11)->minutes();
    $late = windowChange($name);
    $rows = storedRows();
    $page = changeInWindow($late);
    expectNothingChanged($rows);
    $page->assertHasActionErrors(['proof' => 'required']);
})->with('changes made in a window');

it('refuses the change sent straight to the page, without its window', function (string $name) {
    $change = windowChange($name);
    $rows = storedRows();
    $context = $change['row'] === null ? [] : ['table' => true, 'recordKey' => (string) $change['row']->id];
    $window = fn (array $data): array => [['name' => $name, 'arguments' => $change['arguments'], 'context' => $context, 'data' => $data]];

    // What a browser can send by itself: the window's state written by hand, with what staff would type and then with
    // something that is no code in the code's place, or the window opened by its name and sent as it is.
    foreach ([$window($change['typed']), $window([...$change['typed'], 'proof' => true]), null] as $state) {
        $page = Livewire::test(...$change['page']);
        $page = ($state === null ? $page->call('mountAction', $name, $change['arguments'], $context) : $page->set('mountedActions', $state))->call('callMountedAction');
        expectNothingChanged($rows);
        $page->assertHasErrors(['mountedActions.0.data.proof']);
    }
})->with('changes made in a window');

it('asks for the code before the storage alerts are saved, also when they are sent straight to the page', function () {
    $rows = storedRows();
    foreach ([[], ['data.proof' => confirmCode(right: false)], ['data.proof' => true]] as $proof) {
        $page = Livewire::test(StorageAlertsSettings::class)->assertSee('Code from your authenticator app');
        sendToPage($page, 'save', ['data.percent_notice' => 40, ...$proof]);
        expectNothingChanged($rows);
        $page->assertHasErrors(['data.proof']);
    }

    Livewire::test(StorageAlertsSettings::class)->fillForm(['percent_notice' => 40, 'proof' => confirmCode()])->call('save')->assertHasNoErrors();
    expect(app(StorageAlertSettings::class)->percents()['notice'])->toBe(40);

    // For the next 10 minutes the field is gone and a save needs no code.
    Livewire::test(StorageAlertsSettings::class)->assertDontSee('Code from your authenticator app')
        ->fillForm(['percent_notice' => 50])->call('save')->assertHasNoErrors();
    expect(app(StorageAlertSettings::class)->percents()['notice'])->toBe(50);
});

it('asks for the code before Settings changes what is decided for everyone', function (string $field, mixed $typed) {
    if ($field === 'assemblyai_region') {
        app(SettingsRepository::class)->set('assemblyai.region', 'us'); // back to Europe; away from it there is a question too (DataRegionTest)
    }
    $stored = fn (): mixed => Settings::formState(app(SettingsRepository::class)->all())[$field];
    expect($stored())->not->toEqual($typed);
    $rows = storedRows();

    $page = sendToPage(Livewire::test(Settings::class), 'save', ["data.{$field}" => $typed])->assertActionMounted('confirmItsYou');
    expectNothingChanged($rows);

    // With the code given in the last 10 minutes the same save goes through.
    WebProof::remember();
    sendToPage($page, 'save')->assertHasNoErrors();
    expect($stored())->toEqual($typed);
})->with([
    'the order of the engines' => ['route_ur_1', 'elevenlabs'],
    'the engine of the transcripts' => ['provider_final_transcript', 'groq'],
    'where Whisper is, and so where recordings go' => ['whisper_base_url', 'https://whisper.example.com'],
    'where ElevenLabs is' => ['elevenlabs_base_url', 'https://api.eu.elevenlabs.io'],
    'where Azure is' => ['azure_endpoint', 'https://speech.cognitiveservices.azure.com'],
    'the region of AssemblyAI' => ['assemblyai_region', 'eu'],
    'the relay' => ['relay_url', 'relay.example.com'],
    'the connection of Call Assistant' => ['assist_connection', 'shared'],
    'how long recordings are kept' => ['retention_days', 1],
    'how long Trash keeps them' => ['trash_keep_hours', 1],
    'real deletion' => ['retention_dry_run', false],
    'the console for members' => ['console_members', false],
    'the pins the apps trust' => ['app_pins', ['sha256/'.base64_encode(str_repeat('a', 32))]],
    'when a month starts' => ['display_timezone', 'Asia/Karachi'],
    'where support emails go' => ['support_email', 'help@example.test'],
    'the words every transcript is told about' => ['vocabulary_keyterms', ['Karachi']],
    'live captions, turned off' => ['captions_channels', 'off'],
    'screen descriptions, turned off' => ['screens_describe', false],
    'when unusual use is told' => ['abuse_hours_per_day', 168],
]);

it('asks for the code for a number whose field the page hides', function () {
    app(SettingsRepository::class)->set('assemblyai.streaming_mode', 'balanced'); // the field shows under Fastest only
    $rows = storedRows();

    sendToPage(Livewire::test(Settings::class), 'save', ['data.assemblyai_fastest_min_silence_ms' => 300])->assertActionMounted('confirmItsYou');
    expectNothingChanged($rows);
});

it('saves Settings after the right code, and not after a wrong one', function () {
    $rows = storedRows();
    $page = Livewire::test(Settings::class)->fillForm(['retention_days' => 45, 'unsure_style' => 'suffix'])->call('save')->assertActionMounted('confirmItsYou');

    $page->fillForm(['proof' => confirmCode(right: false)])->callMountedAction()->assertHasActionErrors(['proof']);
    expectNothingChanged($rows);

    $page->fillForm(['proof' => confirmCode()])->callMountedAction()->assertHasNoActionErrors()->assertActionNotMounted('confirmItsYou')->assertNotified('Settings saved');
    expect(app(SettingsRepository::class)->get('retention_days'))->toBe(45)->and(app(SettingsRepository::class)->get('unsure.style'))->toBe('suffix');
});

it('refuses Settings sent straight to the page with its window written by hand', function () {
    $rows = storedRows();
    $typed = ['data.retention_days' => 1, 'data.whisper_base_url' => 'https://whisper.example.com'];

    // The window with no code, then with something that is none.
    foreach ([[], ['proof' => true]] as $data) {
        $window = ['mountedActions' => [['name' => 'confirmItsYou', 'arguments' => [], 'context' => [], 'data' => $data]]];
        $page = sendToPage(Livewire::test(Settings::class), 'callMountedAction', [...$typed, ...$window]);
        expectNothingChanged($rows);
        $page->assertHasErrors(['mountedActions.0.data.proof']);
    }
});

it('saves the wording in Settings, and a feature turned off, without the code', function (string $field, mixed $typed) {
    sendToPage(Livewire::test(Settings::class), 'save', ["data.{$field}" => $typed])->assertActionNotMounted('confirmItsYou')->assertHasNoErrors();

    expect(Settings::formState(app(SettingsRepository::class)->all())[$field])->toEqual($typed)->and(WebProof::fresh())->toBeFalse();
})->with([
    'the name emails come from' => ['mail_from_name', 'The EchoLedger team'],
    'the bookmark tags' => ['marker_tags', ['Follow up']],
    'how an unsure word looks' => ['unsure_style', 'suffix'],
    'which words look unsure' => ['unsure_threshold', 0.6],
    'the note about unsure words' => ['unsure_note', false],
    'a feature turned off' => ['ai_off', ['dictation']],
]);

it('asks for no code when Settings is saved as it was', function (array $stored) {
    app(SettingsRepository::class)->setMany($stored);

    Livewire::test(Settings::class)->call('save')->assertActionNotMounted('confirmItsYou')->assertHasNoErrors()->assertNotified('Settings saved');
})->with([
    'on a new server' => [[]],
    'with values an older version wrote' => [['assemblyai.streaming_model' => 'universal-streaming-multilingual', 'views.monthly_usd' => 15, 'budget.monthly_usd' => 50,
        'elevenlabs.base_url' => 'https://api.elevenlabs.io/', 'support.email' => 'Help@Example.test', 'routing.final' => ['ur' => ['elevenlabs']], 'markers.tags' => []]],
]);

it('takes one code for all of them for 10 minutes', function () {
    $settings = app(SettingsRepository::class);
    Livewire::test(Settings::class)->set('data.route_ur_1', 'elevenlabs')->call('save')
        ->fillForm(['proof' => confirmCode()])->callMountedAction()->assertHasNoActionErrors();
    expect($settings->get('routing.final')['ur'][0])->toBe('elevenlabs');

    foreach (['prices', 'budgetAlert', 'moneyLeft', 'decline', 'askReceipt', 'revokeDevice'] as $name) {
        $change = windowChange($name);
        changeInWindow($change)->assertHasNoActionErrors();
        expect($change['now']())->toBe($change['after']);
    }
    Livewire::test(StorageAlertsSettings::class)->fillForm(['percent_notice' => 40])->call('save')->assertHasNoErrors();
    expect(app(StorageAlertSettings::class)->percents()['notice'])->toBe(40);

    // Back to the first order of the engines, still without another code; 11 minutes on, Settings asks again.
    Livewire::test(Settings::class)->set('data.route_ur_1', 'groq')->call('save')->assertActionNotMounted('confirmItsYou')->assertHasNoErrors();
    expect($settings->get('routing.final')['ur'][0])->toBe('groq');
    $this->travel(11)->minutes();
    Livewire::test(Settings::class)->set('data.route_ur_1', 'elevenlabs')->call('save')->assertActionMounted('confirmItsYou');
    expect($settings->get('routing.final')['ur'][0])->toBe('groq');
});
