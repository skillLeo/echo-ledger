<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Jobs\RefreshClientBriefJob;
use App\Models\Client;
use App\Models\ClientBrief;
use App\Models\ClientFile;
use App\Models\ClientMemoryItem;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Services\Sharing\RequestLinks;
use App\Services\Usage\AiOff;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/Support/client_workspace_helpers.php';

/*
 * A project's Overview (2.0.0-cd, docs/API.md "GET /api/clients/{id}/overview"): the summary read from its brief and
 * memory, its newest items and its counts. A first brief starts only for a token that may write, at most once a day, and
 * never while the project's AI is off; another person's project, a sent one included, is not found.
 */
beforeEach(function () {
    Storage::fake('recordings');
    Queue::fake();
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->asToken($this->token);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->client = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Acme']);
    $this->ai = fakeClientAi();
});

function overviewFile(Client $client, string $name, string $at): ClientFile
{
    Carbon::setTestNow($at);
    $file = ClientFile::query()->create(['workspace_id' => $client->workspace_id, 'user_id' => $client->user_id, 'client_id' => $client->id, 'name' => $name, 'mime' => 'application/pdf', 'size_bytes' => 10, 'status' => 'ready']);
    Carbon::setTestNow();

    return $file;
}

function overviewLine(Client $client, string $kind, string $text, string $on, bool $pinned = false): ClientMemoryItem
{
    return ClientMemoryItem::query()->create(['workspace_id' => $client->workspace_id, 'client_id' => $client->id, 'kind' => $kind, 'text' => $text, 'happened_on' => $on, 'pinned' => $pinned, 'source_type' => 'file', 'source_id' => null, 'at_ms' => null]);
}

it('reads the summary from the brief and memory, with the newest items and the counts, and spends nothing', function () {
    ClientBrief::query()->create(['workspace_id' => $this->client->workspace_id, 'client_id' => $this->client->id, 'sections' => [...ClientBrief::emptySections(), 'goal' => 'An online shop for Acme\'s spare parts'], 'status' => 'ready']);
    overviewLine($this->client, 'question', 'Confirm the hosting plan', '2026-11-01');
    overviewLine($this->client, 'question', 'Which payment gateway?', '2026-11-20');
    overviewLine($this->client, 'question', 'Logo files', '2026-10-01', pinned: true);
    foreach (range(1, 6) as $day) {
        overviewLine($this->client, 'decision', "Decision {$day}", sprintf('2026-11-%02d', $day));
    }
    overviewLine($this->client, 'scope', 'A login page', '2026-11-02');
    $kickoff = $this->makeReadySession($this->device, Fixtures::audio(3000), ['client_id' => $this->client->id, 'status' => 'completed', 'title' => 'Kick-off', 'source_app' => 'zoom', 'started_at' => Carbon::parse('2026-12-01T09:00:00Z')]);
    $this->makeReadySession($this->device, Fixtures::audio(3000), ['client_id' => $this->client->id, 'status' => 'completed', 'title' => 'Old call', 'started_at' => Carbon::parse('2026-10-01T09:00:00Z')]);
    foreach (['scope.pdf' => '2026-12-02T10:00:00Z', 'prices.pdf' => '2026-11-15T10:00:00Z', 'logo.pdf' => '2026-11-10T10:00:00Z', 'brand.pdf' => '2026-11-05T10:00:00Z'] as $name => $at) {
        overviewFile($this->client, $name, $at);
    }
    // In a subfolder: not on this project's Overview.
    $sub = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Phase two', 'parent_id' => $this->client->id]);
    overviewFile($sub, 'later.pdf', '2026-12-09T10:00:00Z');

    $data = $this->getJson("/api/clients/{$this->client->id}/overview")->assertOk()->json('data');

    expect($data['ai'])->toBe('on')
        ->and($data['summary']['status'])->toBe('ready')
        ->and($data['summary']['what_it_is'])->toBe('An online shop for Acme\'s spare parts')
        ->and(array_column($data['summary']['open_items'], 'text'))->toBe(['Logo files', 'Which payment gateway?', 'Confirm the hosting plan'])
        ->and(array_column($data['summary']['decisions'], 'text'))->toBe(['Decision 6', 'Decision 5', 'Decision 4', 'Decision 3', 'Decision 2'])
        ->and($data['summary']['decisions'][0])->toMatchArray(['happened_on' => '2026-11-06', 'source' => ['type' => 'file', 'id' => null, 'at_ms' => null]])
        ->and($data['summary']['open_items'][0])->not->toHaveKey('happened_on')
        ->and($data['recent'])->toHaveCount(5)
        ->and(array_column($data['recent'], 'title'))->toBe(['scope.pdf', 'Kick-off', 'prices.pdf', 'logo.pdf', 'brand.pdf'])
        ->and($data['recent'][1])->toBe(['type' => 'recording', 'id' => $kickoff->id, 'title' => 'Kick-off', 'source_app' => 'zoom', 'at' => '2026-12-01T09:00:00+00:00'])
        ->and($data['recent'][0])->toMatchArray(['type' => 'file', 'at' => '2026-12-02T10:00:00+00:00'])
        ->and($data['stats'])->toBe(['recordings' => 2, 'files' => 4, 'submissions' => 0, 'last_activity_at' => '2026-12-02T10:00:00+00:00']);
    Queue::assertNothingPushed();
    expect(UsageLedgerEntry::query()->count())->toBe(0)->and($this->ai->calls)->toBe([]);
});

