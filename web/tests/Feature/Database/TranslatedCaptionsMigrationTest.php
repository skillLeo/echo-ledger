<?php

declare(strict_types=1);

use App\Models\Plan;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
 * The migration that names the paid feature `call_translate` (Translated captions) in the plans: on for Pro, Business and
 * the trial's plan, off for Free and the default plan. It changes that one switch and nothing else: no price, no limit,
 * no other feature, no other plan, no other table.
 */

const TRANSLATED_CAPTIONS = 'migrations/2027_02_11_000001_plans_name_translated_captions.php';

/** Every column of every plan as the table holds it, `features` read as an array. */
function planRows(): array
{
    return DB::table('plans')->orderBy('id')->get()->mapWithKeys(function (object $row): array {
        $row = (array) $row;
        $row['features'] = json_decode((string) ($row['features'] ?? 'null'), true);

        return [$row['key'] => $row];
    })->all();
}

/** [$rows] without the new switch: what must be the same before and after. */
function withoutTranslatedCaptions(array $rows): array
{
    return array_map(function (array $row): array {
        if (is_array($row['features'])) {
            unset($row['features']['call_translate']);
        }

        return $row;
    }, $rows);
}

/** Runs [$work] and returns each statement in it that is not a read. */
function writesOf(callable $work): array
{
    $writes = [];
    $on = true;
    DB::listen(function (QueryExecuted $query) use (&$writes, &$on): void {
        if ($on && ! str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            $writes[] = str_replace(['`', '"'], '', $query->sql);
        }
    });
    $work();
    $on = false;

    return $writes;
}

it('changes only the call_translate switch: every price, limit and other column of every plan stays', function () {
    $migration = require database_path(TRANSLATED_CAPTIONS);
    $migration->down();
    // Values set by hand, as production has them.
    DB::table('plans')->where('key', 'pro')->update(['price_usd' => 13.5, 'price_pkr' => 3777, 'monthly_minutes' => 777, 'seats' => 3, 'storage_bytes' => 7_777_777]);
    $before = planRows();
    expect($before)->toHaveKeys(['free', 'pro', 'business'])
        ->and($before['pro'])->toHaveKeys(['price_usd', 'price_amount', 'price_pkr', 'price_label', 'currency', 'monthly_minutes', 'storage_bytes', 'max_devices', 'retention_days',
            'seats', 'ai_credits_usd', 'trial_minutes', 'max_file_minutes', 'uploads_per_day', 'updated_at'])
        ->and($before['pro']['features'])->not->toHaveKey('call_translate');

    $writes = writesOf(fn () => $migration->up());

    $after = planRows();
    expect(withoutTranslatedCaptions($after))->toBe($before)
        ->and($after['pro']['features']['call_translate'])->toBeTrue()
        ->and($after['business']['features']['call_translate'])->toBeTrue()
        ->and($after['free']['features']['call_translate'])->toBeFalse()
        // The only writes: the features column of one plan at a time.
        ->and(array_values(array_unique($writes)))->toBe(['update plans set features = ? where id = ?']);
});

it('goes back to exactly the plans as they were, and up again to the same', function () {
    $migration = require database_path(TRANSLATED_CAPTIONS);
    $up = planRows();

    $writes = writesOf(fn () => $migration->down());
    $down = planRows();
    $migration->up();

    expect($down)->toBe(withoutTranslatedCaptions($up))
        ->and(array_values(array_unique($writes)))->toBe(['update plans set features = ? where id = ?'])
        ->and(planRows())->toBe($up);
});

it('gives it to the trial\'s plan whichever it is, takes it from the default plan, and leaves a plan made by hand alone', function () {
    $migration = require database_path(TRANSLATED_CAPTIONS);
    $migration->down();
    $base = ['price_usd' => 5, 'monthly_minutes' => 60, 'storage_bytes' => 1_000_000, 'max_devices' => 2, 'seats' => 1];
    foreach (['studio', 'starter', 'school'] as $key) {
        (new Plan)->forceFill([...$base, 'key' => $key, 'name' => ucfirst($key), 'features' => ['views' => true]])->save();
    }
    DB::table('plans')->update(['is_default' => false]);
    DB::table('plans')->where('key', 'starter')->update(['is_default' => true]);
    config(['echoledger.site.trial.plan' => 'studio']);
    $before = planRows();

    $migration->up();

    $after = planRows();
    expect($after['studio']['features'])->toBe(['views' => true, 'call_translate' => true])
        ->and($after['starter']['features'])->toBe(['views' => true, 'call_translate' => false])
        ->and($after['school'])->toBe($before['school'])
        ->and(withoutTranslatedCaptions($after))->toBe($before);
});
