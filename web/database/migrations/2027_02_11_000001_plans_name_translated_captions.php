<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Madad: the paid feature `call_translate` (Translated captions) is on for Pro, Business and the trial's plan, and off
 * for Free and the default plan. A plan that does not name a paid feature includes it (Plan::allows), so every plan here
 * names it outright; any other plan keeps that rule. Only the features column changes, and in it only this switch: not
 * updated_at, no workspace, person or usage row. People see the feature only while the flag gt_captions is on
 * (Features::FLAGGED).
 */
return new class extends Migration
{
    private const FEATURE = 'call_translate';

    /** Plans that have it. */
    private const ON = ['pro', 'business'];

    /** Plans that do not. */
    private const OFF = ['free'];

    public function up(): void
    {
        $trial = (string) config('echoledger.site.trial.plan', 'pro');
        foreach (DB::table('plans')->get(['id', 'key', 'is_default', 'features']) as $row) {
            $on = in_array($row->key, [...self::ON, $trial], true);
            $off = in_array($row->key, self::OFF, true) || ((bool) $row->is_default && ! $on);
            if (! $on && ! $off) {
                continue;
            }
            $features = json_decode((string) ($row->features ?? 'null'), true);
            $features = is_array($features) ? $features : [];
            $features[self::FEATURE] = $on;
            DB::table('plans')->where('id', $row->id)->update(['features' => json_encode($features)]);
        }
    }

    public function down(): void
    {
        foreach (DB::table('plans')->get(['id', 'features']) as $row) {
            $features = json_decode((string) ($row->features ?? 'null'), true);
            if (! is_array($features) || ! array_key_exists(self::FEATURE, $features)) {
                continue;
            }
            unset($features[self::FEATURE]);
            DB::table('plans')->where('id', $row->id)->update(['features' => json_encode($features)]);
        }
    }
};
