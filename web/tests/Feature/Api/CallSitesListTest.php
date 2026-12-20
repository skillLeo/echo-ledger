<?php

declare(strict_types=1);

use App\Http\Controllers\Api\CallSitesController;

/*
| V23-13: the one assessment list (test and exam pages, where the desktop's "Record?" prompt offers recording only and
| screen help is refused). The file's "assessment" sites are the list, each with its own domain and the titles its pages
| carry; the desktop keeps the same list as its fallback (desktop/src-tauri/src/detect/sites.rs, ASSESSMENT). The two
| never differ.
*/

/** @return list<array<string, mixed>> */
function assessmentSites(): array
{
    $file = json_decode(CallSitesController::raw(), true, 32, JSON_THROW_ON_ERROR);

    return array_values(array_filter($file['sites'], fn (array $site): bool => $site['kind'] === 'assessment'));
}

/** @return list<string> */
function assessmentGroup(): array
{
    return array_merge(...array_map(fn (array $site): array => $site['domains'], assessmentSites()));
}

/** @return list<string> */
function desktopAssessmentList(): array
{
    $rust = file_get_contents(base_path('../desktop/src-tauri/src/detect/sites.rs'));
    expect($rust)->toBeString();
    preg_match('/pub const ASSESSMENT: \[&str; \d+\] = \[(.*?)\];/s', (string) $rust, $m);
    preg_match_all('/"([^"]+)"/', $m[1] ?? '', $hosts);

    return $hosts[1];
}

it('is the same list on the server and on the desktop, in the same order', function () {
    expect(assessmentGroup())->toBe(desktopAssessmentList())->toHaveCount(14);
});

it('holds every test and exam site the plan names', function () {
    expect(assessmentGroup())->toBe([
        'hackerrank.com', 'codility.com', 'coderpad.io', 'codesignal.com', 'testgorilla.com', 'hirevue.com', 'leetcode.com/assessment',
        'hackerearth.com', 'mettl.com', 'karat.com', 'imocha.io', 'examity.com', 'proctoru.com', 'honorlock.com',
    ]);
});

it('gives every test site its own domain and its own titles, so a page is known by its title alone', function () {
    foreach (assessmentSites() as $site) {
        expect($site['domains'])->toHaveCount(1);
        expect($site['titles'])->not->toBeEmpty();
        expect($site['id'])->toStartWith('assessment_');
    }
    expect(array_column(assessmentSites(), 'id'))->toBe(array_values(array_unique(array_column(assessmentSites(), 'id'))));
});

it('names Upwork and the calling sites the plan adds', function () {
    $file = json_decode(CallSitesController::raw(), true, 32, JSON_THROW_ON_ERROR);
    $domains = array_merge(...array_map(fn (array $site): array => $site['domains'], $file['sites']));
    foreach (['teams.cloud.microsoft', 'webex.com', 'whereby.com', 'meet.jit.si', 'discord.com', 'slack.com', 'voice.google.com', 'upwork.com'] as $domain) {
        expect($domains)->toContain($domain);
    }
});
