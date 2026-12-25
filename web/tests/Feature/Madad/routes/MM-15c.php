<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\Device;
use App\Services\CredentialVault;
use App\Services\Madad\Reading\CallReader;
use App\Services\Madad\Reading\FactModel;
use App\Services\Workspaces\CurrentWorkspace;

require_once dirname(__DIR__).'/Support/reading_world.php';

/**
 * A file of [$of] with one old call of half an hour, in which nobody knows whose voice is whose; [$asked]: it waits to be read.
 * Made as that person: somebody else can be signed in by then.
 */
$file = fn (Device $of, bool $asked = false): array => CurrentWorkspace::runAs((int) $of->workspace_id, function () use ($of, $asked): array {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app()->instance(FactModel::class, new ReadCallJobModel);
    $file = Client::factory()->create(['user_id' => $of->user_id, 'workspace_id' => $of->workspace_id]);
    $call = readJobShut(fn (): array => readJobCall(['user' => $of->user()->firstOrFail(), 'client' => $file], [['A', 'OWNERS-SENTENCE is a good one.'], ['B', 'That is what I think too.']],
        ['started_at' => now()->subMonth(), 'ended_at' => now()->subMonth()->addMinutes(30), 'duration_ms' => 1_800_000]));

    if ($asked) {
        readJobDoor(['user' => $of->user()->firstOrFail(), 'client' => $file])->waits(CallReader::source($call['session'], $call['transcript']), reason: 'asked');
    }

    return ['uri' => "/api/madad/projects/{$file->id}/old-calls", 'recording' => $call['session']->id];
}, (int) $of->user_id);
$voice = fn (array $of, string $recording): array => ['uri' => $of['uri'].'/voice', 'body' => ['recording_id' => $recording, 'voice' => null]];
$write = ['method' => 'POST', 'right' => 'sessions:write', 'flag' => 'md_people'];

return [
    'api.madad.projects.old-calls.index' => ['method' => 'GET', 'right' => 'library:read', 'flag' => 'md_people', 'answer' => 200,
        'make' => fn (Device $owner): array => ['uri' => $file($owner)['uri']]],
    'api.madad.projects.old-calls.read' => [...$write, 'answer' => 202,
        'make' => fn (Device $owner): array => ['uri' => $file($owner)['uri'].'/read', 'body' => ['calls' => 1, 'usd' => 0.2]]],
    'api.madad.projects.old-calls.stop' => [...$write, 'answer' => 200,
        'make' => fn (Device $owner): array => ['uri' => $file($owner)['uri'].'/stop', 'body' => []]],
    'api.madad.projects.old-calls.voice' => [...$write, 'answer' => 200,
        'make' => function (Device $owner) use ($file, $voice): array {
            $own = $file($owner, true);

            return $voice($own, $own['recording']);
        },
        'mixes' => function (Device $owner, Device $stranger) use ($file, $voice): array {
            [$own, $other, $theirs] = [$file($owner, true), $file($owner, true), $file($stranger, true)];

            return [$voice($own, $other['recording']), $voice($own, $theirs['recording']), $voice($theirs, $own['recording'])];
        }],
];
