<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The migration that keeps when the file of a call was chosen: unknown for every call there is, and gone again without
 * anything else of the row.
 */

it('adds when the file of a call was chosen, unknown for every call there is, and takes only that away again', function (): void {
    $migration = require database_path('migrations/2027_03_17_000002_a_call_remembers_when_its_file_was_chosen.php');
    $columns = Schema::getColumnListing('madad_calls');
    $migration->down();
    expect(array_values(array_diff($columns, Schema::getColumnListing('madad_calls'))))->toBe(['file_chosen_ms']);

    $device = Fx::device();
    $call = Fx::session($device->user, $device);
    DB::table('madad_calls')->insert(['capture_session_id' => $call->id, 'workspace_id' => $call->workspace_id, 'user_id' => $device->user_id, 'file_version' => 3, 'held_cents' => 40, 'created_at' => now(), 'updated_at' => now()]);
    $before = (array) DB::table('madad_calls')->sole();

    $migration->up();
    expect((array) DB::table('madad_calls')->sole())->toBe([...$before, 'file_chosen_ms' => null]);
    DB::table('madad_calls')->update(['file_chosen_ms' => 1_800_000_000_123]); // More than fits into 32 bits.
    expect((int) DB::table('madad_calls')->value('file_chosen_ms'))->toBe(1_800_000_000_123);

    $migration->down();
    expect((array) DB::table('madad_calls')->sole())->toBe($before);
    $migration->up();
});
