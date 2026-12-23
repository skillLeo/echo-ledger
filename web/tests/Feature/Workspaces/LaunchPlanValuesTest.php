<?php

declare(strict_types=1);

use App\Models\Plan;
use App\Support\Brand;
use App\Support\SitePlans;
use Illuminate\Support\Facades\DB;

/*
 * A fresh install's plans are the launch's (docs/ADMIN_GUIDE.md "Launch values", set on production by hand on
 * 16 Dec 2026): Free with 120 transcription minutes made on the platform and a description that says so, Business for
 * up to 5 people. A plan set by hand is left as it is, and each migration goes back only from exactly its own values.
 */

const LAUNCH_VALUES = 'migrations/2027_01_29_000001_launch_plan_values_on_a_fresh_install.php';
const FREE_DESCRIPTION = 'migrations/2027_01_29_000002_free_plan_description_names_its_transcription.php';

/** [$key]'s values the launch decided, as the table holds them. */
function launchRow(string $key): array
{
    $row = (array) DB::table('plans')->where('key', $key)->first(['monthly_minutes', 'seats', 'engines', 'features', 'description']);

    return [
        'monthly_minutes' => $row['monthly_minutes'] === null ? null : (int) $row['monthly_minutes'], 'seats' => (int) $row['seats'],
        'engines' => json_decode((string) ($row['engines'] ?? 'null'), true),
        'platform_transcription' => (bool) (json_decode((string) $row['features'], true)['platform_transcription'] ?? false),
        'description' => $row['description'],
    ];
}

it('makes Free and Business as the launch set them on a fresh install, and the pricing page says Free\'s minutes', function () {
    expect(launchRow('free'))->toBe(['monthly_minutes' => 120, 'seats' => 1, 'engines' => ['own_groq', 'on_device', 'groq'], 'platform_transcription' => true,
        'description' => 'Record, organise, search and share. Transcription on {brand}: 120 minutes a month.'])
        ->and(launchRow('business'))->toMatchArray(['monthly_minutes' => 3000, 'seats' => 5])
        ->and(launchRow('pro'))->toMatchArray(['monthly_minutes' => 600, 'seats' => 1]);
    $free = Plan::query()->where('key', 'free')->firstOrFail();
    expect($free->allows('platform_transcription'))->toBeTrue()
        ->and(SitePlans::description($free))->toBe('Record, organise, search and share. Transcription on {brand}: 120 minutes a month.')
        // Stored with the product's name as Brand::TOKEN, said with the name wherever it is shown, in Urdu too.
        ->and(Brand::fill(__('Record, organise, search and share. Transcription on {brand}: 120 minutes a month.', [], 'ur')))->toContain('120')->toContain('EchoLedger پر ٹرانسکرپشن');

    $this->get('/pricing')->assertOk()->assertSee('Transcription on EchoLedger: 120 minutes a month.')
        ->assertSee('<p class="pr-desc" dir="auto">', false);
});

