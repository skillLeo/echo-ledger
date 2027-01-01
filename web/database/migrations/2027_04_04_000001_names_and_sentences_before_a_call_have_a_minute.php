<?php

declare(strict_types=1);

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Admin › AI in calls saves the numbers of a row together with its switch. So whoever switched "Before the call" saved the 20
 * seconds that stood there, and chose nothing. They ended no question until now; from now on they do, and would cut names and
 * sentences that came so far. Exactly this number becomes the minute that the row starts with now (config madad.MM-14b), also
 * where it is switched off; any other one is an admin's own and stays.
 *
 * A raised row remembers it (`raised_from`). The way back looks for that and for nothing else: once an admin saves the row
 * again it is gone, and the number is theirs.
 */
return new class extends Migration
{
    private const ROW = 'madad.ask.before_call';

    public function up(): void
    {
        $this->change(static fn (array $row): ?array => ($row['timeout_ms'] ?? null) === 20_000 ? [...$row, 'timeout_ms' => 60_000, 'raised_from' => 20_000] : null);
    }

    public function down(): void
    {
        $this->change(static fn (array $row): ?array => isset($row['raised_from']) ? [...Arr::except($row, 'raised_from'), 'timeout_ms' => $row['raised_from']] : null);
    }

    /** @param  Closure(array<string, mixed>): (array<string, mixed>|null)  $change  gives the row as it has to be, or null: it stays */
    private function change(Closure $change): void
    {
        DB::transaction(static function () use ($change): void {
            $row = Setting::query()->where('key', self::ROW)->lockForUpdate()->first();
            $now = is_array($row?->value) ? $change($row->value) : null;
            $now === null ?: $row->update(['value' => $now]);
        });
    }
};
