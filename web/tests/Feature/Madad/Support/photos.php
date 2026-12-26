<?php

declare(strict_types=1);

/* Photos as a phone or a browser sends them, drawn for the tests. */

/** A small picture whose header says it has this many pixels. */
function pictureThatSays(int $width, int $height): string
{
    ob_start();
    imagepng(imagecreatetruecolor(10, 10));
    $png = (string) ob_get_clean();

    return substr($png, 0, 16).pack('NN', $width, $height).substr($png, 24);
}

/** A photo as a phone keeps it: lying on its side, with a note to turn it and the place where it was taken. Its top is red. */
function phonePhoto(): string
{
    $image = imagecreatetruecolor(600, 300);
    imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
    // Turned right by a quarter, the left edge is the top.
    imagefilledrectangle($image, 0, 0, 40, 299, (int) imagecolorallocate($image, 255, 0, 0));
    ob_start();
    imagejpeg($image, null, 95);
    $jpeg = (string) ob_get_clean();
    $exif = "Exif\0\0MM\x00\x2A".pack('N', 8).pack('n', 1).pack('nnN', 0x0112, 3, 1).pack('n', 6)."\0\0".pack('N', 0).'GPS 24.7136 46.6753';

    return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
}
