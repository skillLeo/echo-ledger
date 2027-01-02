<?php

declare(strict_types=1);

use App\Exceptions\ApiError;
use App\Filament\Pages\LiveAssist\AssistReportPage;
use App\Jobs\MakeAssistReportJob;
use App\Models\AssistSession;
use App\Models\AssistUsage;
use App\Services\Assist\AssistPlans;
use App\Services\Assist\AssistReport;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';
require_once __DIR__.'/Support/long_call_helpers.php';

uses(ApiClient::class);

/*
 * With too little money for a whole long call its report is made from the start and the end, and says so. Money that a
 * running call only holds is not too little: then the report waits, and is made from all of it.
 */

beforeEach(function () {
    assistRelaySetUp();
    Queue::fake();
    Filament::setCurrentPanel('app');
    $this->ai = fakeAssistReportAi();
    $this->device = assistPerson('pro');
    // What its report may cost: 28 cents, 22 without room for a longer answer, 17 from the start and the end alone.
    $this->call = longCallSession($this->device, 'en', 110);
    $this->plans = app(AssistPlans::class);
    $this->left = fn (): int => $this->plans->left($this->device->workspace_id, $this->device->user_id, false)['cents_left'];
    // Another call is on, and its token holds all but [$free] cents of what is left.
    $this->hold = fn (int $free): AssistSession => AssistSession::query()->withoutGlobalScopes()->create(['workspace_id' => $this->device->workspace_id, 'user_id' => $this->device->user_id, 'device_id' => $this->device->id,
        'mode' => 'fast', 'practice' => false, 'platform' => 'desktop', 'transport' => 'relay', 'status' => 'active', 'started_at' => now(), 'last_token_at' => now(), 'claimed_cents' => ($this->left)() - $free, 'claimed_at' => now()]);
    $this->make = function (): array {
        $this->call->refresh()->forceFill(['report_status' => 'queued'])->save();
        (new MakeAssistReportJob($this->call->id))->handle();

        return $this->call->refresh()->report;
    };
});

it('waits for the whole of a long call while the money is only held', function () {
    $on = ($this->hold)(20);
    $report = ($this->make)();
    expect($report['ai'])->toMatchArray(['status' => 'skipped', 'reason' => 'held', 'runs' => 0])->and($report)->not->toHaveKey('not_read')->and($this->ai->inputs)->toBe([])
        // The 20 cents that are free would have paid the start and the end.
        ->and(cache()->get(AssistReport::needs($this->call->id)))->toBe(28);

    $on->forceFill(['status' => 'ended', 'ended_at' => now()])->save();
    $report = ($this->make)();
    expect($report['ai'])->toMatchArray(['status' => 'ready', 'runs' => 1])->and($report)->not->toHaveKey('not_read')->and($this->ai->inputs)->toHaveCount(1)
        ->and(AssistUsage::query()->where('kind', 'report')->count())->toBe(1);
});

it('finds room for the whole of it when the next call begins at once, not for the start and the end alone', function () {
    $on = ($this->hold)(0);
    expect(($this->make)()['ai']['reason'])->toBe('held');
    $on->forceFill(['status' => 'ended', 'ended_at' => now()])->save();
    // The next one begins before the worker has looked: its first token leaves the report what all of the call may cost.
    $token = $this->api(Fx::token($this->device))->postJson('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'fast', 'transports' => ['relay']])->assertCreated()->json('relay.token');
    expect(relayClaims($token)['budget']['cents_left'])->toBe(1500 - 28)->and(($this->left)())->toBe(28);

    $report = ($this->make)();
    expect($report['ai'])->toMatchArray(['status' => 'ready', 'runs' => 1])->and($report)->not->toHaveKey('not_read');
});

it('is made from the start and the end when there really is no more, after the running call is over', function () {
    AssistUsage::query()->create(['assist_session_id' => $this->call->id, 'workspace_id' => $this->device->workspace_id, 'user_id' => $this->device->user_id, 'suggestion_id' => 'spent', 'provider' => 'anthropic',
        'model' => 'claude-haiku-5-5', 'mode' => 'fast', 'kind' => 'answer', 'cost_usd' => 14.80, 'occurred_at' => now()]);
    expect(($this->left)())->toBe(20);
    $on = ($this->hold)(0);
    expect(($this->make)()['ai'])->toMatchArray(['status' => 'skipped', 'reason' => 'held'])->and(cache()->get(AssistReport::needs($this->call->id)))->toBe(17);

    $on->forceFill(['status' => 'ended', 'ended_at' => now()])->save();
    $report = ($this->make)();
    expect($report['ai'])->toMatchArray(['status' => 'ready', 'runs' => 1])->and($report)->toHaveKey('not_read');
});

it('lets the button ask for a long call as long as its start and end can be paid', function (int $left, bool $can) {
    $this->call->forceFill(['report' => ['version' => 1, 'ai' => ['status' => 'skipped', 'reason' => 'budget', 'model' => null, 'runs' => 0]], 'report_status' => 'ready'])->save();
    AssistUsage::query()->create(['assist_session_id' => $this->call->id, 'workspace_id' => $this->device->workspace_id, 'user_id' => $this->device->user_id, 'suggestion_id' => 'spent', 'provider' => 'anthropic',
        'model' => 'claude-haiku-5-5', 'mode' => 'fast', 'kind' => 'answer', 'cost_usd' => (1500 - $left) / 100, 'occurred_at' => now()]);
    try {
        MakeAssistReportJob::again($this->call->fresh());
        $asked = true;
    } catch (ApiError $e) {
        $asked = false;
        expect($e->getMessage())->toBe("This month's Live Assist allowance is used up.");
    }
    expect($asked)->toBe($can);
    if ($can) {
        (new MakeAssistReportJob($this->call->id))->handle();
        expect($this->call->refresh()->report['ai']['status'])->toBe('ready');
    }
})->with(['enough for the start and the end' => [17, true], 'not even that' => [16, false]]);

it('has no button for an answer that was cut: it would be paid again and end the same', function () {
    $ai = ['status' => 'failed', 'reason' => 'unavailable', 'model' => null, 'runs' => 1];
    $this->actingAs($this->device->user->fresh(), 'web');
    foreach ([[$ai, true], [[...$ai, 'cut' => true], false]] as [$said, $button]) {
        $this->call->forceFill(['report' => [...app(AssistReport::class)->make($this->call, null), 'ai' => $said], 'report_status' => 'ready'])->save();
        $page = Livewire::test(AssistReportPage::class, ['session' => $this->call->id]);
        $button ? $page->assertActionVisible('again') : $page->assertActionHidden('again')->assertSee('there was too much in this call for one answer');
    }
});
