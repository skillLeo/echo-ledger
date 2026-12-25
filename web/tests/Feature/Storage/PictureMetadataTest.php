<?php

declare(strict_types=1);

use App\Models\AssistPrepItem;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Entitlements\PaymentProofs;
use App\Services\Screens\ScreenStore;
use App\Services\Storage\RecordingFiles;
use App\Support\PictureMetadata;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/../Assist/Support/prep_helpers.php';

uses(ApiClient::class);

// Pictures kept as sent are stored without the place a photo was taken; the pixels, type and orientation stay.

const PICTURE_META_PLACE = 'GPS 33.6844N 73.0479E';

beforeEach(function () {
    Storage::fake('recordings');
});

function pictureMetaSegment(int $marker, string $payload): string
{
    return "\xFF".chr($marker).pack('n', strlen($payload) + 2).$payload;
}

/** An EXIF block (big-endian TIFF) with an orientation and a description naming a place. */
function pictureMetaExif(int $orientation): string
{
    $text = PICTURE_META_PLACE."\0";

    return "Exif\0\0MM\x00\x2A".pack('N', 8).pack('n', 2)
        .pack('nnN', 0x0112, 3, 1).pack('n', $orientation)."\0\0"
        .pack('nnNN', 0x010E, 2, strlen($text), 8 + 2 + 2 * 12 + 4)
        .pack('N', 0).$text;
}

/** A 16×8 picture, red then blue, as GD writes [$type]. */
function pictureMetaEncoded(string $type): string
{
    $image = imagecreatetruecolor(16, 8);
    imagefilledrectangle($image, 0, 0, 7, 7, (int) imagecolorallocate($image, 200, 30, 30));
    imagefilledrectangle($image, 8, 0, 15, 7, (int) imagecolorallocate($image, 30, 30, 200));
    ob_start();
    match ($type) {
        'jpeg' => imagejpeg($image, null, 95), 'png' => imagepng($image), 'webp' => imagewebp($image, null, 90)
    };

    return (string) ob_get_clean();
}

/** A phone-like JPEG: EXIF with a place and an orientation, XMP, IPTC, a comment, and data after its end. */
function pictureMetaJpeg(int $orientation = 6): string
{
    $plain = pictureMetaEncoded('jpeg');
    $extra = pictureMetaSegment(0xE1, pictureMetaExif($orientation))
        .pictureMetaSegment(0xE1, "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta>".PICTURE_META_PLACE.'</x:xmpmeta>')
        .pictureMetaSegment(0xED, "Photoshop 3.0\0".PICTURE_META_PLACE)
        .pictureMetaSegment(0xE2, "MPF\0".PICTURE_META_PLACE)
        .pictureMetaSegment(0xFE, PICTURE_META_PLACE);

    return substr($plain, 0, 2).$extra.substr($plain, 2).'trailer '.PICTURE_META_PLACE;
}

/** A PNG chunk, or with [$webp] a WebP one. */
function pictureMetaChunk(string $type, string $data, bool $webp = false): string
{
    return $webp ? $type.pack('V', strlen($data)).$data.(strlen($data) % 2 === 1 ? "\0" : '') : pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
}

function pictureMetaPng(): string
{
    $plain = pictureMetaEncoded('png');

    return substr($plain, 0, 33).pictureMetaChunk('tEXt', "Location\0".PICTURE_META_PLACE)
        .pictureMetaChunk('eXIf', substr(pictureMetaExif(1), 6)).substr($plain, 33);
}

/** A WebP in the extended format, its flags saying it has EXIF and XMP, with both chunks. */
function pictureMetaWebp(): string
{
    $plain = pictureMetaEncoded('webp');
    $canvas = substr(pack('V', 15), 0, 3).substr(pack('V', 7), 0, 3);
    $body = pictureMetaChunk('VP8X', chr(0x08 | 0x04)."\0\0\0".$canvas, true).substr($plain, 12)
        .pictureMetaChunk('EXIF', substr(pictureMetaExif(1), 6), true).pictureMetaChunk('XMP ', '<x:xmpmeta>'.PICTURE_META_PLACE.'</x:xmpmeta>', true);

    return 'RIFF'.pack('V', 4 + strlen($body)).'WEBP'.$body;
}

function pictureMetaPixels(string $bytes): array
{
    $image = imagecreatefromstring($bytes);
    expect($image)->toBeInstanceOf(GdImage::class);

    return array_map(fn (int $i): int => imagecolorat($image, $i % 16, intdiv($i, 16)), range(0, 16 * 8 - 1));
}

function pictureMetaFile(string $bytes): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'pic');
    file_put_contents($path, $bytes);

    return $path;
}

it('takes the place, the XMP, the comments and the trailer out of a JPEG, keeping its pixels and orientation', function () {
    $sent = pictureMetaJpeg();
    $kept = PictureMetadata::strip($sent);

    expect($sent)->toContain(PICTURE_META_PLACE)
        ->and($kept)->not->toContain(PICTURE_META_PLACE)->not->toContain('http://ns.adobe.com')->not->toContain('MPF')
        ->and($kept)->toEndWith("\xFF\xD9")
        ->and(pictureMetaPixels($kept))->toBe(pictureMetaPixels($sent))
        ->and(PaymentProofs::jpegOrientation(pictureMetaFile($kept)))->toBe(6)
        // An upright photo needs no EXIF at all; stray bytes between segments, which decoders skip, change nothing.
        ->and(PictureMetadata::strip(pictureMetaJpeg(1)))->not->toContain('Exif')
        ->and(PictureMetadata::strip(str_replace("\xFF\xFE", "\0\0\xFF\xFE", $sent)))->not->toContain(PICTURE_META_PLACE);
});

