<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\ServerUsage;
use App\Filament\Admin\Pages\Settings;
use App\Filament\Admin\Resources\Customers\Pages\ListCustomers;
use App\Models\AuditEvent;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\Accounts\WebProof;
use App\Services\AuditLog;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The files staff can take out of the admin panel. One with people's names and addresses in it is asked for with
| "Confirm it's you" (AdminChangesProofTest has the changes), and every file leaves a line in the activity log: who took
| which file and when, never what stood in it.
*/

beforeEach(function () {
    $this->travelTo(now()->startOfMonth()->addDays(9)->setTime(12, 0));
    Filament::setCurrentPanel('admin');
    $this->staff = Fx::superAdmin();
    $this->actingAs($this->staff, 'web');
    $this->ana = Fx::user(['name' => 'Ana', 'email' => 'ana@example.test']);
    UsageLedgerEntry::query()->withoutGlobalScopes()->create(['workspace_id' => $this->ana->current_workspace_id, 'user_id' => $this->ana->id,
        'source' => UsageLedgerEntry::SOURCE_SERVER, 'report_id' => (string) Str::ulid(), 'use_case' => 'final_transcript', 'provider' => 'groq', 'channels' => 1,
        'duration_ms' => 60000, 'billed_ms' => 60000, 'unit_price_usd' => 0, 'cost_usd' => 0, 'billable' => true, 'occurred_at' => now()->subDay()]);
});

/** The page with [$file]'s button, with Ana chosen where the button is about the chosen ones. */
function downloadPage(string $file): Testable
{
    return $file === 'usage' ? Livewire::test(ServerUsage::class)->set('filters.preset', 'last_30') : Livewire::test(ListCustomers::class);
}

/** Staff press [$file]'s button, and fill in its window when there is one. */
function takeFile(string $file, array $proof = []): Testable
{
    return match ($file) {
        'customers' => downloadPage($file)->callAction(TestAction::make('csv')->table(), $proof),
        'chosen' => downloadPage($file)->selectTableRecords([test()->ana->id])->callAction(TestAction::make('csvSelected')->table()->bulk(), $proof),
        'usage' => downloadPage($file)->callAction('exportCsv', $proof),
    };
}

/** The staff member's authenticator code now, or one that is wrong. */
function downloadCode(bool $right = true): string
{
    $code = app(Google2FA::class)->getCurrentOtp(Fx::STAFF_TOTP_SECRET);

    return $right ? $code : ($code === '000000' ? '111111' : '000000');
}

/** What stands in the file the page sent. */
function fileText(Testable $page): string
{
    return base64_decode((string) data_get($page->effects, 'download.content'), true) ?: '';
}

/** @return list<string> the lines of the activity log about files */
function downloadLines(): array
{
    return AuditEvent::query()->where('event', 'staff_download')->orderBy('id')->pluck('summary')->all();
}

dataset('files with people in them', ['customers', 'chosen', 'usage']);

it('asks for the code before a file with people\'s addresses, then not again for 10 minutes', function (string $file) {
    foreach ([[], ['proof' => downloadCode(right: false)]] as $proof) {
        takeFile($file, $proof)->assertNoFileDownloaded()->assertHasErrors(['mountedActions.0.data.proof']);
        expect(WebProof::fresh())->toBeFalse()->and(downloadLines())->toBe([]);
    }

    $page = takeFile($file, ['proof' => downloadCode()])->assertHasNoErrors()->assertFileDownloaded();
    expect(fileText($page))->toContain('ana@example.test')->and(downloadLines())->toHaveCount(1);

    // Within the 10 minutes the button gives the file at once, with a line of its own; after them it asks again.
    takeFile($file)->assertHasNoErrors()->assertFileDownloaded();
    expect(downloadLines())->toHaveCount(2);
    $this->travel(11)->minutes();
    takeFile($file)->assertNoFileDownloaded()->assertHasErrors(['mountedActions.0.data.proof']);
    expect(downloadLines())->toHaveCount(2);
})->with('files with people in them');

it('gives no such file to a request sent straight to the page', function (string $file) {
    [$name, $context] = ['customers' => ['csv', ['table' => true]], 'chosen' => ['csvSelected', ['table' => true, 'bulk' => true]], 'usage' => ['exportCsv', []]][$file];
    $window = fn (array $data): array => [['name' => $name, 'arguments' => [], 'context' => $context, 'data' => $data]];

    foreach ([$window([]), $window(['proof' => true]), $window(['proof' => ['x']]), null] as $written) {
        $page = downloadPage($file);
        $page = $file === 'chosen' ? $page->selectTableRecords([$this->ana->id]) : $page;
        $page = ($written === null ? $page->call('mountAction', $name, [], $context) : $page->set('mountedActions', $written))->call('callMountedAction');
        $page->assertNoFileDownloaded();
        expect(WebProof::fresh())->toBeFalse()->and(downloadLines())->toBe([]);
    }
})->with('files with people in them');

it('notes which file was taken and by whom, and nothing that stood in it', function () {
    WebProof::remember();
    takeFile('customers');
    takeFile('chosen');
    takeFile('usage');
    Livewire::test(Settings::class)->callAction('exportSettings')->assertFileDownloaded();

    $days = now()->subDays(29)->toDateString().' to '.now()->toDateString();
    expect(downloadLines())->toBe(['Customer list: '.User::query()->count().' people', 'Customer list: 1 person', "Server usage: {$days}", 'Settings']);
    foreach (AuditEvent::query()->where('event', 'staff_download')->get() as $line) {
        expect($line->user_id)->toBe($this->staff->id)->and((string) json_encode($line->getAttributes()))->not->toContain('ana@example.test')->not->toContain('Ana');
    }
    expect(AuditLog::label('staff_download'))->toBe('File downloaded by staff')
        ->and(__(AuditLog::label('staff_download'), locale: 'ur'))->toMatch('/\p{Arabic}/u');
});
