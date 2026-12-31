<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Filament\Pages\LiveAssist\AssistReportPage;
use App\Models\AssistPrep;
use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Models\Client;
use App\Models\ClientMemoryItem;
use App\Models\Device;
use App\Services\Assist\AssistRecords;
use App\Services\Assist\AssistReport;
use App\Services\CredentialVault;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';
require_once __DIR__.'/Support/prep_helpers.php';
require_once __DIR__.'/../Api/Support/client_workspace_helpers.php';

uses(ApiClient::class);

/*
 * What a report proposes ("Action items": what the person should do next) stays in the report. A project's memory holds
 * what was agreed, so a report writes nothing into it.
 */

beforeEach(function () {
    assistRelaySetUp();
    Storage::fake('recordings');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->device = assistPerson('business');
    $this->project = Fx::client($this->device->user, 'Acme');
});

/** An ended live call from a prep of [$project]'s in which nobody speaks of a start date; [$recorded]: with a recording. */
function ideaCall(Device $device, Client $project, bool $recorded = true): AssistSession
{
    $prep = AssistPrep::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'client_id' => $project->id,
        'meeting_type' => 'existing_client', 'title' => 'Acme check-in', 'hint_level' => 'outline', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'done']);
    $session = AssistSession::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
        'assist_prep_id' => $prep->id, 'capture_session_id' => $recorded ? Fx::session($device->user, $device, ['status' => SessionStatus::Completed])->id : null,
        'mode' => 'fast', 'plan' => 'business', 'practice' => false, 'platform' => 'desktop', 'status' => 'ended', 'started_at' => now()->subMinutes(5), 'ended_at' => now()]);
    foreach ([['other', 'Can you ship by Friday?'], ['me', 'Yes, Friday works.'], ['other', 'Great.']] as $i => [$channel, $text]) {
        AssistTurn::query()->create(['assist_session_id' => $session->id, 'client_ref' => "t{$i}", 'channel' => $channel, 'start_ms' => $i * 3000, 'end_ms' => $i * 3000 + 2000, 'text' => $text]);
    }

    return $session->fresh();
}

/** The project's memory: a decision a person wrote, and a newer line that comes from a report, [$pinned] or not. */
function memoryWithAReportsLine(Device $device, Client $project, AssistSession $session, bool $pinned = false): ClientMemoryItem
{
    $line = ['workspace_id' => $device->workspace_id, 'client_id' => $project->id, 'kind' => 'decision'];
    ClientMemoryItem::query()->withoutGlobalScopes()->create([...$line, 'text' => 'The launch is on 5 March', 'happened_on' => '2026-11-03', 'source_type' => 'user']);

    return ClientMemoryItem::query()->withoutGlobalScopes()->create([...$line, 'text' => 'My action: Ask about the start date', 'happened_on' => '2026-11-04', 'pinned' => $pinned,
        'source_type' => $session->capture_session_id !== null ? 'call' : 'user', 'source_id' => $session->capture_session_id, 'assist_session_id' => $session->id]);
}

describe('a new report', function () {
    it('makes no decision of an idea that nobody said in the call', function (bool $recorded) {
        fakeAssistReportAi(); // its action items: "Send the portfolio by Friday", "Ask about the start date"
        $report = app(AssistReport::class)->make(ideaCall($this->device, $this->project, $recorded), null);

        expect(ClientMemoryItem::query()->withoutGlobalScopes()->where('kind', 'decision')->pluck('text')->all())->toBe([])
            ->and(ClientMemoryItem::query()->withoutGlobalScopes()->count())->toBe(0)
            // The report still has its own list, and the field the apps know.
            ->and($report['action_items'])->toBe(['Send the portfolio by Friday', 'Ask about the start date'])
            ->and($report)->toHaveKey('memory_added', 0);
    })->with(['with a recording' => [true], 'without one' => [false]]);

    it('leaves every line that is in the memory as it is, also when it is made again', function () {
        fakeAssistReportAi();
        $session = ideaCall($this->device, $this->project);
        memoryWithAReportsLine($this->device, $this->project, $session);
        $lines = fn (): array => ClientMemoryItem::query()->withoutGlobalScopes()->orderBy('id')->get()->toArray();
        $before = $lines();

        $first = app(AssistReport::class)->make($session, null);
        $again = app(AssistReport::class)->make($session->fresh(), $first);

        expect($before)->toHaveCount(2)->and($lines())->toBe($before)->and($again['memory_added'])->toBe(0);
    });

    it('shows its action items on its page, and never says that they are in the project\'s memory', function (int $added, string $language) {
        fakeAssistReportAi();
        $session = ideaCall($this->device, $this->project);
        // A stored report may say that it added lines.
        $session->forceFill(['report' => [...app(AssistReport::class)->make($session, null), 'memory_added' => $added], 'report_status' => 'ready'])->save();
        Filament::setCurrentPanel('app');
        $this->actingAs($this->device->user->fresh(), 'web');
        app()->setLocale($language);

        $html = Livewire::test(AssistReportPage::class, ['session' => $session->id])->html();

        expect($html)->toContain('Ask about the start date')->not->toContain('Added to the project')->not->toContain('یادداشت میں شامل');
        expect(AssistRecords::markdown($session->fresh()->report, 'UTC'))->toContain('Ask about the start date')->not->toContain('memory');
    })->with([[0, 'en'], [2, 'en'], [2, 'ur']]);
});