it('takes the text and EXIF chunks out of a PNG and the EXIF and XMP out of a WebP, keeping their pixels', function () {
    $png = pictureMetaPng();
    $webp = pictureMetaWebp();
    $cleanPng = PictureMetadata::strip($png);
    $cleanWebp = PictureMetadata::strip($webp);

    expect($cleanPng)->not->toContain(PICTURE_META_PLACE)->not->toContain('eXIf')->not->toContain('tEXt')
        ->and(pictureMetaPixels($cleanPng))->toBe(pictureMetaPixels($png))
        ->and($cleanWebp)->not->toContain(PICTURE_META_PLACE)->not->toContain('EXIF')->not->toContain('XMP ')
        // The flags no longer promise the chunks, and the container's size is the file's.
        ->and(ord($cleanWebp[20]) & (0x08 | 0x04))->toBe(0)
        ->and(unpack('V', substr($cleanWebp, 4, 4))[1])->toBe(strlen($cleanWebp) - 8)
        ->and(pictureMetaPixels($cleanWebp))->toBe(pictureMetaPixels($webp));
});

it('keeps what it cannot read as it is', function (string $bytes) {
    expect(PictureMetadata::strip($bytes))->toBe($bytes);
})->with([
    'a cut-off JPEG' => [substr("\xFF\xD8\xFF\xE1\x00\x40Exif\0\0", 0, 12)],
    'a PNG with a broken chunk' => ["\x89PNG\r\n\x1a\n\x00\x00\x10\x00IHDR"],
    'a PNG whose first chunk is not its header' => [fn () => "\x89PNG\r\n\x1a\n".pictureMetaChunk('tEXt', "x\0\0\0\0\x01\0\0\0\x01").substr(pictureMetaEncoded('png'), 8)],
    'a PDF' => ['%PDF-1.7 '.PICTURE_META_PLACE],
]);

it('stores a picture from a request link without its place', function () {
    $user = Fx::user();
    $project = Client::factory()->create(['user_id' => $user->id]);
    $plain = pictureMetaFile(pictureMetaJpeg());

    $file = app(ClientWorkspace::class)->storeFile($project, $plain, 'site.jpg', 'image/jpeg', (int) filesize($plain), $user->id);
    app(RecordingFiles::class)->decryptToFile($file->path, $back = pictureMetaFile(''), $file->id);

    expect(file_get_contents($back))->not->toContain(PICTURE_META_PLACE)
        ->and($file->size_bytes)->toBe((int) filesize($back));
});

it('stores a screen picture without its place', function () {
    $session = CaptureSession::factory()->create(['user_id' => Fx::user()->id]);
    $sent = pictureMetaPng();
    $plain = pictureMetaFile($sent);

    [$screen] = app(ScreenStore::class)->add($session, $plain, ScreenStore::sniff($plain) ?? [], ['at_ms' => 1000, 'width' => 16, 'height' => 8, 'trigger' => 'manual', 'sha256' => hash('sha256', $sent)]);
    $back = (string) app(ScreenStore::class)->picture($screen);

    expect($back)->not->toContain(PICTURE_META_PLACE)
        ->and($screen->bytes)->toBe(strlen($back))
        // The sender's own hash still finds it when the same picture is sent again.
        ->and($screen->sha256)->toBe(hash('sha256', $sent));
    // What was checked is what is kept: a picture that reads otherwise once cleaned is refused.
    expect(fn () => app(ScreenStore::class)->add($session, pictureMetaFile(pictureMetaJpeg()), ['mime' => 'image/jpeg', 'width' => 1, 'height' => 1], ['at_ms' => 2000, 'width' => 1, 'height' => 1, 'trigger' => 'manual', 'sha256' => str_repeat('a', 64)]))
        ->toThrow(ValidationException::class);
});

it('stores a prep photo without its place', function () {
    assistRelaySetUp();
    Queue::fake();
    $device = assistPerson('pro');
    $api = $this->api(Fx::token($device));
    $id = $api->postJson('/api/assist/preps', ['meeting_type' => 'interview'])->json('id');

    $item = $api->post("/api/assist/preps/{$id}/items/file", ['section' => 'cv', 'file' => UploadedFile::fake()->createWithContent('cv-photo.jpg', pictureMetaJpeg())], ['Accept' => 'application/json'])
        ->assertCreated()->json('id');
    $stored = AssistPrepItem::query()->withoutGlobalScopes()->findOrFail($item);
    app(RecordingFiles::class)->decryptToFile((string) $stored->path, $back = pictureMetaFile(''), $stored->id);

    expect(file_get_contents($back))->not->toContain(PICTURE_META_PLACE)
        ->and(PaymentProofs::jpegOrientation($back))->toBe(6)
        ->and($stored->size_bytes)->toBe((int) filesize($back));
});
