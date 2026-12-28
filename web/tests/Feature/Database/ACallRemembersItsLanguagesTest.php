<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| A running call remembers which languages its app named (App\Services\Madad\LanguageSwitch). The column only comes and goes: the
| calls that are there stay as they are, and nobody has said the languages of those.
*/

it('adds the languages of a call, empty for the calls that are there, and takes only them away again', function (): void {
    $migration = require database_path('migrations/2027_03_29_000001_a_call_remembers_its_languages.php');
    $columns = Schema::getColumnListing('madad_calls');
    $migration->down();
    expect(array_values(array_diff($columns, Schema::getColumnListing('madad_calls'))))->toBe(['langs']);

    $device = Fx::device();
    $call = Fx::session($device->user, $device);
    DB::table('madad_calls')->insert(['capture_session_id' => $call->id, 'workspace_id' => $call->workspace_id, 'user_id' => $device->user_id, 'tickets' => 2, 'held_cents' => 30, 'created_at' => now(), 'updated_at' => now()]);
    $before = (array) DB::table('madad_calls')->sole();

    $migration->up();
    expect((array) DB::table('madad_calls')->sole())->toBe([...$before, 'langs' => null]);
    DB::table('madad_calls')->update(['langs' => json_encode(['me' => 'ur', 'them' => null])]);
    expect(json_decode((string) DB::table('madad_calls')->value('langs'), true))->toBe(['me' => 'ur', 'them' => null]);

    $migration->down();
    expect((array) DB::table('madad_calls')->sole())->toBe($before);
    $migration->up();
});
