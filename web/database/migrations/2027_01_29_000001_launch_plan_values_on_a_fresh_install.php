<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The launch's plan values (set on production by hand on 16 Dec 2026, docs/ADMIN_GUIDE.md "Launch values") for a server
 * still holding what the default plans migration made: Free gets 120 transcription minutes a month made on the
 * platform (the platform's Groq engine beside the person's own key and the computer), and Business is for up to 5
 * people. A plan whose values differ from those in any way was set by hand in Admin › Plans (production was) and is left
 * exactly as it is. up() notes the plans it moved (the table launch_plan_values_moved, made only when it moved one), and
 * down() puts the earlier values back only on those, while they still hold exactly the launch's: a server that holds the
 * launch's values by hand, as production does, keeps them on a rollback. Only these columns change (and in features
 * only the one switch): not updated_at, no workspace, person or usage row.
 */
return new class extends Migration
{
    /** @var array<string, array{from: array<string, mixed>, to: array<string, mixed>}> */
    private const CHANGES = [
        'free' => [
            'from' => ['monthly_minutes' => 0, 'engines' => ['own_groq', 'on_device'], 'feature.platform_transcription' => false],
            'to' => ['monthly_minutes' => 120, 'engines' => ['own_groq', 'on_device', 'groq'], 'feature.platform_transcription' => true],
        ],
        'business' => [
            'from' => ['monthly_minutes' => 3000, 'seats' => 10],
            'to' => ['monthly_minutes' => 3000, 'seats' => 5],
        ],
    ];

    /** The plans up() moved, one row each: down() moves back only these. */
    private const MOVED = 'launch_plan_values_moved';

    public function up(): void
    {
        $moved = [];
        foreach (self::CHANGES as $key => $change) {
            if ($this->move($key, $change['from'], $change['to'])) {
                $moved[] = $key;
            }
        }
        if ($moved === []) {
            return;
        }
        if (! Schema::hasTable(self::MOVED)) {
            Schema::create(self::MOVED, function (Blueprint $table): void {
                $table->string('plan_key', 32)->primary();
            });
        }
        DB::table(self::MOVED)->insertOrIgnore(array_map(fn (string $key): array => ['plan_key' => $key], $moved));
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::MOVED)) {
            return;
        }
        $moved = DB::table(self::MOVED)->pluck('plan_key')->all();
        foreach (self::CHANGES as $key => $change) {
            if (in_array($key, $moved, true)) {
                $this->move($key, $change['to'], $change['from']);
            }
        }
        Schema::drop(self::MOVED);
    }

    /**
     * [$key]'s plan takes [$to] only while every one of [$from] is exactly as it says: a column, a JSON list in its
     * order (engines), or one switch of its features (`feature.<name>`, a missing one counts as off). Whether it moved.
     *
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $to
     */
    private function move(string $key, array $from, array $to): bool
    {
        $row = DB::table('plans')->where('key', $key)->first();
        if ($row === null) {
            return false;
        }
        $features = json_decode((string) ($row->features ?? ''), true);
        $features = is_array($features) ? $features : [];
        foreach ($from as $field => $value) {
            $now = match (true) {
                str_starts_with($field, 'feature.') => (bool) ($features[substr($field, 8)] ?? false),
                $field === 'engines' => json_decode((string) ($row->engines ?? 'null'), true),
                default => $row->{$field} === null ? null : (int) $row->{$field},
            };
            if ($now !== $value) {
                return false;
            }
        }
        $update = [];
        foreach ($to as $field => $value) {
            if (str_starts_with($field, 'feature.')) {
                $features[substr($field, 8)] = $value;
                $update['features'] = json_encode($features);
            } elseif ($field === 'engines') {
                $update['engines'] = json_encode($value);
            } else {
                $update[$field] = $value;
            }
        }
        DB::table('plans')->where('id', $row->id)->update($update);

        return true;
    }
};
