<?php

declare(strict_types=1);

use App\Models\ClientMemoryItem;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\CredentialVault;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/../Api/Support/client_workspace_helpers.php';

/*
 * The migration that lets a line of a project's memory know that a person changed it. Of the lines that are there it takes
 * those for changed that were saved again after they were made and are not pinned; it changes nothing else of a row.
 */
beforeEach(function (): void {
    $this->migration = require database_path('migrations/2027_03_31_000001_a_memory_line_knows_that_a_person_changed_it.php');
    $this->device = Fx::device();
    $this->project = Fx::client($this->device->user);
    /** Lines as the server of before wrote them: [words, seconds from its making to the last time it was saved, more]. */
    $this->lines = function (array ...$lines): array {
        $made = Carbon::parse('2026-12-20 10:00:00');
        $rows = array_map(fn (array $line): array => ['id' => strtolower((string) Str::ulid()), 'workspace_id' => $this->project->workspace_id, 'client_id' => $this->project->id,
            'kind' => 'decision', 'text' => $line[0], 'happened_on' => '2026-12-20', 'pinned' => false, 'source_type' => 'user', 'source_id' => null, 'at_ms' => null,
            'created_at' => $made->toDateTimeString(), 'updated_at' => $made->copy()->addSeconds($line[1])->toDateTimeString(), ...$line[2] ?? []], $lines);
        foreach (array_chunk($rows, 200) as $some) {
            DB::table('client_memory_items')->insert($some);
        }

        return array_combine(array_column($rows, 'text'), array_column($rows, 'id'));
    };
    $this->rows = fn (): array => DB::table('client_memory_items')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
});

it('marks the lines that a person touched and did not pin, and takes only its two columns away again', function (): void {
    $columns = Schema::getColumnListing('client_memory_items');
    $this->migration->down();
    expect(array_values(array_diff($columns, Schema::getColumnListing('client_memory_items'))))->toBe(['edited_at', 'first_words_hash']);

    ($this->lines)(['As the notes wrote it', 0], ['Changed a day later', 86_400], ['Changed a second later', 1, ['source_type' => 'call', 'source_id' => (string) Str::ulid()]], ['Pinned', 60, ['pinned' => true]]);
    $before = ($this->rows)();

    $this->migration->up();
    expect(array_column(($this->rows)(), 'edited_at', 'text'))->toBe(['As the notes wrote it' => null, 'Changed a day later' => '2026-12-21 10:00:00', 'Changed a second later' => '2026-12-20 10:00:01', 'Pinned' => null])
        ->and(array_map(fn (array $row): array => array_diff_key($row, ['edited_at' => 0, 'first_words_hash' => 0]), ($this->rows)()))->toBe($before);

    $this->migration->down();
    expect(($this->rows)())->toBe($before);
    $this->migration->up();
});

it('marks them all where there are many', function (): void {
    $this->migration->down();
    ($this->lines)(...array_map(fn (int $n): array => ["Line {$n}", $n % 4 === 0 ? 0 : 60], range(1, 1_400)));

    $this->migration->up();

    expect(DB::table('client_memory_items')->whereNotNull('edited_at')->count())->toBe(1_050)
        ->and(DB::table('client_memory_items')->whereNull('edited_at')->whereColumn('updated_at', '>', 'created_at')->count())->toBe(0);
});

it('leaves a line that was changed before in the memory when the notes of its call are written again', function (): void {
    Queue::fake();
    Storage::fake('recordings');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $ai = fakeClientAi();
    $call = clientCall($this, $this->project);
    $this->migration->down();
    $of = ['source_type' => 'call', 'source_id' => $call->id];
    // The fixed notes say "Added: Dark mode" and "Hosting plan" at 1:01 and "Launch on November 15" at 2:05.
    $lines = ($this->lines)(['Launch on December 1', 86_400, [...$of, 'at_ms' => 125_000]], ['Added: A dark mode', 0, [...$of, 'kind' => 'change', 'at_ms' => 61_000]], ['Hosting plan (verify)', 60, [...$of, 'kind' => 'question', 'pinned' => true, 'at_ms' => 61_000]]);
    $this->migration->up();

    app(ClientWorkspace::class)->makeNotes($call);

    $now = ClientMemoryItem::query()->withoutGlobalScopes()->orderBy('id')->pluck('text', 'id')->all();
    expect($ai->calls)->not->toBe([])
        ->and(array_values($now))->toBe(['Launch on December 1', 'Hosting plan (verify)', 'Launch on November 15', 'Added: Dark mode'])
        ->and(array_slice(array_keys($now), 0, 2))->toBe([$lines['Launch on December 1'], $lines['Hosting plan (verify)']]);
});