it('starts a first brief from a call once a day, for a token that may write, and says it is working', function () {
    clientCall($this, $this->client);

    $this->getJson("/api/clients/{$this->client->id}/overview")->assertOk()
        ->assertJsonPath('data.summary.status', 'working')->assertJsonPath('data.summary.what_it_is', null)->assertJsonPath('data.ai', 'on');
    Queue::assertPushed(RefreshClientBriefJob::class, fn (RefreshClientBriefJob $job): bool => $job->clientId === $this->client->id && $job->force === false);
    expect(ClientBrief::query()->sole()->status)->toBe('working');

    // The brief came back empty (nothing in the call to write from): none, and not started again the same day.
    ClientBrief::query()->sole()->update(['status' => 'ready']);
    $this->getJson("/api/clients/{$this->client->id}/overview")->assertOk()->assertJsonPath('data.summary.status', 'none');
    Queue::assertPushed(RefreshClientBriefJob::class, 1);

    $this->travel(25)->hours();
    $this->getJson("/api/clients/{$this->client->id}/overview")->assertOk()->assertJsonPath('data.summary.status', 'working');
    Queue::assertPushed(RefreshClientBriefJob::class, 2);
});

it('starts one from a file too, and never rewrites a brief a person edited', function () {
    overviewFile($this->client, 'scope.pdf', '2026-12-02T10:00:00Z');
    $this->getJson("/api/clients/{$this->client->id}/overview")->assertOk()->assertJsonPath('data.summary.status', 'working');
    Queue::assertPushed(RefreshClientBriefJob::class, 1);

    $other = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Nova Clinics']);
    clientCall($this, $other);
    ClientBrief::query()->create(['workspace_id' => $other->workspace_id, 'client_id' => $other->id, 'sections' => ClientBrief::emptySections(), 'edited' => true, 'status' => 'ready']);
    $this->getJson("/api/clients/{$other->id}/overview")->assertOk()->assertJsonPath('data.summary.status', 'ready')->assertJsonPath('data.summary.what_it_is', null);
    Queue::assertPushed(RefreshClientBriefJob::class, 1);
});

it('starts nothing with nothing to write from', function () {
    $this->makeReadySession($this->device, Fixtures::audio(3000), ['client_id' => $this->client->id, 'status' => 'completed']);

    $this->getJson("/api/clients/{$this->client->id}/overview")->assertOk()
        ->assertJsonPath('data.summary.status', 'none')->assertJsonPath('data.summary.open_items', [])->assertJsonPath('data.summary.updated_at', null);
    Queue::assertNothingPushed();
    expect(ClientBrief::query()->count())->toBe(0);
});

