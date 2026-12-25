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

it('takes a key in the first message until 15 January 2027 begins anywhere, then no longer', function () {
    config(['echoledger.soniox_key_in_message_until' => SonioxKey::DEFAULT_CUTOFF]);

    // Soniox names no time zone, and midnight comes first at UTC+14.
    expect(SonioxKey::cutoff()->equalTo(CarbonImmutable::parse('2027-01-15T00:00:00+14:00')))->toBeTrue()
        ->and(SonioxKey::inMessageWorks(CarbonImmutable::parse('2027-01-14T09:59:59Z')))->toBeTrue()
        ->and(SonioxKey::inMessageWorks(CarbonImmutable::parse('2027-01-14T10:00:00Z')))->toBeFalse()
        ->and(SonioxKey::inMessageWorks(CarbonImmutable::parse('2027-01-14T15:00:00+05:00')))->toBeFalse()
        ->and(SonioxKey::inMessageWorks(CarbonImmutable::parse('2027-01-14T14:59:59+05:00')))->toBeTrue();

    $this->travelTo(CarbonImmutable::parse('2027-01-14T10:00:01Z'));
    expect(SonioxKey::inMessageWorks())->toBeFalse();
});

it('reads the cutoff from config, Soniox\'s own date when config names none', function () {
    config(['echoledger.soniox_key_in_message_until' => '2027-01-20T12:00:00Z']);
    expect(SonioxKey::cutoff()->toIso8601ZuluString())->toBe('2027-01-20T12:00:00Z');
    config(['echoledger.soniox_key_in_message_until' => '2027-01-20T12:00+05:00']);
    expect(SonioxKey::cutoff()->toIso8601ZuluString())->toBe('2027-01-20T07:00:00Z');

    config(['echoledger.soniox_key_in_message_until' => null]);
    expect(SonioxKey::cutoff()->toIso8601ZuluString())->toBe('2027-01-14T10:00:00Z');
    config(['echoledger.soniox_key_in_message_until' => '']);
    expect(SonioxKey::cutoff()->toIso8601ZuluString())->toBe('2027-01-14T10:00:00Z');

    // The server's own default is Soniox's date; only the test suite runs as before it (phpunit.xml).
    expect(file_get_contents(config_path('echoledger.php')))
        ->toContain("env('ECHOLEDGER_SONIOX_KEY_IN_MESSAGE_UNTIL', '".SonioxKey::DEFAULT_CUTOFF."')");
});

// Words that a date reader takes for some time would move the cutoff with every start (`now` is always later) or by
// years: the default stands, and a line in the log says so.
it('takes only a whole date with its time and time zone as the cutoff', function (string $configured) {
    Log::spy();
    config(['echoledger.soniox_key_in_message_until' => $configured]);
    expect(SonioxKey::cutoff()->toIso8601ZuluString())->toBe('2027-01-14T10:00:00Z');
    Log::shouldHaveReceived('warning')->once();
})->with(['mid January, maybe', 'now', ' ', '2027', '2027-01-20', '2027-01-20T12:00:00', 'tomorrow', '2027-13-45T99:00:00Z', "2027-01-20T12:00:00Z\n"]);
