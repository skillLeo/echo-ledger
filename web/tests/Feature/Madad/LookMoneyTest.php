<?php

declare(strict_types=1);

use App\Services\Madad\AiSteps;
use Tests\Feature\Security\Support\ApiClient;

/*
 * On a server for our own trial the look for problems has money of its own in each call (MADAD_LOOK_CENTS), beside that of the call
 * (MADAD_CALL_CENTS). Without the setting, so for every customer, nothing is different. What the relay does with it:
 * services/assist-relay/tests/look_money.rs.
 */

require_once dirname(__DIR__).'/Assist/Support/assist_helpers.php';
require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/call_tickets.php';
require_once __DIR__.'/Support/open_engines.php';

uses(ApiClient::class);

/** config/madad.php as it is read with these settings of the server. */
function lookMoneyWith(array $settings): array
{
    try {
        foreach ($settings as $name => $value) {
            putenv("{$name}={$value}");
        }

        return require config_path('madad.php');
    } finally {
        foreach (array_keys($settings) as $name) {
            putenv($name);
        }
    }
}

it('gives the look money of its own on a test server, and changes nothing without the setting', function (?string $look, ?string $call, array $cents): void {
    $config = lookMoneyWith(array_filter(['MADAD_LOOK_CENTS' => $look, 'MADAD_CALL_CENTS' => $call], is_string(...)));

    expect([$config['MM-14b']['asks']['first_look']['most_cents'], $config['MA-04d']['ticket_cents'], $config['MA-04d']['look_cents']])->toBe($cents);
})->with([
    'every customer' => [null, null, [110, 150, 0]],
    'only the call costs more' => [null, '600', [110, 600, 0]],
    'the trial of the owner' => ['600', '1000', [600, 1600, 600]],
    'the look alone' => ['600', null, [600, 750, 600]],
    // A slip changes nothing.
    'no number' => ['six', null, [110, 150, 0]], 'empty' => ['', null, [110, 150, 0]], 'nothing' => ['0', null, [110, 150, 0]], 'too much' => ['100000', null, [110, 150, 0]],
]);

it('keeps the lines at the company only when the setting says yes', function (?string $said, bool $keeps): void {
    expect(lookMoneyWith($said === null ? [] : ['MADAD_LOOK_KEEPS_LINES' => $said])['MA-04d']['look_keeps_lines'])->toBe($keeps);
})->with(['no word' => [null, false], 'true' => ['true', true], 'false' => ['false', false], 'a slip' => ['maybe', false]]);

describe('what the relay hears of it', function (): void {
    beforeEach(function (): void {
        assistRelaySetUp();
        madadOpen(base_path('routes/madad'));
        callTicketsSetUp();
        openEngines();
        $this->steps = app(AiSteps::class);
        $this->look = fn (): array => $this->steps->give()['first_look'];
        ['timeout_ms' => $ms, 'most_asks' => $asks, 'most_cents' => $cents] = $this->steps->usual('first_look');
        $this->steps->set('first_look', true, $ms, $asks, $cents, 1);
    });

    it('is a row as before without the setting', function (): void {
        expect(($this->look)())->toBe(['models' => ['claude-sonnet-5-6'], 'timeout_ms' => 5000, 'most_asks' => 1000, 'most_cents' => 110]);
    });

    it('asks with the lines where the company keeps them only when the server says so', function (): void {
        expect(($this->look)())->not->toHaveKey('keeps_lines');

        config(['madad.MA-04d.look_keeps_lines' => true]);
        expect(($this->look)()['keeps_lines'])->toBeTrue()
            ->and(collect($this->steps->give())->except('first_look')->contains(fn (array $row): bool => isset($row['keeps_lines'])))->toBeFalse();

        $this->steps->set('first_look', false, 5000, 1000, 110, 1);
        expect($this->steps->give())->not->toHaveKey('first_look');
    });

    it('says how much of the call is for everything else, also when a part is kept for the reading after it', function (): void {
        config(['madad.MA-04d.ticket_cents' => 1_600, 'madad.MA-04d.look_cents' => 600]);
        expect(($this->look)()['keeps_cents'])->toBe(1_000)
            ->and($this->steps->give()['missed'] ?? [])->not->toHaveKey('keeps_cents');

        ['timeout_ms' => $ms, 'most_asks' => $asks, 'most_cents' => $cents] = $this->steps->usual('after_call');
        $this->steps->set('after_call', true, $ms, $asks, $cents, 1);
        expect(($this->look)()['keeps_cents'])->toBe(1_000 - (int) config('madad.MA-04d.after_call_cents'));
    });
});
