<?php

declare(strict_types=1);

use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Home while the month's minutes are used up: the new Home says so first, with the way to Plan & billing, as the Library
 * does, and not only "120 min of 120 min" in red. The classic Home stays as it was; nothing shows before the limit.
 */

function homeUsedUpPerson(int $usedMs): User
{
    $person = Fx::user();
    $workspace = Workspace::query()->findOrFail($person->current_workspace_id);
    $workspace->plan->forceFill(['monthly_minutes' => 1])->save();
    UsageLedgerEntry::query()->create(['workspace_id' => $workspace->id, 'user_id' => $person->id, 'source' => 'server', 'report_id' => 'home-used-up',
        'use_case' => 'final_transcript', 'provider' => 'assemblyai', 'duration_ms' => $usedMs, 'channels' => 1, 'billed_ms' => $usedMs,
        'unit_price_usd' => 0, 'cost_usd' => 0, 'billable' => true, 'occurred_at' => now()]);

    return $person;
}

function homeUsedUpNewDesign(): void
{
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
}

it('says on the new Home that this month\'s minutes are used up, first, with Plan & billing', function () {
    homeUsedUpNewDesign();
    $this->actingAs(homeUsedUpPerson(120_000), 'web');

    $html = (string) $this->get('/app')->assertOk()->getContent();
    expect($html)->toContain('data-plan-limit="minutes"')->toContain('This month&#039;s minutes are used up')->toContain('Plan &amp; billing');
    expect(strpos($html, 'data-plan-limit="minutes"'))->toBeLessThan((int) strpos($html, 'data-home-recent'));
    // In the header's row, not the widgets' grid: there the notices' side-by-side row squeezed every card into a column.
    expect($html)->toContain('.headerWidgets.App\\Filament\\Resources\\CaptureSessions\\Widgets\\PlanLimitWidget-0"')
        ->not->toContain('.content.App\\Filament\\Resources\\CaptureSessions\\Widgets\\PlanLimitWidget');
});

it('shows no such line on the new Home before the minutes are used up', function () {
    homeUsedUpNewDesign();
    $this->actingAs(homeUsedUpPerson(30_000), 'web');

    expect((string) $this->get('/app')->assertOk()->getContent())->not->toContain('data-plan-limit');
});

it('leaves the classic Home as it was', function () {
    $this->actingAs(homeUsedUpPerson(120_000), 'web');

    expect((string) $this->get('/app')->assertOk()->getContent())->not->toContain('data-plan-limit');
});
