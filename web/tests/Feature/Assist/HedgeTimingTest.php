<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\LiveAssistStats;
use App\Models\AssistUsage;
use App\Models\User;
use App\Services\Assist\AssistRoutes;
use App\Services\Assist\HedgeTiming;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * When the relay asks the answer's backup model too (hedge_after_ms): worked out at most once an hour from the answer
 * model's measured first words (the 95th percentile, 800 to 2,200 ms), 1,200 until 200 answers are counted, or the
 * admin's value. Call Assistant stats shows the value in use and where it comes from.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
    $this->person = Fx::user();
});

/**
 * [$count] answers of the last days on the answer route: the answer model's first word after [$ms]($i) ms, or won by
 * the backup model ([$backup]: its first word, the answer model's own never seen).
 */
function hedgeAnswers(User $person, int $count, Closure $ms, bool $backup = false, ?string $kind = 'suggestion', ?string $route = null): void
{
    static $n = 0;
    $rows = [];
    foreach (range(0, $count - 1) as $i) {
        $rows[] = [
            'assist_session_id' => null, 'workspace_id' => $person->current_workspace_id, 'user_id' => $person->id, 'suggestion_id' => 'hedge-'.++$n,
            'provider' => $backup ? 'groq' : 'anthropic', 'model' => $backup ? 'openai/gpt-oss-120b' : AssistRoutes::model('answer', 'light'),
            'mode' => 'fast', 'kind' => $kind, 'route' => $route, 'fallback' => $backup, 'cost_usd' => 0.0005,
            'latency' => json_encode(['request_to_first_token_ms' => $ms($i), 'end_of_turn_to_first_token_ms' => $ms($i) + 40]),
            'occurred_at' => now()->subMinutes($i % 600), 'created_at' => now(), 'updated_at' => now(),
        ];
    }
    foreach (array_chunk($rows, 200) as $chunk) {
        AssistUsage::query()->insert($chunk);
    }
}

it('says 1,200 ms until 200 answers are counted, and so does the relay\'s catalog', function () {
    hedgeAnswers($this->person, 199, fn (int $i): int => 400);

    expect(app(HedgeTiming::class)->current())->toMatchArray(['ms' => 1200, 'source' => 'default', 'answers' => 199])
        ->and(AssistRoutes::forRelay()['hedge_after_ms'])->toBe(1200);
});

it('asks the backup model once the answer model is slower than 19 answers in 20', function () {
    // 200 answers at 10, 20 … 2 000 ms: the 190th is 1 900 ms.
    hedgeAnswers($this->person, 200, fn (int $i): int => ($i + 1) * 10);
    // Other routes and other models are not the answer model's first word.
    hedgeAnswers($this->person, 300, fn (int $i): int => 50, kind: 'formal');

    expect(app(HedgeTiming::class)->current())->toMatchArray(['ms' => 1900, 'source' => 'automatic', 'answers' => 200, 'slow' => 0])
        ->and(AssistRoutes::forRelay()['hedge_after_ms'])->toBe(1900);
});

it('keeps it between 800 and 2,200 ms', function () {
    hedgeAnswers($this->person, 250, fn (int $i): int => 150);
    expect(app(HedgeTiming::class)->current()['ms'])->toBe(HedgeTiming::FLOOR_MS);

    cache()->flush();
    hedgeAnswers($this->person, 5000, fn (int $i): int => 4000);
    expect(app(HedgeTiming::class)->current()['ms'])->toBe(HedgeTiming::CEILING_MS);
});

it('counts an answer the backup won as slower than any, and steps up by a quarter when more than 1 in 20 were', function () {
    hedgeAnswers($this->person, 180, fn (int $i): int => 600);
    hedgeAnswers($this->person, 20, fn (int $i): int => 1500, backup: true);

    // 10 % were won by the backup: the 95th percentile is past what was seen, so 1 200 × 1.25.
    expect(app(HedgeTiming::class)->current())->toMatchArray(['ms' => 1500, 'source' => 'automatic', 'answers' => 200, 'slow' => 20]);
    // An hour later, the same answers: up again from the last value.
    $this->travel(61)->minutes();
    expect(app(HedgeTiming::class)->current()['ms'])->toBe(1900);
});

it('works it out at most once an hour', function () {
    hedgeAnswers($this->person, 200, fn (int $i): int => 900);
    expect(app(HedgeTiming::class)->current()['ms'])->toBe(900);

    hedgeAnswers($this->person, 2000, fn (int $i): int => 2000);
    $this->travel(59)->minutes();
    expect(app(HedgeTiming::class)->current()['ms'])->toBe(900);
    $this->travel(2)->minutes();
    expect(app(HedgeTiming::class)->current()['ms'])->toBe(2000);
});

it('takes the admin\'s value instead, 0 for never, and works it out again once the value is cleared', function () {
    hedgeAnswers($this->person, 200, fn (int $i): int => 900);
    $settings = app(SettingsRepository::class);

    $settings->set(HedgeTiming::SETTING, 600);
    expect(app(HedgeTiming::class)->current())->toMatchArray(['ms' => 600, 'source' => 'override', 'measured_ms' => 900])
        ->and(AssistRoutes::forRelay()['hedge_after_ms'])->toBe(600);

    $settings->set(HedgeTiming::SETTING, 0);
    expect(app(HedgeTiming::class)->current()['ms'])->toBe(0);

    // Anything else is no value: worked out.
    foreach ([-5, HedgeTiming::OVERRIDE_MAX_MS + 1, 'soon', null] as $odd) {
        $settings->set(HedgeTiming::SETTING, $odd);
        expect(app(HedgeTiming::class)->current())->toMatchArray(['ms' => 900, 'source' => 'automatic']);
    }
});

it('shows the value in use and where it comes from on Call Assistant stats', function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs(Fx::superAdmin(), 'web');
    hedgeAnswers($this->person, 40, fn (int $i): int => 700);

    Livewire::test(LiveAssistStats::class)->assertOk()->assertSee('Backup model asked after')->assertSee('1,200 ms')
        ->assertSee('Default')->assertSee('40 so far');

    app(SettingsRepository::class)->set(HedgeTiming::SETTING, 1500);
    Livewire::test(LiveAssistStats::class)->assertSee('1,500 ms')->assertSee('Set in Settings')->assertSee('it would be 1,200 ms');
});
