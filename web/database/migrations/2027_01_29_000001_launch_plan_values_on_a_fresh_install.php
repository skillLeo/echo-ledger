<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The launch's plan values (set on production by hand on 16 Dec 2026, docs/ADMIN_GUIDE.md "Launch values") for a server
 * still holding what the default plans migration made: Free gets 120 transcription minutes a month made on the
 * platform (the platform's Groq engine beside the person's own key and the computer), and Business is for up to 5
 * people. A plan whose values differ from those in any way was set by hand in Admin › Plans (production was) and is left
 * exactly as it is. down() puts the earlier values back only on a plan still holding exactly the launch's. Only these
 * columns change (and in features only the one switch): not updated_at, no workspace, person or usage row.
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

    public function up(): void
    {
        foreach (self::CHANGES as $key => $change) {
            $this->move($key, $change['from'], $change['to']);
        }
    }

    public function down(): void
    {
        foreach (self::CHANGES as $key => $change) {
            $this->move($key, $change['to'], $change['from']);
        }
    }

    /**
     * [$key]'s plan takes [$to] only while every one of [$from] is exactly as it says: a column, a JSON list in its
     * order (engines), or one switch of its features (`feature.<name>`, a missing one counts as off).
     *
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $to
     */
    private function move(string $key, array $from, array $to): void
    {
        $row = DB::table('plans')->where('key', $key)->first();
        if ($row === null) {
            return;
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
                return;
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
    }
};
