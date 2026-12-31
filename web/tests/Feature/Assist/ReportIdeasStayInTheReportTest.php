<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Filament\Pages\LiveAssist\AssistReportPage;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Models\AssistPrep;
use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Models\Client;
use App\Models\ClientMemoryItem;
use App\Models\Device;
use App\Services\Assist\AssistRecords;
use App\Services\Assist\AssistReport;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Connector\ConnectorLibrary;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Projects\ProjectOverview;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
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
 * what was agreed, so a report writes nothing into it, and a line there that comes from a report is handed on nowhere: not to
 * the apps, the live help, Get ready, Ask, a connected app, Copy for AI, nor the project's page. It is not deleted.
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

describe('a line that comes from a report', function () {
    beforeEach(function () {
        $this->session = ideaCall($this->device, $this->project);
    });

    it('is not in what the apps and their live help read', function (bool $pinned) {
        memoryWithAReportsLine($this->device, $this->project, $this->session, $pinned);
        $memory = $this->api(Fx::token($this->device))->getJson("/api/clients/{$this->project->id}/workspace")->assertOk()->json('data.memory');

        expect(array_column($memory, 'text'))->toBe(['The launch is on 5 March'])
            // Each line keeps its shape.
            ->and(array_keys($memory[0]))->toBe(['id', 'kind', 'text', 'happened_on', 'pinned', 'source']);
    })->with(['as it was' => [false], 'pinned' => [true]]);

    it('takes no place of a decision in the project\'s overview', function () {
        memoryWithAReportsLine($this->device, $this->project, $this->session, pinned: true);
        Queue::fake();
        $decisions = $this->api(Fx::token($this->device))->getJson("/api/clients/{$this->project->id}/overview")->assertOk()->json('data.summary.decisions');

        expect(array_column($decisions, 'text'))->toBe(['The launch is on 5 March'])
            ->and(array_keys($decisions[0]))->toBe(['id', 'text', 'happened_on', 'source'])
            ->and(array_column(app(ProjectOverview::class)->payload($this->project->fresh(), false)['summary']['decisions'], 'text'))->toBe(['The launch is on 5 March']);
    });

    it('is not in what Ask reads', function () {
        memoryWithAReportsLine($this->device, $this->project, $this->session, pinned: true);
        $ai = fakeClientAi();
        app(ClientWorkspace::class)->ask($this->project->fresh(), 'When do we start?', 'en');

        expect(collect($ai->calls)->firstWhere(0, 'ask')[1]['memory'])->toBe(['- Decision (2026-11-03): The launch is on 5 March']);
    });

    it('is not in Copy for AI', function () {
        memoryWithAReportsLine($this->device, $this->project, $this->session, pinned: true);
        $text = $this->api(Fx::token($this->device))->getJson("/api/clients/{$this->project->id}/bundle")->assertOk()->json('data.text');

        expect($text)->toContain("## Memory\n- Decision (2026-11-03): The launch is on 5 March")->not->toContain('start date')
            ->and(app(ClientWorkspace::class)->bundle($this->project->fresh()))->toBe($text);

        // With nothing else in the memory there is no such part at all.
        ClientMemoryItem::query()->withoutGlobalScopes()->whereNull('assist_session_id')->delete();
        expect(app(ClientWorkspace::class)->bundle($this->project->fresh()))->not->toContain('## Memory');
    });

    it('is not in what Get ready reads for the next call', function () {
        memoryWithAReportsLine($this->device, $this->project, $this->session, pinned: true);
        $ai = fakePrepAi();
        $api = $this->api(Fx::token($this->device));
        $id = $api->postJson('/api/assist/preps', ['meeting_type' => 'existing_client', 'my_name' => 'Hassam', 'project_id' => $this->project->id])->assertCreated()->json('id');
        $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'my_work', 'text' => 'Login, product list and payments done.'])->assertCreated();
        $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202);

        $read = (string) json_encode(collect($ai->calls)->firstWhere('call', 'build')['input'], JSON_UNESCAPED_UNICODE);
        expect($read)->toContain('The launch is on 5 March')->not->toContain('start date');
    });

    it('is not in what a connected app reads', function () {
        memoryWithAReportsLine($this->device, $this->project, $this->session, pinned: true);
        $this->actingAs($this->device->user->fresh(), 'web');
        $text = app(ConnectorLibrary::class)->brief($this->device->user->fresh(), $this->device->workspace_id, $this->project->id);

        expect($text)->toContain("Memory\n- Decision (2026-11-03): The launch is on 5 March")->not->toContain('start date');
    });

    it('is not on the project\'s page', function (bool $newLook, string $tab) {
        memoryWithAReportsLine($this->device, $this->project, $this->session, pinned: true);
        Filament::setCurrentPanel('app');
        foreach ($newLook ? [...InterfaceFlags::UI_V2, InterfaceFlags::PROJECTS_V2] : [] as $flag) {
            app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
        }
        $this->actingAs($this->device->user->fresh(), 'web');
        $html = Livewire::test(ViewClient::class, ['record' => $this->project->id])->set('tab', $tab)->html();

        expect($html)->toContain('The launch is on 5 March')->not->toContain('Ask about the start date');
    })->with(['Overview' => [false, 'overview'], 'Overview, new look' => [true, 'overview'], 'Memory, new look' => [true, 'memory']]);

    it('is in the person\'s own copy of their data, as a proposal', function () {
        memoryWithAReportsLine($this->device, $this->project, $this->session, pinned: true);
        $api = $this->api(Fx::token($this->device));
        $id = $api->postJson('/api/account/export')->assertStatus(202)->json('id');
        $url = (string) $this->api(Fx::token($this->device))->getJson("/api/account/export/{$id}")->assertJsonPath('status', 'ready')->json('url');
        app('auth')->forgetGuards();
        $path = tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($path, $this->get($url)->assertOk()->streamedContent());
        $zip = new ZipArchive;
        expect($zip->open($path))->toBeTrue();
        $memory = json_decode((string) $zip->getFromName('projects/Acme/memory.json'), true);
        $zip->close();
        @unlink($path);

        expect($memory)->toBe([
            ['kind' => 'decision', 'text' => 'The launch is on 5 March', 'happened_on' => '2026-11-03', 'pinned' => false],
            ['kind' => 'proposal', 'text' => 'My action: Ask about the start date', 'happened_on' => '2026-11-04', 'pinned' => true],
        ]);
    });

    it('is still there, and an app that shows it can change and remove it', function () {
        $idea = memoryWithAReportsLine($this->device, $this->project, $this->session);
        $api = $this->api(Fx::token($this->device));
        $api->getJson("/api/clients/{$this->project->id}/workspace")->assertOk();
        expect($idea->fresh())->not->toBeNull();

        $api->patchJson("/api/clients/{$this->project->id}/memory/{$idea->id}", ['pinned' => true])->assertOk()->assertJsonPath('data.pinned', true);
        $api->deleteJson("/api/clients/{$this->project->id}/memory/{$idea->id}")->assertNoContent();
        expect($idea->fresh())->toBeNull();
    });
});

