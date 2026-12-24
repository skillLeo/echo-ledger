<?php

declare(strict_types=1);

// The privacy policy covers the apps' error reports next to Sentry's row: what they hold, what they never hold, and
// where anyone switches them off. Worded for "the apps", so it stays true while each app gains the switch.

it('says the apps can send error reports and where to switch them off', function () {
    $page = (string) $this->get('/privacy')->assertOk()->getContent();

    preg_match('~<p id="app-error-reports">(.*?)</p>~s', $page, $found);
    expect($found)->not->toBeEmpty();
    $text = html_entity_decode(strip_tags($found[1]));

    expect($text)
        ->toContain('Error reports from the apps.')
        ->toContain('apps can send error reports to Sentry')
        ->toContain('for crashes and errors only')
        // All a report holds: the desktop's and the phone's also carry these.
        ->toContain('the kind of error, where in the app it happened, the app\'s version, the operating system and the device model')
        ->toContain('never include transcripts, audio, names, email addresses or internet addresses')
        ->toContain('Settings › Privacy › Send error reports')
        ->toContain('while it is off the app sends none');
});

it('puts the apps\' error reports right after the table that names Sentry', function () {
    $page = (string) $this->get('/privacy')->getContent();

    $sentry = strpos($page, 'Sentry (EU)');
    $paragraph = strpos($page, '<p id="app-error-reports">');
    $tableEnd = strpos($page, '</table>', (int) $sentry);
    $engines = strpos($page, 'Engines we run ourselves');

    expect($sentry)->toBeInt()
        ->and($paragraph)->toBeGreaterThan($tableEnd)
        ->and($paragraph)->toBeLessThan($engines);
});
