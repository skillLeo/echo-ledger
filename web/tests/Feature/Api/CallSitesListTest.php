<?php

declare(strict_types=1);

use App\Http\Controllers\Api\CallSitesController;

/*
| V23-13: the one assessment list (test and exam pages, where the desktop's "Record?" prompt offers recording only and
| screen help is refused). The file's group "assessment" is the list; the desktop keeps the same list as its fallback
| (desktop/src-tauri/src/detect/sites.rs, ASSESSMENT). The two never differ.
*/

/** @return list<string> */
function assessmentGroup(): array
{
    $file = json_decode(CallSitesController::raw(), true, 32, JSON_THROW_ON_ERROR);
    $groups = array_values(array_filter($file['sites'], fn (array $site): bool => $site['kind'] === 'assessment'));
    expect($groups)->toHaveCount(1);

    return $groups[0]['domains'];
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

it('names Upwork and the calling sites the plan adds', function () {
    $file = json_decode(CallSitesController::raw(), true, 32, JSON_THROW_ON_ERROR);
    $domains = array_merge(...array_map(fn (array $site): array => $site['domains'], $file['sites']));
    foreach (['teams.cloud.microsoft', 'webex.com', 'whereby.com', 'meet.jit.si', 'discord.com', 'slack.com', 'voice.google.com', 'upwork.com'] as $domain) {
        expect($domains)->toContain($domain);
    }
});
