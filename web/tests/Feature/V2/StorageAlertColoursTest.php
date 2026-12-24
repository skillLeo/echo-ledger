<?php

declare(strict_types=1);

use App\Services\Storage\StorageAlertSettings;

/*
 * Admin › Storage report: when the server disk passes its alert level, the warning under the numbers is the theme's
 * danger banner, its soft red and icon set by the light and dark themes, not a pale red box fixed in the page (BW-54).
 */

it('shows a nearly full disk in the theme\'s danger banner, with no colours of its own', function () {
    $html = view('filament.admin.storage-report', [
        'counts' => array_fill_keys(StorageAlertSettings::LEVELS, 0),
        'percents' => ['notice' => 70, 'warning' => 85, 'urgent' => 95],
        'disk' => ['percent' => 92.0, 'disk_used' => 92 * 1024 ** 3, 'disk_total' => 100 * 1024 ** 3, 'accounts_bytes' => 40 * 1024 ** 3],
        'alertAt' => 90,
    ])->render();

    expect(preg_match('/<div class="el-banner el-banner-danger" role="alert"><svg[^>]*aria-hidden="true".*?<span class="el-banner-body">\s*The server disk is 92% full\./s', $html))->toBe(1)
        ->and($html)->not->toContain('#fef2f2')->not->toContain('#991b1b');
    preg_match('/role="alert".*?<\/div>/s', $html, $alert);
    expect($alert[0] ?? '')->not->toMatch('/#[0-9a-f]{3,8}\b|style="/i');
});
