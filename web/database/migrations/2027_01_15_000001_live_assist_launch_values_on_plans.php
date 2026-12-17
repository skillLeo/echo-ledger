<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The owner's decision of 2026-12-16 on Live Assist's cost per plan: Pro keeps 5 hours of live Live Assist with $3 of AI
 * budget, and $1 for Practice; Business gets 3 hours live per person with $3, and $1 for Practice. The plans table wins
 * over config/assist.php, so a server still holding the values the v2.0 limits migration seeded (Pro $15 live and $5
 * Practice; Business 10 hours, $60 and $10) takes the new ones. A plan whose four values differ from those in any way
 * was set by hand in Admin › Plans (production was, on 16 Dec) and is left exactly as it is. down() puts the seeded
 * values back only on a plan still holding exactly the new ones. Minutes of Practice are not part of the decision and
 * stay as they are. Only these columns change: not updated_at, no workspace, person or usage row.
 */
return new class extends Migration
{
    /** @var array<string, array{from: array<string, int|float>, to: array<string, int|float>}> */
    private const CHANGES = [
        'pro' => [
            'from' => ['assist_minutes' => 300, 'assist_usd' => 15.0, 'practice_minutes' => 300, 'practice_usd' => 5.0],
            'to' => ['assist_minutes' => 300, 'assist_usd' => 3.0, 'practice_minutes' => 300, 'practice_usd' => 1.0],
        ],
        'business' => [
            'from' => ['assist_minutes' => 600, 'assist_usd' => 60.0, 'practice_minutes' => 600, 'practice_usd' => 10.0],
            'to' => ['assist_minutes' => 180, 'assist_usd' => 3.0, 'practice_minutes' => 600, 'practice_usd' => 1.0],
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
     * [$key]'s plan takes [$to] only while all four of its values are exactly [$from].
     *
     * @param  array<string, int|float>  $from
     * @param  array<string, int|float>  $to
     */
    private function move(string $key, array $from, array $to): void
    {
        $query = DB::table('plans')->where('key', $key);
        foreach ($from as $column => $value) {
            $query->where($column, $value);
        }
        $query->update($to);
    }
};
