<?php

declare(strict_types=1);

/*
 * The link previews' pictures (og-image.png for the site, og-share.png for a shared link), 1200 × 630, in the site's
 * look of today: the canvas colour of the tokens, no strip of the old blue (#3E63DD) down the right edge. The logo
 * mark keeps its own colour.
 */

dataset('share images', ['site' => ['og-image.png'], 'shared link' => ['og-share.png']]);

it('draws the preview picture on today\'s canvas, with nothing of the old blue down its right edge', function (string $file) {
    $path = public_path($file);
    expect(getimagesize($path))->toMatchArray([0 => 1200, 1 => 630, 'mime' => 'image/png']);

    $image = imagecreatefrompng($path);
    $rgb = function (int $x, int $y) use ($image): string {
        $c = imagecolorsforindex($image, imagecolorat($image, $x, $y));

        return sprintf('#%02X%02X%02X', $c['red'], $c['green'], $c['blue']);
    };
    // The light canvas: the first one tokens.css names (dark mode's comes later).
    preg_match('/--el-role-bg-canvas:\s*(#[0-9A-Fa-f]{6})/', (string) file_get_contents(resource_path('css/tokens.css')), $found);
    $canvas = strtoupper($found[1]);

    expect($rgb(8, 8))->toBe($canvas)->and($rgb(1191, 8))->toBe($canvas);
    foreach ([1180, 1190, 1199] as $x) {
        foreach ([10, 315, 620] as $y) {
            expect($rgb($x, $y))->toBe($canvas, "{$file} at {$x},{$y}");
        }
    }
})->with('share images');
