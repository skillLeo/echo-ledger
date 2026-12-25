<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * ElevenLabs is counted at what it costs: US$0.25 an hour for a recording (was 0.27) and 0.27 live (was 0.47). Read on
 * 25 Dec 2026 on https://elevenlabs.io/pricing/api: Scribe 0.20 an hour, live 0.22, word hints 0.05 more. A price table
 * saved in Admin keeps every pair, so there the old defaults move and a price somebody typed stays as it is.
 */
return new class extends Migration
{
    private const PRICES = [
        'live_captions' => [0.47, 0.27], 'dictation' => [0.47, 0.27],
        'final_transcript' => [0.27, 0.25], 'voice_note' => [0.27, 0.25],
    ];

    public function up(): void
    {
        $row = DB::table('settings')->where('key', 'budget.prices');
        $prices = json_decode((string) $row->value('value'), true);
        if (! is_array($prices) || ! is_array($prices['elevenlabs'] ?? null)) {
            return;
        }
        $before = $prices;
        foreach (self::PRICES as $useCase => [$old, $new]) {
            $value = $prices['elevenlabs'][$useCase] ?? null;
            if ((is_int($value) || is_float($value)) && abs($value - $old) < 0.000001) {
                $prices['elevenlabs'][$useCase] = $new;
            }
        }
        if ($prices !== $before) {
            $row->update(['value' => json_encode($prices), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // The new prices are the company's own, so they are right for the older code too.
    }
};
