<?php

declare(strict_types=1);

use App\Stt\SonioxKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/*
 * MA-01 (API 2.0.0-ck): from 15 January 2027 Soniox refuses a real-time stream whose key comes only in its first
 * message. Apps that send the key with the connection say so with `soniox_rt_header`; the cutoff is config.
 */

it('knows an app that sends the key with the connection only by soniox_rt_header in its protocols', function () {
    expect(SonioxKey::sentWithConnection(['soniox_rt_header']))->toBeTrue()
        ->and(SonioxKey::sentWithConnection(['soniox_rt', 'soniox_rt_header']))->toBeTrue()
        ->and(SonioxKey::sentWithConnection(['soniox_rt']))->toBeFalse()
        ->and(SonioxKey::sentWithConnection([]))->toBeFalse()
        ->and(SonioxKey::sentWithConnection(null))->toBeFalse()
        ->and(SonioxKey::sentWithConnection('soniox_rt_header'))->toBeFalse();
});

it('takes a key in the first message until 15 January 2027 00:00 UTC, then no longer', function () {
    config(['echoledger.soniox_key_in_message_until' => SonioxKey::DEFAULT_CUTOFF]);

    expect(SonioxKey::inMessageWorks(CarbonImmutable::parse('2027-01-14T23:59:59Z')))->toBeTrue()
        ->and(SonioxKey::inMessageWorks(CarbonImmutable::parse('2027-01-15T00:00:00Z')))->toBeFalse()
        ->and(SonioxKey::inMessageWorks(CarbonImmutable::parse('2027-01-15T05:00:00+05:00')))->toBeFalse()
        ->and(SonioxKey::inMessageWorks(CarbonImmutable::parse('2027-01-15T04:59:59+05:00')))->toBeTrue();

    $this->travelTo(CarbonImmutable::parse('2027-01-15T00:00:01Z'));
    expect(SonioxKey::inMessageWorks())->toBeFalse();
});

it('reads the cutoff from config, Soniox\'s own date when config names none', function () {
    config(['echoledger.soniox_key_in_message_until' => '2027-01-20T12:00:00Z']);
    expect(SonioxKey::cutoff()->toIso8601ZuluString())->toBe('2027-01-20T12:00:00Z');

    config(['echoledger.soniox_key_in_message_until' => null]);
    expect(SonioxKey::cutoff()->toIso8601ZuluString())->toBe('2027-01-15T00:00:00Z');
    config(['echoledger.soniox_key_in_message_until' => '']);
    expect(SonioxKey::cutoff()->toIso8601ZuluString())->toBe('2027-01-15T00:00:00Z');
    // A value that is no date never fails a start: Soniox's own date, and a line in the log.
    Log::spy();
    config(['echoledger.soniox_key_in_message_until' => 'mid January, maybe']);
    expect(SonioxKey::cutoff()->toIso8601ZuluString())->toBe('2027-01-15T00:00:00Z');
    Log::shouldHaveReceived('warning')->once();

    // The server's own default is Soniox's date; only the test suite runs as before it (phpunit.xml).
    expect(file_get_contents(config_path('echoledger.php')))
        ->toContain("env('ECHOLEDGER_SONIOX_KEY_IN_MESSAGE_UNTIL', '".SonioxKey::DEFAULT_CUTOFF."')");
});
