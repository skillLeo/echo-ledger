<?php

declare(strict_types=1);

use App\Models\Device;
use App\Models\Plan;
use App\Models\Workspace;
use App\Services\Assist\RelayHealth;
use App\Services\Entitlements\Entitlements;
use App\Services\InterfaceFlags;
use App\Services\Madad\CallKeys;
use App\Services\Madad\CallSwitch;
use App\Services\Madad\CallTicket;
use App\Services\Madad\LanguageSwitch;
use App\Services\SettingsRepository;
use Illuminate\Testing\TestResponse;

/*
| For the tests of the calls' tickets: a relay that takes them, a key, the switch for all of Madad in
| calls on, every language open for customers, and a person with every flag and the Pro plan.
*/

require_once __DIR__.'/open_engines.php';

const CALL_FLAGS = ['md_ear2', 'gt_doubt', 'md_check', 'md_agreed'];

/** The relay takes calls (after assistRelaySetUp()), the server has a key and made-up engines are open. */
function callTicketsSetUp(): void
{
    openEngines();
    madadInCallsOn();
    app(RelayHealth::class)->record(['ok' => true, 'version' => '1.0.2', 'features' => ['companion', CallTicket::RELAY_FEATURE]]);
    if (! app(CallKeys::class)->ready()) {
        app(CallKeys::class)->rotate();
    }
}

/** The one switch for all of Madad in calls is on, and every language open. What a test switched itself stays as it is, however often this is called. */
function madadInCallsOn(): void
{
    app(CallSwitch::class)->row()['at'] === null && app(CallSwitch::class)->set(true, 0);
    foreach (array_keys(LanguageSwitch::KINDS) as $kind) {
        app(SettingsRepository::class)->get("madad.open.{$kind}") === null && app(LanguageSwitch::class)->set($kind, true);
    }
}

/** A question of the relay to [$uri], signed with [$secret]. */
function callQuestion(string $method, string $uri, string $body = '', string $secret = ASSIST_SECRET): TestResponse
{
    $server = [];
    foreach (relayHeaders($method, $uri, $body, $secret) as $header => $value) {
        $server[$header === 'Content-Type' ? 'CONTENT_TYPE' : 'HTTP_'.strtoupper(str_replace('-', '_', $header))] = $value;
    }

    return test()->call($method, $uri, [], [], [], $server, $body);
}

/** [$device]'s person gets [$flags] on (added to who has them already) and [$plan]. */
function callChecksFor(Device $device, array $flags = CALL_FLAGS, string $plan = 'pro'): void
{
    madadInCallsOn();
    Workspace::query()->whereKey($device->workspace_id)->update(['plan_id' => Plan::query()->where('key', $plan)->value('id'), 'plan_expires_at' => null]);
    app(Entitlements::class)->forget();
    foreach (CALL_FLAGS as $flag) {
        $others = array_diff(array_map(intval(...), app(InterfaceFlags::class)->rules()[$flag]?->user_ids ?? []), [$device->user_id]);
        app(InterfaceFlags::class)->set($flag, false, 0, [], array_values(in_array($flag, $flags, true) ? [...$others, $device->user_id] : $others));
    }
    app(InterfaceFlags::class)->forget();
}

/**
 * What [$ticket] says, after its signature and header are checked with the server's own public keys, as the relay does.
 *
 * @return array<string, mixed>
 */
function callClaims(string $ticket): array
{
    $decode = static fn (string $part): string => (string) base64_decode(strtr($part, '-_', '+/').str_repeat('=', (4 - strlen($part) % 4) % 4), true);
    [$header, $payload, $signature] = explode('.', $ticket);
    $head = json_decode($decode($header), true);
    $key = collect(app(CallKeys::class)->give())->firstWhere('kid', $head['kid']);
    expect(array_keys($head))->toBe(['alg', 'typ', 'kid'])->and($head['alg'])->toBe('EdDSA')->and($key)->not->toBeNull()
        ->and(sodium_crypto_sign_verify_detached($decode($signature), $header.'.'.$payload, $decode($key['public'])))->toBeTrue();

    return json_decode($decode($payload), true);
}
