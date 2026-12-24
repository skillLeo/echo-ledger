<?php

declare(strict_types=1);

use App\Filament\Widgets\SessionsChart;
use App\Models\CaptureSession;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Home's "Recordings · last 14 days" counts recordings, so its axis reads in whole numbers from 0, as the usage charts
 * do: never 0.1, 0.2 … 1.0 when the busiest day had one recording (BW-55).
 */

it('labels the recordings chart\'s axis in whole numbers from zero', function () {
    $user = Fx::user();
    CaptureSession::factory()->create(['user_id' => $user->id, 'started_at' => now()]);
    $this->actingAs($user);
    Filament::setCurrentPanel('app');

    $options = (new ReflectionMethod(SessionsChart::class, 'getOptions'))->invoke(new SessionsChart);
    expect($options['scales']['y'] ?? null)->toBe(['beginAtZero' => true, 'ticks' => ['precision' => 0]]);

    $html = html_entity_decode(Livewire::test(SessionsChart::class)->html(), ENT_QUOTES);
    expect($html)->toMatch('/options: JSON\.parse\(.*\\\\u0022precision\\\\u0022:0/s');
});