it('knows every place that uses a project\'s memory', function () {
    $handedOn = $others = $tables = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
        $name = substr((string) $file, strlen(app_path()) + 1);
        $code = (string) file_get_contents((string) $file);
        preg_match_all('/ClientMemoryItem::(?!class\b)\w+\(\)(?:->withoutGlobalScopes\(\))?->(\w+)\(/', $code, $found);
        foreach ($found[1] as $first) {
            if ($first === 'handedOn') {
                $handedOn[$name] = ($handedOn[$name] ?? 0) + 1;
            } elseif ($first !== 'create') {
                $others[$name] = ($others[$name] ?? 0) + 1;
            }
        }
        if (str_contains($code, 'client_memory_items')) {
            $tables[] = $name;
        }
    }
    ksort($handedOn);
    ksort($others);

    expect($handedOn)->toBe([
        'Filament/Resources/Clients/Pages/ViewClient.php' => 1,
        'Http/Controllers/Api/ClientWorkspaceController.php' => 1,
        'Services/ClientAi/ClientWorkspace.php' => 2, // Ask, and Copy for AI, which Get ready reads too
        'Services/Connector/ConnectorLibrary.php' => 1,
        'Services/Projects/ProjectOverview.php' => 1,
    ])->and($others)->toBe(array_map(count(...), [
        'Filament/Resources/Clients/Pages/ViewClient.php' => ['one line by its id: pin, remove'],
        'Http/Controllers/Api/ClientWorkspaceController.php' => ['one line by its id: change, remove'],
        'Services/Accounts/AccountEraser.php' => ['deletes with the account'],
        'Services/Accounts/AccountExporter.php' => ['the person\'s own copy: a report\'s line says that it is a proposal'],
        'Services/Assist/AssistRecords.php' => ['deletes with the session'],
        'Services/ClientAi/ClientWorkspace.php' => ['deletes: the lines of call notes that are made again'],
    ]), 'A new place that reads the memory uses handedOn(). If it needs the lines of reports too, name it here with the reason.')
        ->and($tables)->toBe(['Models/ClientMemoryItem.php']);
});