it('never starts a brief for a token that may only read', function () {
    clientCall($this, $this->client);
    [, $reader] = $this->enroll(User::query()->findOrFail($this->device->user_id), ['library:read']);
    $this->asToken($reader);

    $this->getJson("/api/clients/{$this->client->id}/overview")->assertOk()
        ->assertJsonPath('data.summary.status', 'none')->assertJsonPath('data.ai', 'on')->assertJsonPath('data.stats.recordings', 1);
    Queue::assertNothingPushed();
    expect(ClientBrief::query()->count())->toBe(0)->and(UsageLedgerEntry::query()->count())->toBe(0);

    // Without library:read it is not served at all.
    [, $writer] = $this->enroll(User::query()->findOrFail($this->device->user_id), ['sessions:write']);
    $this->asToken($writer)->getJson("/api/clients/{$this->client->id}/overview")->assertForbidden();
    Queue::assertNothingPushed();
});

it('starts no brief for a viewer who still owns the project, as brief/refresh refuses them', function () {
    $team = Workspace::query()->findOrFail(User::query()->findOrFail($this->device->user_id)->current_workspace_id);
    $person = User::factory()->create();
    app(Workspaces::class)->addMember($team, $person, WorkspaceRole::Member);
    $person->forceFill(['current_workspace_id' => $team->id])->save();
    [$device, $token] = $this->enroll($person);
    $device->forceFill(['workspace_id' => $team->id])->save();
    $project = Client::factory()->create(['workspace_id' => $team->id, 'user_id' => $person->id, 'name' => 'Old project']);
    overviewFile($project, 'a.pdf', '2026-12-20 10:00:00');
    app(Workspaces::class)->setRole($team, $person, WorkspaceRole::Viewer);
    $this->asToken($token);

    $this->postJson("/api/clients/{$project->id}/brief/refresh")->assertForbidden()->assertJsonPath('code', 'not_allowed');
    $this->getJson("/api/clients/{$project->id}/overview")->assertOk()->assertJsonPath('data.summary.status', 'none')
        ->assertJsonPath('data.stats.files', 1);
    Queue::assertNotPushed(RefreshClientBriefJob::class);
    expect(ClientBrief::query()->count())->toBe(0)->and(UsageLedgerEntry::query()->count())->toBe(0);

    // Made a member again, the same Overview starts it.
    app(Workspaces::class)->setRole($team, $person, WorkspaceRole::Member);
    $this->getJson("/api/clients/{$project->id}/overview")->assertOk()->assertJsonPath('data.summary.status', 'working');
    Queue::assertPushed(RefreshClientBriefJob::class, 1);
});

it('shows no summary and starts nothing while the project\'s AI is off', function (Closure $off) {
    clientCall($this, $this->client);
    ClientBrief::query()->create(['workspace_id' => $this->client->workspace_id, 'client_id' => $this->client->id, 'sections' => [...ClientBrief::emptySections(), 'goal' => 'A shop'], 'status' => 'ready']);
    $off($this);

    $this->getJson("/api/clients/{$this->client->id}/overview")->assertOk()
        ->assertJsonPath('data.ai', 'off')->assertJsonPath('data.summary', null)
        ->assertJsonPath('data.recent.0.title', 'Kick-off')->assertJsonPath('data.stats.recordings', 1);

    ClientBrief::query()->delete();
    $this->getJson("/api/clients/{$this->client->id}/overview")->assertOk()->assertJsonPath('data.ai', 'off')->assertJsonPath('data.summary', null);
    Queue::assertNothingPushed();
    expect(ClientBrief::query()->count())->toBe(0)->and($this->ai->calls)->toBe([]);
})->with([
    'AI notes off for the project' => [fn (object $test) => $test->client->update(['ai_notes' => false])],
    'project AI turned off by the admin' => [fn () => app(SettingsRepository::class)->set(AiOff::SETTING, [AiOff::PROJECT_AI])],
    'no AI key' => [fn () => app(CredentialVault::class)->put('anthropic', 'api_key', '')],
    'the month\'s AI budget used up' => [function (object $test): void {
        app(SettingsRepository::class)->set('client_ai.monthly_usd', 0.01);
        UsageLedgerEntry::query()->create(['user_id' => $test->device->user_id, 'workspace_id' => $test->device->workspace_id, 'client_id' => $test->client->id,
            'report_id' => 'x', 'source' => 'server', 'use_case' => 'client_ask', 'provider' => 'claude', 'duration_ms' => 0, 'channels' => 1, 'billed_ms' => 0,
            'unit_price_usd' => 0, 'cost_usd' => 0.02, 'billable' => true, 'occurred_at' => now()]);
    }],
]);

