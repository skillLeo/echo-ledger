<?php

declare(strict_types=1);

use App\Models\Device;
use App\Models\UnsavedCall;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// GT-17: the table of the calls read without saving. A column that could hold a name or a word of a call must not slip
// in later, so the whole list of columns is fixed here.
it('has only what the captions of a call need to start', function () {
    expect(Schema::getColumnListing('unsaved_calls'))->toBe(['id', 'workspace_id', 'user_id', 'device_id', 'client_ref', 'language', 'started_at']);
});

it('keeps of an ended call only a code and the day it goes: no person, device or call', function () {
    expect(Schema::getColumnListing('unsaved_call_marks'))->toBe(['mark', 'forget_on'])
        ->and(collect(Schema::getColumns('unsaved_call_marks'))->pluck('type_name', 'name')->all()['forget_on'])->toBe('date');
});

it('only adds its own tables, and takes only those away again', function () {
    $own = ['unsaved_calls', 'unsaved_call_marks'];
    $columns = fn (): array => collect(Schema::getTableListing(Schema::getCurrentSchemaListing(), schemaQualified: false))->diff($own)
        ->mapWithKeys(fn (string $t): array => [$t => Schema::getColumnListing($t)])->all();
    $before = $columns();
    $migration = require database_path('migrations/2027_02_10_000001_create_unsaved_calls.php');

    $migration->down();
    expect(Schema::hasTable('unsaved_calls') || Schema::hasTable('unsaved_call_marks'))->toBeFalse()->and($columns())->toBe($before);
    $migration->up();
    expect(Schema::hasTable('unsaved_calls') && Schema::hasTable('unsaved_call_marks'))->toBeTrue()->and($columns())->toBe($before);
});

it('keeps one call per device and reference, and lets it go with its device', function () {
    $device = Device::factory()->create();
    $row = fn (): array => ['id' => (string) str()->ulid(), 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
        'client_ref' => 'call-1', 'started_at' => now()];
    DB::table('unsaved_calls')->insert($row());

    expect(fn () => DB::table('unsaved_calls')->insert($row()))->toThrow(UniqueConstraintViolationException::class);
    $device->delete();
    expect(unscoped(fn (): int => UnsavedCall::query()->count()))->toBe(0);
});
