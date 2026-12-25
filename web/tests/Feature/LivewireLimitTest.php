<?php

declare(strict_types=1);

use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

// Every console and admin action is a POST to Livewire's update route, which has its own limit: per person when signed
// in, per network for guests (echoledger.livewire_*).

/** A POST to the update route as Livewire's script sends it (its payload aside: the limit comes first). */
function livewireLimitPost(mixed $test, string $ip = '127.0.0.1'): int
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip])->withHeaders(['X-Livewire' => '1'])
        ->postJson(Livewire::getUpdateUri(), ['components' => []])->status();
}

it('reads both limits from the server\'s environment, and never lets a wrong line keep everybody out', function (?string $set, array $limits) {
    $names = ['ECHOLEDGER_CONSOLE_ACTIONS_PER_MINUTE', 'ECHOLEDGER_CONSOLE_GUEST_ACTIONS_PER_MINUTE'];
    try {
        foreach ($set === null ? [] : $names as $name) {
            $_SERVER[$name] = $set;
        }
        $config = require config_path('echoledger.php');
    } finally {
        foreach ($names as $name) {
            unset($_SERVER[$name]);
        }
    }

    expect([$config['livewire_updates_per_minute'], $config['livewire_guest_updates_per_minute']])->toBe($limits);
})->with([
    'not set' => [null, [600, 300]],
    'raised' => ['1200', [1200, 1200]],
    'empty' => ['', [600, 300]],
    'a word' => ['many', [600, 300]],
    'zero' => ['0', [600, 300]],
    'far too few' => ['2', [60, 60]],
    'below zero' => ['-1', [60, 60]],
]);

it('limits the console actions of one person, and nobody else', function () {
    config(['echoledger.livewire_updates_per_minute' => 3]);
    $this->actingAs(Fx::user(), 'web');
    foreach (range(1, 3) as $i) {
        expect(livewireLimitPost($this))->not->toBe(429);
    }
    expect(livewireLimitPost($this))->toBe(429);

    $this->actingAs(Fx::user(), 'web');
    expect(livewireLimitPost($this))->not->toBe(429);
});

it('limits the actions of signed-out visitors per network, an IPv6 address by its /64', function () {
    config(['echoledger.livewire_guest_updates_per_minute' => 2]);
    expect(livewireLimitPost($this, '2001:db8:1:2::1'))->not->toBe(429)
        ->and(livewireLimitPost($this, '2001:db8:1:2::2'))->not->toBe(429)
        ->and(livewireLimitPost($this, '2001:db8:1:2::3'))->toBe(429)
        ->and(livewireLimitPost($this, '2001:db8:1:3::1'))->not->toBe(429);

    $this->travel(61)->seconds();
    expect(livewireLimitPost($this, '2001:db8:1:2::1'))->not->toBe(429);
});