it('lists submissions with their sender\'s name while request messages are on, and counts them in the last activity', function () {
    ['link' => $link] = app(RequestLinks::class)->create($this->client->workspace_id, $this->device->user_id, $this->client, 'Send me your files', null, 20, 100);
    $submission = fn (?string $name, string $at): string => tap((string) Str::ulid(), fn (string $id) => DB::table('request_submissions')->insert([
        'id' => $id, 'request_link_id' => $link->id, 'workspace_id' => $this->client->workspace_id, 'user_id' => $this->device->user_id, 'client_id' => $this->client->id,
        'sender_name' => $name === null ? null : Crypt::encryptString($name), 'created_at' => $at, 'updated_at' => $at]));
    $ahmed = $submission('Ahmed Raza', '2026-12-04 08:00:00');
    $submission(null, '2026-12-03 08:00:00');
    overviewFile($this->client, 'scope.pdf', '2026-12-02T10:00:00Z');
    // Another person's submission filed in this project by mistake is not this project's.
    $mate = User::factory()->create(['name' => 'Sara Khan']);
    DB::table('request_submissions')->insert(['id' => (string) Str::ulid(), 'request_link_id' => $link->id, 'workspace_id' => $this->client->workspace_id, 'user_id' => $mate->id,
        'client_id' => $this->client->id, 'sender_name' => Crypt::encryptString('Not this one'), 'created_at' => '2026-12-09 08:00:00', 'updated_at' => '2026-12-09 08:00:00']);

    // Off: the files only, though the last activity counts the submission received.
    $this->getJson("/api/clients/{$this->client->id}/overview")->assertOk()
        ->assertJsonPath('data.stats.submissions', 0)->assertJsonPath('data.stats.last_activity_at', '2026-12-04T08:00:00+00:00')
        ->assertJsonPath('data.recent', fn (array $recent): bool => array_column($recent, 'type') === ['file']);
    expect(collect($this->getJson('/api/clients')->json('data'))->firstWhere('id', $this->client->id)['last_activity_at'])->toBe('2026-12-04T08:00:00+00:00');

    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, true, 0, [], [], 'everyone');
    $data = $this->getJson("/api/clients/{$this->client->id}/overview")->assertOk()->json('data');
    expect($data['stats']['submissions'])->toBe(2)
        ->and($data['recent'])->toBe([
            ['type' => 'submission', 'id' => $ahmed, 'title' => 'Ahmed Raza', 'at' => '2026-12-04T08:00:00+00:00'],
            ['type' => 'submission', 'id' => $data['recent'][1]['id'], 'title' => 'Submission', 'at' => '2026-12-03T08:00:00+00:00'],
            ['type' => 'file', 'id' => $data['recent'][2]['id'], 'title' => 'scope.pdf', 'at' => '2026-12-02T10:00:00+00:00'],
        ]);
});

it('does not find another person\'s project, in this workspace or another', function () {
    $mate = User::factory()->create(['name' => 'Sara Khan']);
    $mate->update(['current_workspace_id' => $this->device->workspace_id]);
    $theirs = Client::factory()->create(['user_id' => $mate->id, 'workspace_id' => $this->device->workspace_id, 'name' => 'Nova Clinics']);
    $elsewhere = Client::factory()->create(['user_id' => User::factory()->create(['name' => 'Bilal Ahmed'])->id, 'name' => 'Acme']);

    foreach ([$theirs->id, $elsewhere->id, '01ARZ3NDEKTSV4RRFFQ69G5FAV'] as $id) {
        $this->getJson("/api/clients/{$id}/overview")->assertNotFound()->assertJsonPath('code', 'client_not_found');
    }
    Queue::assertNothingPushed();
    expect(ClientBrief::query()->withoutGlobalScopes()->count())->toBe(0);
});