it('leaves a plan set by hand as it is, and goes back only from exactly the launch\'s values', function () {
    $values = require database_path(LAUNCH_VALUES);
    $text = require database_path(FREE_DESCRIPTION);
    $text->down();
    $values->down();
    $before = 'Record, organise, search and share. Transcripts with your own free Groq key, or on your computer.';
    expect(launchRow('free'))->toBe(['monthly_minutes' => 0, 'seats' => 1, 'engines' => ['own_groq', 'on_device'], 'platform_transcription' => false, 'description' => $before])
        ->and(launchRow('business')['seats'])->toBe(10);

    // Free's minutes set by hand (100), and Business's people: neither moves, nor does Free's description.
    DB::table('plans')->where('key', 'free')->update(['monthly_minutes' => 100]);
    DB::table('plans')->where('key', 'business')->update(['seats' => 8]);
    $stamp = DB::table('plans')->where('key', 'free')->value('updated_at');
    $values->up();
    $text->up();
    expect(launchRow('free'))->toMatchArray(['monthly_minutes' => 100, 'engines' => ['own_groq', 'on_device'], 'platform_transcription' => false, 'description' => $before])
        ->and(launchRow('business')['seats'])->toBe(8)
        ->and(DB::table('plans')->where('key', 'free')->value('updated_at'))->toBe($stamp);

    // Production on 16 Dec: Free's numbers by hand, its description as the default plans migration wrote it.
    DB::table('plans')->where('key', 'free')->update(['monthly_minutes' => 120, 'engines' => json_encode(['own_groq', 'on_device', 'groq'])]);
    $text->up();
    expect(launchRow('free')['description'])->toBe('Record, organise, search and share. Transcription on {brand}: 120 minutes a month.');
    // A description edited in Admin › Plans stays.
    DB::table('plans')->where('key', 'free')->update(['description' => 'Our own words.']);
    $text->down();
    $text->up();
    expect(launchRow('free')['description'])->toBe('Our own words.');

    // There and back from the default plans migration's values: Business 10 ⇄ 5, and Free's one switch moved beside its
    // others, which stay as they are.
    DB::table('plans')->where('key', 'free')->update(['monthly_minutes' => 0, 'engines' => json_encode(['own_groq', 'on_device'])]);
    DB::table('plans')->where('key', 'business')->update(['seats' => 10]);
    $others = fn (): array => array_diff_key((array) json_decode((string) DB::table('plans')->where('key', 'free')->value('features'), true), ['platform_transcription' => true]);
    $kept = $others();
    $values->up();
    expect(launchRow('free'))->toMatchArray(['monthly_minutes' => 120, 'engines' => ['own_groq', 'on_device', 'groq'], 'platform_transcription' => true])
        ->and(launchRow('business')['seats'])->toBe(5)
        ->and($others())->toBe($kept)->and($kept)->toHaveKey('views');
    $values->down();
    expect(launchRow('free'))->toMatchArray(['monthly_minutes' => 0, 'engines' => ['own_groq', 'on_device'], 'platform_transcription' => false])
        ->and(launchRow('business')['seats'])->toBe(10)
        ->and($others())->toBe($kept);
});

it('keeps the launch values set by hand on a rollback, as production holds them', function () {
    $values = require database_path(LAUNCH_VALUES);
    // Back to the default plans migration's values, then production on 16 Dec: the launch's values set by hand in
    // Admin › Plans, before this migration ever ran there.
    $values->down();
    $features = (array) json_decode((string) DB::table('plans')->where('key', 'free')->value('features'), true);
    DB::table('plans')->where('key', 'free')->update(['monthly_minutes' => 120, 'engines' => json_encode(['own_groq', 'on_device', 'groq']),
        'features' => json_encode(['platform_transcription' => true] + $features)]);
    DB::table('plans')->where('key', 'business')->update(['seats' => 5]);
    $stamp = DB::table('plans')->where('key', 'free')->value('updated_at');

    // up() finds nothing to move, so a rollback moves nothing back: Free keeps its minutes and Business its 5 people.
    $values->up();
    $values->down();
    expect(launchRow('free'))->toMatchArray(['monthly_minutes' => 120, 'engines' => ['own_groq', 'on_device', 'groq'], 'platform_transcription' => true])
        ->and(launchRow('business')['seats'])->toBe(5)
        ->and(DB::table('plans')->where('key', 'free')->value('updated_at'))->toBe($stamp);

    // Only the plan up() moved goes back: Business from the default 10, Free already set by hand.
    DB::table('plans')->where('key', 'business')->update(['seats' => 10]);
    $values->up();
    expect(launchRow('business')['seats'])->toBe(5);
    $values->down();
    expect(launchRow('business')['seats'])->toBe(10)
        ->and(launchRow('free'))->toMatchArray(['monthly_minutes' => 120, 'platform_transcription' => true]);
});
