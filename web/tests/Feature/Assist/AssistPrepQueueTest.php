<?php

declare(strict_types=1);

use App\Jobs\BuildAssistPrepJob;
use App\Models\AssistPrep;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/prep_helpers.php';

uses(ApiClient::class);

/*
 * Get ready runs on its own queue (V23-14): never the default one, whose single worker also runs 900 s jobs.
 */

beforeEach(function () {
    assistRelaySetUp();
    Storage::fake('recordings');
});

it('queues Get ready on the assist-prep queue and connection', function () {
    Queue::fake();
    $device = assistPerson('pro');
    $api = $this->api(Fx::token($device));
    $id = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview'])->json('id');
    $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'job', 'text' => 'Sales Executive'])->assertCreated();

    $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202);

    Queue::assertPushedOn('assist-prep', BuildAssistPrepJob::class, fn (BuildAssistPrepJob $job): bool => $job->connection === 'assist-prep' && $job->prepId === $id && $job->accountId === $device->user_id);
    expect((new BuildAssistPrepJob($id, 'build'))->timeout)->toBe(180)->and((new BuildAssistPrepJob($id, 'build'))->tries)->toBe(2);
    // A correction too: it carries what they typed, and goes when their account is erased (WhoseJob).
    AssistPrep::query()->withoutGlobalScopes()->findOrFail($id)->forceFill(['prep_status' => 'ready', 'prep_result' => ['questions' => []]])->save();
    $api->postJson("/api/assist/preps/{$id}/correct", ['text' => 'No, it is with my sister.'])->assertStatus(202);
    Queue::assertPushed(BuildAssistPrepJob::class, fn (BuildAssistPrepJob $job): bool => $job->mode === 'correct' && $job->correction === 'No, it is with my sister.' && $job->accountId === $device->user_id);
});

it('has a worker of its own in the schedule', function () {
    $events = collect(app(Schedule::class)->events())->map(fn ($e): string => (string) $e->command);

    expect($events->first(fn (string $c): bool => str_contains($c, 'queue:work assist-prep --queue=assist-prep')))
        ->toContain('--stop-when-empty')->toContain('--max-time=55')->toContain('--tries=1')->toContain('--timeout=180');
    expect($events->first(fn (string $c): bool => str_contains($c, 'assist:prune-preps')))->not->toBeNull();
});

it('is ready in under two minutes while a 900 s job holds the default queue', function () {
    config(['queue.connections.assist-prep.driver' => 'database', 'queue.connections.assist-prep.table' => 'jobs', 'queue.connections.database.driver' => 'database']);
    $ai = fakePrepAi();
    $ai->buildSeconds = 5;
    $device = assistPerson('pro');
    $api = $this->api(Fx::token($device));
    $id = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview'])->json('id');
    $api->postJson("/api/assist/preps/{$id}/items", ['section' => 'job', 'text' => 'Sales Executive at Mehran Foods'])->assertCreated();
    // A long job waits on the default queue.
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{"displayName":"LongJob","job":"x","data":[]}', 'attempts' => 0, 'reserved_at' => now()->getTimestamp(), 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]);
    $posted = now();

    $api->postJson("/api/assist/preps/{$id}/prepare", [])->assertStatus(202);
    $this->artisan('queue:work', ['connection' => 'assist-prep', '--queue' => 'assist-prep', '--once' => true, '--stop-when-empty' => true])->assertSuccessful();

    $prep = $api->getJson("/api/assist/preps/{$id}")->json('prep');
    expect($prep['status'])->toBe('ready')
        ->and(now()->parse($prep['built_at'])->diffInSeconds($posted))->toBeLessThan(120);
    expect(DB::table('jobs')->where('queue', 'default')->count())->toBe(1, 'the long job is still there');
});
